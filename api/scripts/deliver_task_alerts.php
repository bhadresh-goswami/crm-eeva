<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/services/TaskAlerts.php';
require_once dirname(__DIR__) . '/services/LoggerService.php';

require_once dirname(__DIR__) . '/services/DeliveryHealth.php';

$health = null;
try {
    $conn = (new Database())->connect();
    $health = new DeliveryHealth($conn, 'task_alerts');
    (new TaskAlerts($conn))->collect();
    $public = getenv('TASK_ALERT_VAPID_PUBLIC_KEY');
    $private = getenv('TASK_ALERT_VAPID_PRIVATE_KEY');
    $subject = getenv('TASK_ALERT_VAPID_SUBJECT');
    if (!$public || !$private || !$subject) {
        $health->finish('push_unconfigured');
        exit(0);
    }

    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $push = new Minishlink\WebPush\WebPush(['VAPID' => [
        'publicKey' => $public, 'privateKey' => $private, 'subject' => $subject,
    ]], [], 10, ['allow_redirects' => false]);
    $condition = TaskAlerts::currentCondition();
    $rows = $conn->query("
        SELECT e.id, e.task_id, e.kind, e.expires_at, e.user_id,
               s.endpoint, s.public_key, s.authentication_secret
        FROM task_alert_events e
        JOIN task_alert_push_subscriptions s ON s.user_id = e.user_id
        JOIN task_assignments a ON a.id = e.assignment_id AND a.user_id = e.user_id
        JOIN tasks t ON t.id = e.task_id
        JOIN users u ON u.id = e.user_id AND u.status = 'active'
        LEFT JOIN task_status_master ts ON ts.id = t.status_id
        WHERE e.delivered_at IS NULL AND e.read_at IS NULL AND {$condition}
          AND (e.delivery_claim_at IS NULL OR e.delivery_claim_at < UTC_TIMESTAMP() - INTERVAL 2 MINUTE)
        ORDER BY (e.kind = 'starting') DESC, e.id LIMIT 50
    ")->fetchAll(PDO::FETCH_ASSOC);
    $claim = $conn->prepare("
        UPDATE task_alert_events SET delivery_claim_at = UTC_TIMESTAMP()
        WHERE id = ? AND delivered_at IS NULL AND read_at IS NULL
          AND (delivery_claim_at IS NULL OR delivery_claim_at < UTC_TIMESTAMP() - INTERVAL 2 MINUTE)
    ");
    $retrying = false;
    foreach ($rows as $row) {
        $claim->execute([$row['id']]);
        if (!$claim->rowCount()) continue;
        $ttl = $row['expires_at'] ? strtotime($row['expires_at'] . ' UTC') - time() : 86400;
        if ($ttl <= 0) continue;
        $payload = TaskAlerts::message($row) + ['id' => (string)$row['id'], 'taskId' => (int)$row['task_id']];
        try {
            $subscription = Minishlink\WebPush\Subscription::create([
                'endpoint' => $row['endpoint'], 'publicKey' => $row['public_key'],
                'authToken' => $row['authentication_secret'], 'contentEncoding' => 'aes128gcm',
            ]);
            $result = $push->sendOneNotification($subscription, json_encode($payload, JSON_THROW_ON_ERROR), [
                'TTL' => $ttl, 'urgency' => 'high',
            ]);
            if ($result->isSuccess()) {
                (new TaskAlerts($conn))->acknowledge((int)$row['user_id'], (int)$row['id'], 'delivered');
            } elseif ($result->isSubscriptionExpired()) {
                $health->expiredSubscription();
                (new TaskAlerts($conn))->unsubscribe((int)$row['user_id'], $row['endpoint']);
            } else {
                $retrying = true;
                LoggerService::logWarning('Task push delivery will retry', ['alert_id' => $row['id']]);
            }
        } catch (Throwable $error) {
            $retrying = true;
            LoggerService::logWarning('Task push delivery will retry', ['alert_id' => $row['id']]);
        }
    }
    $health->finish($retrying ? 'retrying' : 'ok');
} catch (Throwable $error) {
    try { $health?->finish('failed'); } catch (Throwable) {}
    LoggerService::logError('Task alert job failed', ['error' => $error->getMessage()]);
    fwrite(STDERR, "Task alert job failed. Check the server log.\n");
    exit(1);
}
