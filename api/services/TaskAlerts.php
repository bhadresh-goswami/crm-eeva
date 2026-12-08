<?php

class TaskAlerts
{
    public function __construct(private PDO $conn) {}

    public function collect(?int $userId = null): void
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata'));
        $columns = $this->conn->query('SHOW COLUMNS FROM task_assignments')->fetchAll(PDO::FETCH_COLUMN);
        $assignedAt = in_array('assigned_at', $columns, true) ? 'a.assigned_at' : 'a.created_at';
        $sql = "
            SELECT a.id AS assignment_id, a.user_id, {$assignedAt} AS assigned_at,
                   {$assignedAt} >= NOW() - INTERVAL 7 DAY AS recently_assigned, t.id AS task_id,
                   t.due_date, t.start_time, t.end_time, t.task_start_time, t.task_end_time,
                   REPLACE(LOWER(TRIM(COALESCE(ts.name, ''))), '_', ' ') AS status
            FROM task_assignments a
            JOIN tasks t ON t.id = a.task_id
            JOIN users u ON u.id = a.user_id AND u.status = 'active'
            LEFT JOIN task_status_master ts ON ts.id = t.status_id
            WHERE a.is_active = 1 AND NOT EXISTS (
                SELECT 1 FROM task_assignments latest
                WHERE latest.task_id = a.task_id AND latest.is_active = 1 AND latest.id > a.id
            )
            AND ({$assignedAt} >= NOW() - INTERVAL 7 DAY OR t.due_date >= ? OR (t.task_start_time IS NOT NULL AND t.task_end_time IS NULL))
        ";
        $params = [$now->modify('-1 day')->format('Y-m-d')];
        if ($userId !== null) {
            $sql .= ' AND a.user_id = ?';
            $params[] = $userId;
        }
        $stmt = $this->conn->prepare($sql);
        $stmt->execute($params);
        $insert = $this->conn->prepare('
            INSERT INTO task_alert_events (user_id, task_id, assignment_id, kind, event_key, expires_at)
            VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE event_key = event_key
        ');
        while ($task = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (in_array($task['status'], ['cancelled', 'canceled', 'completed', 'success', 'rejected', 'no show', 'rescheduled'], true)) {
                continue;
            }
            $events = [];
            if ($task['recently_assigned']) {
                $events['assigned'] = [$task['assigned_at'], null];
            }

            if ($task['due_date'] && $task['start_time']) {
                $start = new DateTimeImmutable($task['due_date'] . ' ' . $task['start_time'], $now->getTimezone());
                $running = in_array($task['status'], ['active', 'in progress'], true) && $task['task_start_time'] && !$task['task_end_time'];
                if (!$running && !$task['task_start_time'] && $start > $now && $start <= $now->modify('+5 minutes')) {
                    $events['starting'] = [$start->format('c'), $start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')];
                }
                if ($running && $task['end_time']) {
                    $end = new DateTimeImmutable($task['due_date'] . ' ' . $task['end_time'], $now->getTimezone());
                    if ($end < $start) $end = $end->modify('+1 day');
                    if ($end <= $now) $events['overdue'] = [$end->format('c'), null];
                }
            }

            foreach ($events as $kind => [$revision, $expires]) {
                $key = hash('sha256', implode(':', [$task['assignment_id'], $task['user_id'], $kind, $revision]));
                $insert->execute([$task['user_id'], $task['task_id'], $task['assignment_id'], $kind, $key, $expires]);
            }
        }
    }

    public static function message(array $event): array
    {
        $task = 'Task #' . $event['task_id'];
        return match ($event['kind']) {
            'assigned' => ['title' => 'New task assigned', 'body' => "{$task} is ready in My Tasks."],
            'starting' => ['title' => 'Task starts within 5 minutes', 'body' => "Get ready for {$task}."],
            'overdue' => ['title' => 'Scheduled end reached', 'body' => "{$task} is still running. Review it and end it when finished."],
        };
    }

    public static function currentCondition(): string
    {
        return "a.is_active = 1 AND NOT EXISTS (
            SELECT 1 FROM task_assignments latest
            WHERE latest.task_id = a.task_id AND latest.is_active = 1 AND latest.id > a.id
        ) AND COALESCE(LOWER(ts.name), '') NOT IN ('cancelled','canceled','completed','success','rejected','no show','rescheduled')
        AND (e.expires_at IS NULL OR (
            e.expires_at > UTC_TIMESTAMP() AND t.task_start_time IS NULL
            AND DATE_ADD(e.expires_at, INTERVAL 330 MINUTE) = TIMESTAMP(t.due_date,t.start_time)
        ))
        AND (e.kind <> 'overdue' OR (t.task_start_time IS NOT NULL AND t.task_end_time IS NULL
            AND LOWER(ts.name) IN ('active','in progress','in_progress')
            AND TIMESTAMP(t.due_date,t.end_time) + INTERVAL (t.end_time < t.start_time) DAY
                <= DATE_ADD(UTC_TIMESTAMP(), INTERVAL 330 MINUTE)))";
    }

