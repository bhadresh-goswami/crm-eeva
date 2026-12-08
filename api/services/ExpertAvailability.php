<?php

class ExpertAvailability
{
    public static function snapshot(PDO $conn): array
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata'));
        $statement = $conn->prepare("
            SELECT u.id, u.name, availability.running_id, running.title AS running_title,
                   availability.next_start, availability.last_end
            FROM users u
            JOIN roles r ON r.id = u.role_id
            LEFT JOIN (
                SELECT a.user_id,
                    MAX(CASE WHEN a.is_active = 1 AND t.task_start_time IS NOT NULL AND t.task_end_time IS NULL
                        AND LOWER(ts.name) IN ('active','in progress','in_progress') THEN t.id END) AS running_id,
                    MIN(CASE WHEN a.is_active = 1 AND LOWER(ts.name) IN ('pending','assigned') AND t.start_time IS NOT NULL
                        AND TIMESTAMP(t.due_date,t.start_time) >= ?
                        THEN TIMESTAMP(t.due_date,t.start_time) END) AS next_start,
                    MAX(t.task_end_time) AS last_end
                FROM task_assignments a
                JOIN tasks t ON t.id = a.task_id
                JOIN task_status_master ts ON ts.id = t.status_id
                WHERE a.id = (
                    SELECT latest.id FROM task_assignments latest WHERE latest.task_id = a.task_id
                    ORDER BY latest.is_active DESC, latest.id DESC LIMIT 1
                )
                GROUP BY a.user_id
            ) availability ON availability.user_id = u.id
            LEFT JOIN tasks running ON running.id = availability.running_id
            WHERE u.status = 'active' AND LOWER(r.name) IN ('expert','technical expert','expertlead','technical lead','team lead')
            ORDER BY u.name, u.id
        ");
        $statement->execute([$now->format('Y-m-d H:i:s')]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['minutes_since_end'] = $row['last_end']
                ? max(0, (int)floor(($now->getTimestamp() - (new DateTimeImmutable($row['last_end'], $now->getTimezone()))->getTimestamp()) / 60))
                : null;
            $row['next_start'] = $row['next_start']
                ? (new DateTimeImmutable($row['next_start'], $now->getTimezone()))->format(DATE_ATOM)
                : null;
            unset($row['last_end']);
        }
        return $rows;
    }
}
