<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/services/AdminDayEndReport.php';
require_once dirname(__DIR__) . '/services/EmailService.php';

try {
    $conn = (new Database())->connect();
    $reporter = new AdminDayEndReport($conn);
    $date = AdminDayEndReport::date('yesterday');
    $report = $reporter->saved($date) ?? $reporter->calculate($date);
    $conn->prepare('INSERT IGNORE INTO admin_day_end_deliveries (report_date, report_json) VALUES (?, ?)')
        ->execute([$date, json_encode($report, JSON_THROW_ON_ERROR)]);
    $recipients = array_values(array_unique(array_filter(
        array_map('trim', explode(',', (string)getenv('ADMIN_DAY_END_EMAILS'))),
        static fn (string $email) => filter_var($email, FILTER_VALIDATE_EMAIL)
    )));
    if (!$recipients) {
        fwrite(STDERR, "The dashboard snapshot is ready. Set ADMIN_DAY_END_EMAILS to send it by email.\n");
        exit(0);
    }
    $claim = $conn->prepare('UPDATE admin_day_end_deliveries SET claim_at = UTC_TIMESTAMP() WHERE report_date = ? AND sent_at IS NULL AND (claim_at IS NULL OR claim_at < UTC_TIMESTAMP() - INTERVAL 30 MINUTE)');
    $claim->execute([$date]);
    if ($claim->rowCount() === 0) exit(0);
    $body = implode("\n", [
        "Admin day-end report for {$date} (Eastern Time)",
        "Scheduled: {$report['scheduled']}",
        "Pending: {$report['pending']}",
        "Completed: {$report['completed']}",
        "Cancelled: {$report['cancelled']}",
        "Completed task revenue: {$report['currency']} {$report['revenue']}",
        "Feedback pending: {$report['feedback_pending']}",
    ]);
    $result = EmailService::sendAdminDayEndReport($recipients, $date, $body);
    if (($result['email_status'] ?? '') === 'sent') {
        $conn->prepare('UPDATE admin_day_end_deliveries SET sent_at = UTC_TIMESTAMP() WHERE report_date = ?')->execute([$date]);
    } else {
        $conn->prepare('UPDATE admin_day_end_deliveries SET claim_at = NULL WHERE report_date = ?')->execute([$date]);
        throw new RuntimeException('Admin report email failed.');
    }
} catch (Throwable $error) {
    LoggerService::logError('Admin day-end job failed', ['error' => $error->getMessage()]);
    fwrite(STDERR, "Admin day-end report job failed. Check the server log.\n");
    exit(1);
}
