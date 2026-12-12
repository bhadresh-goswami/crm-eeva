<?php

require_once dirname(__DIR__) . "/config/database.php";
require_once dirname(__DIR__) . "/services/EmailService.php";
require_once dirname(__DIR__) . "/services/LoggerService.php";

class DashboardController {

    // ==============================
    // ✅ SUMMARY
    // ==============================
    public function summary() {
        $db = new Database();
        $conn = $db->connect();

        $data = [];

        $data['total_tasks'] = $conn->query("SELECT COUNT(*) FROM tasks")->fetchColumn();

        $data['pending_tasks'] = $conn->query("
            SELECT COUNT(*) FROM tasks t
            JOIN task_status_master ts ON t.status_id = ts.id
            WHERE ts.name = 'Pending'
        ")->fetchColumn();

        $data['assigned_tasks'] = $conn->query("
            SELECT COUNT(*) FROM tasks t
            JOIN task_status_master ts ON t.status_id = ts.id
            WHERE ts.name = 'Assigned'
        ")->fetchColumn();

        $data['cancelled_tasks'] = $conn->query("
            SELECT COUNT(*) FROM tasks t
            JOIN task_status_master ts ON t.status_id = ts.id
            WHERE ts.name = 'Cancelled'
        ")->fetchColumn();

        $data['total_clients'] = $conn->query("SELECT COUNT(*) FROM clients")->fetchColumn();

        $data['experts_total'] = $conn->query("
            SELECT COUNT(*) FROM users WHERE role_id = 5
        ")->fetchColumn();

        $data['experts_present'] = $conn->query("
            SELECT COUNT(DISTINCT user_id)
            FROM user_sessions
            WHERE logout_time IS NULL
        ")->fetchColumn();

        $data['pending_payment_updates'] = $conn->query("
            SELECT COUNT(DISTINCT t.id)
            FROM tasks t
            LEFT JOIN task_status_master ts ON ts.id = t.status_id
            LEFT JOIN invoice_items ii ON ii.task_id = t.id
            WHERE LOWER(COALESCE(ts.name, '')) = 'completed'
              AND (
                COALESCE(t.total_amount, 0) = 0
                OR ii.status = 'not_paid'
                OR ii.id IS NULL
              )
        ")->fetchColumn();

        $data['pending_payment_amount'] = $conn->query("
            SELECT COALESCE(SUM(GREATEST(COALESCE(t.total_amount, 0) - COALESCE(pay.total_paid, 0), 0)), 0)
            FROM tasks t
            LEFT JOIN task_status_master ts ON ts.id = t.status_id
            LEFT JOIN (
                SELECT task_id, MAX(invoice_id) AS invoice_id
                FROM invoice_items
                GROUP BY task_id
            ) task_invoice_map ON task_invoice_map.task_id = t.id
            LEFT JOIN invoices inv ON inv.id = COALESCE(t.invoice_id, task_invoice_map.invoice_id)
            LEFT JOIN (
                SELECT invoice_id, COALESCE(SUM(amount_paid), 0) AS total_paid
                FROM invoice_payments
                GROUP BY invoice_id
            ) pay ON pay.invoice_id = inv.id
            WHERE LOWER(COALESCE(ts.name, '')) = 'completed'
              AND (
                GREATEST(COALESCE(t.total_amount, 0) - COALESCE(pay.total_paid, 0), 0) > 0
                OR COALESCE(t.total_amount, 0) = 0
              )
        ")->fetchColumn();

        $data['blocked_invoices'] = $conn->query("
            SELECT COUNT(DISTINCT t.client_id)
            FROM tasks t
            LEFT JOIN task_status_master ts ON ts.id = t.status_id
            LEFT JOIN invoice_items ii ON ii.task_id = t.id
            WHERE LOWER(COALESCE(ts.name, '')) = 'completed'
              AND (
                COALESCE(t.total_amount, 0) = 0
                OR ii.status = 'not_paid'
                OR ii.id IS NULL
              )
        ")->fetchColumn();

        echo json_encode($data);
    }

    // ==============================
    // ✅ TASKS SUMMARY (SAFE)
    // ==============================
    public function tasks() {
        try {
            $db = new Database();
            $conn = $db->connect();

            $stmt = $conn->prepare("
                SELECT
                    COUNT(*) as total_tasks,
                    SUM(CASE WHEN status_id = 1 THEN 1 ELSE 0 END) as pending_tasks,
                    SUM(CASE WHEN status_id = 2 THEN 1 ELSE 0 END) as assigned_tasks
                FROM tasks
            ");
            $stmt->execute();
            $result = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$result) {
                echo json_encode([
                    "success" => true,
                    "data" => [
                        "total_tasks" => 0,
                        "pending_tasks" => 0,
                        "assigned_tasks" => 0,
                    ],
                ]);
                return;
            }

            echo json_encode([
                "success" => true,
                "data" => [
                    "total_tasks" => (int)($result['total_tasks'] ?? 0),
                    "pending_tasks" => (int)($result['pending_tasks'] ?? 0),
                    "assigned_tasks" => (int)($result['assigned_tasks'] ?? 0),
                ],
            ]);
        } catch (Exception $e) {
            LoggerService::logError('Dashboard API failed', [
                'error' => $e->getMessage(),
            ]);
            http_response_code(200);
            echo json_encode([
                "success" => false,
                "message" => "Dashboard data failed",
                "error" => $e->getMessage(),
            ]);
            return;
        }
    }


    // ==============================
    // ✅ TASKS BY STATUS (FIXED)
    // ==============================
    public function tasksByStatus(bool $managerSections = false) {
        $db = new Database();
        $conn = $db->connect();
        $assignmentOrderColumn = in_array('created_at', $this->getTableColumns($conn, 'task_assignments'), true)
            ? 'created_at'
            : 'id';

        $status = $_GET['status'] ?? 'Pending';
        $date = $_GET['date'] ?? null;

        $conditions = 'LOWER(ts.name) = LOWER(?)';
        $params = [$status];
        if ($managerSections) {
            $conditionByStatus = [
                'pending' => "LOWER(ts.name) = 'pending' AND ta.user_id IS NULL",
                'assigned' => "(LOWER(ts.name) = 'assigned' OR (LOWER(ts.name) = 'pending' AND ta.user_id IS NOT NULL))",
                'in progress' => "LOWER(ts.name) IN ('active', 'in progress')",
            ];
            $section = $conditionByStatus[strtolower(trim((string)$status))] ?? null;
            if ($section !== null) {
                $conditions = $section;
                $params = [];
            }
        }

        $query = "
            SELECT 
                t.id,
                t.title,
                t.description,
                t.due_date,
                t.start_time,
                t.end_time,
                COALESCE(tt.name, '') as support_type,

                COALESCE(cl.company_name, cl.name, '') as company_name,
                COALESCE(cl.company_name, cl.name, '') as client_name,
                cand.name as candidate_name,

                ts.name as status,
                ta.user_id as assigned_to_id,
                u.name as assigned_to_name

            FROM tasks t

            LEFT JOIN clients cl ON t.client_id = cl.id
            LEFT JOIN candidates cand ON t.candidate_id = cand.id
            LEFT JOIN task_types tt ON tt.id = t.task_type_id
            LEFT JOIN task_status_master ts ON t.status_id = ts.id

            LEFT JOIN task_assignments ta ON ta.id = (
                SELECT ta2.id
                FROM task_assignments ta2
                WHERE ta2.task_id = t.id
                  AND ta2.is_active = 1
                ORDER BY ta2.{$assignmentOrderColumn} DESC
                LIMIT 1
            )
            LEFT JOIN users u ON ta.user_id = u.id

            WHERE {$conditions}
        ";

        if ($date) {
            $query .= " AND DATE(t.due_date) = ?";
            $params[] = $date;
        }

        $query .= "
            ORDER BY t.id DESC
        ";

        $stmt = $conn->prepare($query);

        $stmt->execute($params);

        $tasks = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($tasks as &$task) {
            $task['short_description'] = substr(strip_tags((string)$task['description']), 0, 80) . '...';
        }

        error_log("[DashboardController::tasksByStatus] input_status={$status}; input_date={$date}; rows=" . count($tasks));
        error_log("[DashboardController::tasksByStatus] sql=" . preg_replace('/\s+/', ' ', trim($query)));

        echo json_encode([
            "success" => true,
            "data" => $tasks
        ]);
    }


    // ==============================
    // ✅ AVAILABLE EXPERTS (FIXED)
    // ==============================
    public function availableExperts() {
    $db = new Database();
    $conn = $db->connect();

    $date = $_GET['date'];
    $start = $_GET['start_time'];
    $end = $_GET['end_time'];

    $stmt = $conn->prepare("
        SELECT 
            u.id,
            u.name,
            CASE
                WHEN overlap.task_id IS NULL THEN 'available'
                ELSE 'not_available'
            END AS status
        FROM users u
        JOIN roles r ON u.role_id = r.id
        LEFT JOIN (
            SELECT ta.user_id, ta.task_id
            FROM task_assignments ta
            JOIN tasks t ON ta.task_id = t.id
            LEFT JOIN task_status_master ts ON t.status_id = ts.id
            WHERE DATE(t.due_date) = ?
              AND ta.is_active = 1
              AND NOT (
                  t.end_time <= ? 
                  OR t.start_time >= ?
              )
              AND (
                  ts.id IS NULL
                  OR LOWER(ts.name) <> 'cancelled'
              )
        ) overlap ON overlap.user_id = u.id
        WHERE r.name = 'technical expert'
        AND LOWER(COALESCE(u.status, 'inactive')) = 'active'
        ORDER BY u.name ASC
    ");

    $stmt->execute([$date, $start, $end]);

    $experts = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($experts as &$expert) {
        $expert['is_available'] = $expert['status'] === 'available';
    }

    echo json_encode([
        "data" => $experts
    ]);
}


    // ==============================
    // ✅ ASSIGN / REASSIGN TASK
    // ==============================
    public function assignTask($actorUserId = null) {
        $data = json_decode(file_get_contents("php://input"));

        $db = new Database();
        $conn = $db->connect();

        try {
            $taskId = (int)$data->task_id;
            $expertId = (int)$data->expert_id;

            $conn->beginTransaction();
            $taskLockStmt = $conn->prepare("
                SELECT id
                FROM tasks
                WHERE id = ?
                FOR UPDATE
            ");
            $taskLockStmt->execute([$taskId]);
            if ((int)$taskLockStmt->fetchColumn() <= 0) {
                $conn->rollBack();
                http_response_code(404);
                echo json_encode(["success" => false, "message" => "Task not found"]);
                return;
            }

            if ($this->activateOnlyExistingAssignmentForSameUser($conn, $taskId, $expertId)) {
                $conn->commit();
                echo json_encode(["success" => false, "message" => "Task is already assigned to selected expert."]);
                return;
            }

            $this->deactivateTaskAssignments($conn, $taskId);

            $this->insertActiveTaskAssignment($conn, $taskId, $expertId, $actorUserId);

            // UPDATE STATUS → Assigned
            $status_id = $conn->query("
                SELECT id FROM task_status_master WHERE name='Assigned' LIMIT 1
            ")->fetchColumn();

            $stmt2 = $conn->prepare("
                UPDATE tasks
                SET status_id = ?
                WHERE id = ?
            ");

            $stmt2->execute([$status_id, $taskId]);
            $conn->commit();

            $emailResult = EmailService::sendTaskNotification($taskId, 'assigned', null, $actorUserId, $expertId);

            echo json_encode([
                "success" => true,
                "message" => "Task assigned / reassigned successfully",
                "email_status" => $emailResult['email_status'] ?? 'failed',
                "email_error" => $emailResult['email_error'] ?? null,
            ]);
        } catch (Exception $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            LoggerService::logError('Dashboard task assign failed', [
                'task_id' => $data->task_id ?? null,
                'expert_id' => $data->expert_id ?? null,
                'assigned_by' => $actorUserId,
                'error' => $e->getMessage()
            ]);
            http_response_code(500);
            echo json_encode([
                "success" => false,
                "message" => "Something went wrong. Please try again."
            ]);
        }
    }

    private function deactivateTaskAssignments(PDO $conn, int $taskId): void {
        $assignmentColumns = $this->getTableColumns($conn, 'task_assignments');
        $updatedAtClause = in_array('updated_at', $assignmentColumns, true) ? ', updated_at = NOW()' : '';

        $stmt = $conn->prepare("
            UPDATE task_assignments
            SET is_active = 0{$updatedAtClause}
            WHERE task_id = ?
        ");
        $stmt->execute([$taskId]);
    }

    private function activateOnlyExistingAssignmentForSameUser(PDO $conn, int $taskId, int $userId): bool {
        $stmt = $conn->prepare("
            SELECT id, user_id
            FROM task_assignments
            WHERE task_id = ? AND is_active = 1
            ORDER BY id DESC
        ");
        $stmt->execute([$taskId]);
        $activeAssignments = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!$activeAssignments || (int)$activeAssignments[0]['user_id'] !== $userId) {
            return false;
        }

        $latestActiveAssignmentId = (int)$activeAssignments[0]['id'];
        $conn->prepare("
            UPDATE task_assignments
            SET is_active = CASE WHEN id = ? THEN 1 ELSE 0 END
            WHERE task_id = ?
        ")->execute([$latestActiveAssignmentId, $taskId]);

        return true;
    }

    private function insertActiveTaskAssignment(PDO $conn, int $taskId, int $userId, $assignedByUserId = null): void {
        $assignmentColumns = $this->getTableColumns($conn, 'task_assignments');
        $insertColumns = ['task_id', 'user_id', 'is_active'];
        $insertValues = [$taskId, $userId, 1];

        if (in_array('assigned_by', $assignmentColumns, true)) {
            $insertColumns[] = 'assigned_by';
            $insertValues[] = $assignedByUserId;
        } elseif (in_array('assigned_by_id', $assignmentColumns, true)) {
            $insertColumns[] = 'assigned_by_id';
            $insertValues[] = $assignedByUserId;
        }

        $timeColumns = ['assigned_at', 'created_at'];
        foreach ($timeColumns as $timeColumn) {
            if (in_array($timeColumn, $assignmentColumns, true)) {
                $insertColumns[] = $timeColumn;
            }
        }

        $placeholders = array_fill(0, count($insertValues), '?');
        foreach ($timeColumns as $timeColumn) {
            if (in_array($timeColumn, $assignmentColumns, true)) {
                $placeholders[] = 'NOW()';
            }
        }

        $columnList = implode(', ', $insertColumns);
        $placeholderList = implode(', ', $placeholders);

        $stmt = $conn->prepare("
            INSERT INTO task_assignments ({$columnList})
            VALUES ({$placeholderList})
        ");
        $stmt->execute($insertValues);
    }

    private function getTableColumns(PDO $conn, string $tableName): array {
        $stmt = $conn->prepare("SHOW COLUMNS FROM {$tableName}");
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn ($row) => (string)$row['Field'], $rows);
    }


    public function managerExpertSessions(): void {
        $conn = (new Database())->connect();
        $rows = $conn->query("
            SELECT u.id, u.name,
                CASE
                    WHEN latest_session.status = 'logged_out' THEN 'offline'
                    WHEN latest_session.login_time IS NULL
                         OR latest_session.login_time < NOW() - INTERVAL 8 HOUR THEN 'unknown'
                    WHEN latest_session.status = 'break' THEN 'break'
                    WHEN latest_session.status = 'logged_in' THEN 'signed_in'
                    ELSE 'unknown'
                END AS session_status
            FROM users u
            JOIN roles r ON r.id = u.role_id
            LEFT JOIN user_sessions latest_session ON latest_session.id = (
                SELECT latest.id FROM user_sessions latest
                WHERE latest.user_id = u.id
                ORDER BY latest.created_date DESC, latest.id DESC LIMIT 1
            )
            WHERE LOWER(TRIM(r.name)) IN ('expert', 'technical expert')
                AND LOWER(u.status) = 'active'
            ORDER BY u.name, u.id
        ")->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['success' => true, 'data' => $rows]);
    }

    public function managerRevenue(): void {
        $zone = new DateTimeZone('America/New_York');
        $today = new DateTimeImmutable('today', $zone);
        $from = (string)($_GET['from'] ?? $today->modify('first day of this month')->format('Y-m-d'));
        $to = (string)($_GET['to'] ?? $today->format('Y-m-d'));
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $from, $zone);
        $end = DateTimeImmutable::createFromFormat('!Y-m-d', $to, $zone);
        if (!$start || !$end || $start->format('Y-m-d') !== $from || $end->format('Y-m-d') !== $to
            || $start > $end || $start->diff($end)->days > 365) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Choose a valid invoice date range of up to 366 days.']);
            return;
        }

        // Filter by creation timestamp using ET day boundaries. MySQL compares the
        // converted instants in the session timezone, including during DST changes.
        $stmt = (new Database())->connect()->prepare("
            SELECT i.id, UNIX_TIMESTAMP(i.created_at) AS created_at_epoch,
                COALESCE(NULLIF(TRIM(i.currency), ''), 'INR') AS currency,
                COALESCE(c.company_name, c.name, 'Unknown client') AS client_name,
                i.client_id, COALESCE(i.total_amount, 0) AS billed,
                LEAST(GREATEST(COALESCE(i.total_amount, 0), 0), GREATEST(0,
                    COALESCE(payment.collected, CASE WHEN i.status = 'paid'
                        THEN i.total_amount ELSE items.paid_amount END, 0))) AS collected
            FROM invoices i
            LEFT JOIN clients c ON c.id = i.client_id
            LEFT JOIN (
                SELECT invoice_id, SUM(COALESCE(amount_paid, 0)) AS collected
                FROM invoice_payments GROUP BY invoice_id
            ) payment ON payment.invoice_id = i.id
            LEFT JOIN (
                SELECT invoice_id, SUM(COALESCE(amount, 0)) AS paid_amount
                FROM invoice_items WHERE status IN ('paid', 'settled') GROUP BY invoice_id
            ) items ON items.invoice_id = i.id
            WHERE i.created_at >= FROM_UNIXTIME(?) AND i.created_at < FROM_UNIXTIME(?)
            ORDER BY i.created_at, i.id
        ");
        $stmt->execute([$start->getTimestamp(), $end->modify('+1 day')->getTimestamp()]);
        echo json_encode(['success' => true, 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }

    // ==============================
    // ✅ EXPERT LIST
    // ==============================
    public function experts() {
        $db = new Database();
        $conn = $db->connect();

        $stmt = $conn->prepare("
            SELECT u.id, u.name
            FROM users u
            JOIN roles r ON u.role_id = r.id
            WHERE r.name = 'technical expert'
        ");

        $stmt->execute();

        echo json_encode([
            "data" => $stmt->fetchAll(PDO::FETCH_ASSOC)
        ]);
    }
}
?>