    public function listFor(int $userId): array
    {
        $this->collect($userId);
        $condition = self::currentCondition();
        $stmt = $this->conn->prepare("
            SELECT e.id, e.task_id, e.kind, e.created_at, e.delivered_at,
                   e.expires_at, COALESCE(t.title, '') AS task_title
            FROM task_alert_events e
            JOIN task_assignments a ON a.id = e.assignment_id AND a.user_id = e.user_id
            JOIN tasks t ON t.id = e.task_id
            LEFT JOIN task_status_master ts ON ts.id = t.status_id
            WHERE e.user_id = ? AND e.read_at IS NULL AND {$condition}
            ORDER BY e.id DESC LIMIT 30
        ");
        $stmt->execute([$userId]);
        return array_map(static fn (array $event) => $event + self::message($event), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function acknowledge(int $userId, int $id, string $action): void
    {
        $column = $action === 'read' ? 'read_at' : 'delivered_at';
        $stmt = $this->conn->prepare("UPDATE task_alert_events SET {$column} = COALESCE({$column}, UTC_TIMESTAMP()) WHERE user_id = ? AND id = ?");
        $stmt->execute([$userId, $id]);
    }

    public function subscribe(int $userId, array $data): void
    {
        $endpoint = $data['endpoint'] ?? '';
        $url = is_string($endpoint) ? parse_url($endpoint) : false;
        $key = $data['keys']['p256dh'] ?? '';
        $auth = $data['keys']['auth'] ?? '';
        $host = strtolower($url['host'] ?? '');
        $supportedHost = in_array($host, ['fcm.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com'], true)
            || str_ends_with($host, '.notify.windows.com');
        if (!$supportedHost || ($url['scheme'] ?? '') !== 'https' || isset($url['user']) || isset($url['pass'])
            || isset($url['port']) || isset($url['fragment']) || strlen($endpoint) > 2048
            || !is_string($key) || !preg_match('/^[A-Za-z0-9_-]{87}$/D', $key)
            || !is_string($auth) || !preg_match('/^[A-Za-z0-9_-]{22}$/D', $auth)) {
            throw new InvalidArgumentException('Unsupported browser push subscription.');
        }
        $this->conn->prepare('DELETE FROM task_alert_push_subscriptions WHERE endpoint = ? AND user_id <> ?')->execute([$endpoint, $userId]);
        $stmt = $this->conn->prepare('
            INSERT INTO task_alert_push_subscriptions (user_id, endpoint, public_key, authentication_secret)
            VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE endpoint = VALUES(endpoint),
            public_key = VALUES(public_key), authentication_secret = VALUES(authentication_secret)
        ');
        $stmt->execute([$userId, $endpoint, $key, $auth]);
    }

    public function unsubscribe(int $userId, string $endpoint): void
    {
        $this->conn->prepare('DELETE FROM task_alert_push_subscriptions WHERE user_id = ? AND endpoint = ?')
            ->execute([$userId, $endpoint]);
    }
}
