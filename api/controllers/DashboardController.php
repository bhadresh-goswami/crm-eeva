<?php
require_once __DIR__.'/../services/TaskTiming.php';
require_once __DIR__.'/../services/ReportWindow.php';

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

        $counts = $conn->prepare("SELECT COUNT(*) total_tasks,
            COUNT(CASE WHEN LOWER(ts.name)='pending' THEN 1 END) pending_tasks,
            COUNT(CASE WHEN LOWER(ts.name)='assigned' THEN 1 END) assigned_tasks,
            COUNT(CASE WHEN LOWER(ts.name)='cancelled' THEN 1 END) cancelled_tasks,
            COUNT(CASE WHEN LOWER(ts.name)='completed' THEN 1 END) completed_tasks
            FROM tasks t LEFT JOIN task_status_master ts ON ts.id=t.status_id
            WHERE ".ReportWindow::RECENT);
        $counts->execute(ReportWindow::dates());
        $data = $counts->fetch(PDO::FETCH_ASSOC);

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
    public function tasksByStatus() {
        $db = new Database();
        $conn = $db->connect();
        $cols=TaskTiming::columns($conn);
        $extra='';
        foreach (['task_start_time','task_end_time','duration','clock_verified','timing_version','scheduled_start_utc','scheduled_end_utc','cancellation_reason'] as $key) {
            if (isset($cols[$key])) $extra.="t.$key, ";
        }
        $assignmentOrderColumn = in_array('created_at', $this->getTableColumns($conn, 'task_assignments'), true)
            ? 'created_at'
            : 'id';

        $status = $_GET['status'] ?? 'Pending';
        $date = $_GET['date'] ?? null;

        $query = "
            SELECT 
                t.id,
                t.title,
                t.description,
                t.due_date,
                t.start_time,
                t.end_time, {$extra}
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

            WHERE LOWER(ts.name) = LOWER(?)
        ";

        $params = [$status];
        if (!$date && ($_GET['period'] ?? '') === '3m') {
            $query .= ' AND '.ReportWindow::RECENT;
            array_push($params,...ReportWindow::dates());
        }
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
            [$s,$e,$estimated]=TaskTiming::displaySchedule($task);
            $task['schedule_et']=$s ? TaskTiming::eastern($s).($e?' → '.TaskTiming::eastern($e):'').($estimated?' (estimated)':'') : null;
            $start=$task['task_start_time'] ?? null;
            $end=$task['task_end_time'] ?? null;
            $suffix=empty($task['clock_verified'])?' (estimated)':'';
            $task['start_et']=$start?TaskTiming::eastern($start).$suffix:null;
            $task['end_et']=$end?TaskTiming::eastern($end).$suffix:null;
            $elapsed=TaskTiming::seconds($start,$end);
            $task['worked']=$elapsed!==null && (!$suffix || (isset($task['duration']) && intdiv($elapsed,60)==$task['duration']))
                ? sprintf('%02d:%02d:%02d',intdiv($elapsed,3600),intdiv($elapsed,60)%60,$elapsed%60).$suffix : null;
            unset($task['task_start_time'],$task['task_end_time'],$task['scheduled_start_utc'],$task['scheduled_end_utc']);
            $task['short_description'] = mb_substr(strip_tags($task['description'] ?? ''), 0, 80) . '...';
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
