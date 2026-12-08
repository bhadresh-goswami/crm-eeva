<?php

require_once __DIR__ . '/FeedbackEligibility.php';

class AdminDayEndReport
{
    public function __construct(private PDO $conn) {}

    public static function date(string $relative = 'today'): string
    {
        return (new DateTimeImmutable($relative, new DateTimeZone('America/New_York')))->format('Y-m-d');
    }

    public function calculate(string $date): array
    {
        $et = new DateTimeZone('America/New_York');
        $storage = new DateTimeZone('Asia/Kolkata');
        $start = new DateTimeImmutable($date, $et);
        $end = $start->modify('+1 day');
        $eligible = FeedbackEligibility::sql($this->conn, 'tt.name', 'ts.name');
        $stmt = $this->conn->prepare("
            SELECT t.id, t.title, ts.name AS status, t.total_amount,
                t.due_date, t.start_time, t.task_end_time, assignee.name AS expert,
                LOWER(TRIM(ts.name)) IN ('pending','assigned','active','in progress','in_progress') AS pending,
                LOWER(TRIM(ts.name)) IN ('completed','success','rejected') AS completed,
                LOWER(TRIM(ts.name)) IN ('cancelled','canceled') AS cancelled,
                CASE WHEN {$eligible} AND NOT EXISTS (
                    SELECT 1 FROM task_feedback feedback WHERE feedback.task_id = t.id
                ) THEN 1 ELSE 0 END AS feedback_pending
            FROM tasks t
            LEFT JOIN task_status_master ts ON ts.id = t.status_id
            LEFT JOIN task_types tt ON tt.id = t.task_type_id
            LEFT JOIN task_assignments a ON a.id = (
                SELECT latest.id FROM task_assignments latest
                WHERE latest.task_id = t.id
                ORDER BY latest.is_active DESC, latest.id DESC LIMIT 1
            )
            LEFT JOIN users assignee ON assignee.id = a.user_id
            WHERE t.due_date BETWEEN :first_day AND :last_day
                AND TIMESTAMP(t.due_date, COALESCE(t.start_time, '00:00:00')) >= :starts
                AND TIMESTAMP(t.due_date, COALESCE(t.start_time, '00:00:00')) < :ends
            ORDER BY t.due_date, t.start_time, t.id
        ");
        $stmt->execute([
            'first_day' => $start->setTimezone($storage)->format('Y-m-d'),
            'last_day' => $end->setTimezone($storage)->format('Y-m-d'),
            'starts' => $start->setTimezone($storage)->format('Y-m-d H:i:s'),
            'ends' => $end->setTimezone($storage)->format('Y-m-d H:i:s'),
        ]);
        $report = ['date' => $date, 'currency' => 'INR', 'sent_at' => null, 'scheduled' => 0,
            'pending' => 0, 'completed' => 0, 'cancelled' => 0, 'feedback_pending' => 0, 'rows' => []];
        $cents = 0;
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            ++$report['scheduled'];
            foreach (['pending', 'completed', 'cancelled', 'feedback_pending'] as $key) {
                $row[$key] = (bool)$row[$key];
                $report[$key] += (int)$row[$key];
            }
            if ($row['completed']) $cents += (int)round((float)$row['total_amount'] * 100);
            $row['scheduled_at'] = (new DateTimeImmutable($row['due_date'] . ' ' . ($row['start_time'] ?? '00:00:00'), $storage))->format(DATE_ATOM);
            $row['completed_at'] = $row['task_end_time']
                ? (new DateTimeImmutable($row['task_end_time'], $storage))->format(DATE_ATOM) : null;
            unset($row['due_date'], $row['start_time'], $row['task_end_time']);
            $report['rows'][] = $row;
        }
        $report['revenue'] = number_format($cents / 100, 2, '.', '');
        return $report;
    }

    public function saved(string $date): ?array
    {
        $query = $this->conn->prepare('SELECT report_json, sent_at FROM admin_day_end_deliveries WHERE report_date = ?');
        $query->execute([$date]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        $report = json_decode($row['report_json'], true, flags: JSON_THROW_ON_ERROR);
        $report['sent_at'] = $row['sent_at'];
        return $report;
    }
}
