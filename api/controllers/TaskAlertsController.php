<?php

require_once dirname(__DIR__) . '/services/TaskAlerts.php';

require_once __DIR__ . '/../services/SchemaAvailability.php';
require_once __DIR__ . '/../utils/jwt.php';

class TaskAlertsController
{
    public function handle(int $userId, string $method): void
    {
        if ($userId < 1) {
            http_response_code(401);
            echo json_encode(['message' => 'Sign in to view task alerts.']);
            return;
        }
        if (!JWTHandler::signingEnabled()) {
            $this->unavailable($method);
            return;
        }
        $conn = (new Database())->connect();
        if (!SchemaAvailability::hasTable($conn, 'task_alert_events')
            || !SchemaAvailability::hasTable($conn, 'task_alert_push_subscriptions')) {
            $this->unavailable($method);
            return;
        }
        $alerts = new TaskAlerts($conn);
        if ($method === 'GET') {
            $publicKey = getenv('TASK_ALERT_VAPID_PUBLIC_KEY');
            $pushConfigured = $publicKey && getenv('TASK_ALERT_VAPID_PRIVATE_KEY')
                && getenv('TASK_ALERT_VAPID_SUBJECT');
            echo json_encode(['data' => $alerts->listFor($userId), 'push_public_key' => $pushConfigured ? $publicKey : null]);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true);
        try {
            switch ($data['action'] ?? '') {
                case 'subscribe':
                    $alerts->subscribe($userId, $data);
                    break;
                case 'unsubscribe':
                    $alerts->unsubscribe($userId, (string)($data['endpoint'] ?? ''));
                    break;
                case 'read':
                case 'delivered':
                    $id = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    if (!$id) throw new InvalidArgumentException('An alert ID is required.');
                    $alerts->acknowledge($userId, $id, $data['action']);
                    break;
                default:
                    throw new InvalidArgumentException('Unsupported alert action.');
            }
            echo json_encode(['success' => true]);
        } catch (InvalidArgumentException $error) {
            http_response_code(422);
            echo json_encode(['message' => $error->getMessage()]);
        }
    }
    private function unavailable(string $method): void
    {
        $message = 'Task alerts are awaiting server setup.';
        if ($method === 'GET') {
            echo json_encode(['data' => [], 'push_public_key' => null, 'available' => false, 'message' => $message]);
            return;
        }
        http_response_code(503);
        echo json_encode(['message' => $message]);
    }
}
