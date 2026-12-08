<?php

class DeliveryHealth
{
    private string $runId;

    public function __construct(private PDO $conn, private string $job)
    {
        $this->runId = bin2hex(random_bytes(16));
        $conn->prepare("INSERT INTO crm_delivery_health (job, run_id, started_at, status)
            VALUES (?, ?, UTC_TIMESTAMP(), 'running')
            ON DUPLICATE KEY UPDATE run_id = VALUES(run_id), started_at = VALUES(started_at),
                finished_at = NULL, status = VALUES(status)")->execute([$job, $this->runId]);
    }

    public function finish(string $status): void
    {
        $this->conn->prepare('UPDATE crm_delivery_health SET finished_at = UTC_TIMESTAMP(), status = ?
            WHERE job = ? AND run_id = ?')->execute([$status, $this->job, $this->runId]);
    }

    public function expiredSubscription(): void
    {
        $this->conn->prepare('UPDATE crm_delivery_health SET expired_count = expired_count + 1,
            last_expired_at = UTC_TIMESTAMP() WHERE job = ?')->execute([$this->job]);
    }

    public static function summary(PDO $conn): array
    {
        $jobs = $conn->query('SELECT job, started_at, finished_at, status, expired_count, last_expired_at
            FROM crm_delivery_health ORDER BY job')->fetchAll(PDO::FETCH_ASSOC);
        $email = $conn->query('SELECT report_date, sent_at FROM admin_day_end_deliveries
            ORDER BY report_date DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        return ['jobs' => $jobs, 'email' => $email ?: null];
    }
}
