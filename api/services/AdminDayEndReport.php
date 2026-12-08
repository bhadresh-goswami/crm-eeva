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
        $eligible = FeedbackEligibility::sql('tt.name', 'ts.name');
        $stmt = $this->conn->prepare("
            SELECT COUNT(*) AS scheduled,
                COALESCE(SUM(LOWER(ts.name) IN ('pending','assigned','active','in progress','in_progress')), 0) AS pending,
                COALESCE(SUM(LOWER(ts.name) IN ('completed','success','rejected')), 0) AS completed,
                COALESCE(SUM(LOWER(ts.name) IN ('cancelled','canceled')), 0) AS cancelled,
                COALESCE(SUM(CASE WHEN LOWER(ts.name) IN ('completed','success','rejected') THEN t.total_amount ELSE 0 END), 0) AS revenue,
                COALESCE(SUM(CASE WHEN {$eligible} AND NOT EXISTS (
                    SELECT 1 FROM task_feedback feedback WHERE feedback.task_id = t.id
                ) THEN 1 ELSE 0 END), 0) AS feedback_pending
            FROM tasks t
            LEFT JOIN task_status_master ts ON ts.id = t.status_id
            LEFT JOIN task_types tt ON tt.id = t.task_type_id
            WHERE t.due_date BETWEEN :first_day AND :last_day
                AND TIMESTAMP(t.due_date, COALESCE(t.start_time, '00:00:00')) >= :starts
                AND TIMESTAMP(t.due_date, COALESCE(t.start_time, '00:00:00')) < :ends
        ");
        $stmt->execute([
            'first_day' => $start->setTimezone($storage)->format('Y-m-d'),
            'last_day' => $end->setTimezone($storage)->format('Y-m-d'),
            'starts' => $start->setTimezone($storage)->format('Y-m-d H:i:s'),
            'ends' => $end->setTimezone($storage)->format('Y-m-d H:i:s'),
        ]);
        $report = $stmt->fetch(PDO::FETCH_ASSOC);
        foreach (['scheduled', 'pending', 'completed', 'cancelled', 'feedback_pending'] as $key) {
            $report[$key] = (int)$report[$key];
        }
        return ['date' => $date, 'currency' => 'INR', 'sent_at' => null] + $report;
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
