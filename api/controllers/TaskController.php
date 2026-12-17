<?php
require_once __DIR__.'/../services/ReportWindow.php';
require_once dirname(__DIR__) . '/services/TaskTiming.php';
require_once dirname(__DIR__) . '/services/TaskDuration.php';

require_once dirname(__DIR__) . "/config/database.php";
require_once dirname(__DIR__) . "/services/EmailService.php";
require_once dirname(__DIR__) . "/services/LoggerService.php";
require_once dirname(__DIR__) . "/services/FeedbackEligibility.php";

class TaskController {
    public function loadFilterOptions(bool $reports=false) {
        try {
            $db = new Database();
            $conn = $db->connect();

            $taskColumns = $this->getTableColumns($conn, 'tasks');
            $clientColumns = $this->getTableColumns($conn, 'clients');
            $hasTaskClientId = in_array('client_id', $taskColumns, true);
            $hasTaskCompanyName = in_array('company_name', $taskColumns, true);
            $hasClientCompanyName = in_array('company_name', $clientColumns, true);

            $companyValueExpr = $hasClientCompanyName
                ? "COALESCE(c.company_name, c.name, '')"
                : "COALESCE(c.name, '')";

            if ($hasTaskClientId) {
                $companiesSql = "SELECT DISTINCT TRIM({$companyValueExpr}) AS value FROM tasks t LEFT JOIN clients c ON c.id = t.client_id WHERE TRIM({$companyValueExpr}) <> '' ORDER BY value ASC";
            } elseif ($hasTaskCompanyName) {
                $companiesSql = "SELECT DISTINCT TRIM(COALESCE(t.company_name, '')) AS value FROM tasks t WHERE TRIM(COALESCE(t.company_name, '')) <> '' ORDER BY value ASC";
            } else {
                $companiesSql = "SELECT DISTINCT TRIM({$companyValueExpr}) AS value FROM clients c WHERE TRIM({$companyValueExpr}) <> '' ORDER BY value ASC";
            }

            $companyRows = $conn->query("SELECT c.id, TRIM({$companyValueExpr}) AS name FROM clients c WHERE TRIM({$companyValueExpr}) <> '' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
            $statuses = $conn->query("SELECT DISTINCT TRIM(COALESCE(ts.name, '')) AS value FROM task_status_master ts WHERE TRIM(COALESCE(ts.name, '')) <> '' ORDER BY value ASC")->fetchAll(PDO::FETCH_COLUMN);
            $assignees = $conn->query("SELECT DISTINCT u.id, TRIM(u.name) AS name FROM users u INNER JOIN task_assignments ta ON ta.user_id = u.id WHERE TRIM(COALESCE(u.name, '')) <> '' AND (u.status = 1 OR u.status = 'active' OR u.status = '1' OR u.status IS NULL) ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
            $taskTypes = $conn->query("SELECT DISTINCT id, TRIM(name) AS name FROM task_types WHERE TRIM(COALESCE(name, '')) <> '' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                'success' => true,
                'data' => [
                    'companies' => $companyRows,
                    'statuses' => array_values(array_filter($statuses, fn($v) => is_string($v) && trim($v) !== '')),
                    'assignees' => $assignees,
                    'task_types' => $taskTypes,
                    'candidates' => $reports ? $conn->query("SELECT c.id,TRIM(c.name) AS name
                        FROM candidates c INNER JOIN (SELECT DISTINCT candidate_id FROM tasks) t ON t.candidate_id=c.id
                        WHERE TRIM(c.name)<>'' ORDER BY c.name,c.id")->fetchAll(PDO::FETCH_ASSOC) : [],
                ],
            ]);
        } catch (Throwable $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
    }
    private function ensureTaskTimingColumns(PDO $conn): void {
        $columns = $this->getTableColumns($conn, 'tasks');
        if (!in_array('task_start_time', $columns, true)) {
            $conn->exec("ALTER TABLE tasks ADD COLUMN task_start_time DATETIME NULL");
        }
        if (!in_array('task_end_time', $columns, true)) {
            $conn->exec("ALTER TABLE tasks ADD COLUMN task_end_time DATETIME NULL");
        }
    }
    public function expertTasks($user_id) {

        try {
            $db = new Database();
            $conn = $db->connect();

            $expertUserId = (int)$user_id;
            if ($expertUserId<=0) {
                http_response_code(401);
                echo json_encode(['success'=>false,'message'=>'Please sign in again.']);
                return;
            }

            $taskColumns = $this->getTableColumns($conn, 'tasks');
            $assignmentColumns = $this->getTableColumns($conn, 'task_assignments');
            $feedbackColumns = $this->getTableColumns($conn, 'task_feedback');
            $taskFilesColumns = $this->getTableColumns($conn, 'task_files');

            $hasIsActive = in_array('is_active', $assignmentColumns, true);
            $hasAssignedBy = in_array('assigned_by', $assignmentColumns, true);
            $hasAssignedById = in_array('assigned_by_id', $assignmentColumns, true);
            $hasFileUrl = in_array('file_url', $taskColumns, true);
            $hasFile = in_array('file', $taskColumns, true);
            $hasAttachment = in_array('attachment', $taskColumns, true);
            $hasAttachmentUrl = in_array('attachment_url', $taskColumns, true);
            $hasUploadedFile = in_array('uploaded_file', $taskColumns, true);
            $hasTaskStartTime = in_array('task_start_time', $taskColumns, true);
            $hasTaskEndTime = in_array('task_end_time', $taskColumns, true);
            $hasFeedbackOverall = in_array('overall', $feedbackColumns, true);
            $hasTaskFilesFileUrl = in_array('file_url', $taskFilesColumns, true);

            $userIds = $this->getHierarchyUserIds($conn, $expertUserId);
            if (count($userIds) === 0) {
                echo json_encode(["success" => true, "data" => []]);
                return;
            }

            $status = isset($_GET['status']) ? trim((string)$_GET['status']) : '';
            $fromDate = isset($_GET['from_date']) ? trim((string)$_GET['from_date']) : '';
            $toDate = isset($_GET['to_date']) ? trim((string)$_GET['to_date']) : '';
            $taskTypeId = isset($_GET['task_type_id']) ? (int)$_GET['task_type_id'] : 0;
            $activeOnly = !empty($_GET['active_only']) && (string)$_GET['active_only'] !== '0';
            $feedbackOnly = !empty($_GET['feedback_only']) && (string)$_GET['feedback_only'] !== '0';

            $placeholders = implode(',', array_fill(0, count($userIds), '?'));

            $assignedByExpr = "''";
            $assignedByJoin = '';
            if ($hasAssignedBy) {
                $assignedByExpr = "COALESCE(assigned_by_user.name, '')";
                $assignedByJoin = " LEFT JOIN users assigned_by_user ON assigned_by_user.id = ta.assigned_by";
            } elseif ($hasAssignedById) {
                $assignedByExpr = "COALESCE(assigned_by_user.name, '')";
                $assignedByJoin = " LEFT JOIN users assigned_by_user ON assigned_by_user.id = ta.assigned_by_id";
            }

            $activeWhere = $hasIsActive ? "AND (ta2.is_active = 1 OR t.task_end_time IS NOT NULL)" : '';
            $taskStartExpr = $hasTaskStartTime ? 't.task_start_time' : 'NULL';
            $taskEndExpr = $hasTaskEndTime ? 't.task_end_time' : 'NULL';
            $fileUrlExpr = "''";
            if ($hasFileUrl) {
                $fileUrlExpr = "COALESCE(t.file_url, '')";
            } elseif ($hasFile) {
                $fileUrlExpr = "COALESCE(t.file, '')";
            } elseif ($hasAttachment) {
                $fileUrlExpr = "COALESCE(t.attachment, '')";
            } elseif ($hasAttachmentUrl) {
                $fileUrlExpr = "COALESCE(t.attachment_url, '')";
            } elseif ($hasUploadedFile) {
                $fileUrlExpr = "COALESCE(t.uploaded_file, '')";
            }
            if ($hasTaskFilesFileUrl) {
                $fileUrlExpr = "COALESCE(NULLIF({$fileUrlExpr}, ''), COALESCE(tf_latest.file_url, ''))";
            }
            $feedbackOverallExpr = $hasFeedbackOverall ? 'COALESCE(tfb.overall, 0)' : '0';

            if ($hasAssignedBy) {
                $queryAssignedByExpr = "COALESCE(assigned_by_user.name, '')";
                $assignedByJoin = " LEFT JOIN users assigned_by_user ON assigned_by_user.id = ta.assigned_by";
                $assignedByExpr = $queryAssignedByExpr;
            }

            $hasSchedule = in_array('scheduled_end_utc',$taskColumns,true) && in_array('scheduled_start_utc',$taskColumns,true);
            $deadline = $hasSchedule ? 'UNIX_TIMESTAMP(t.scheduled_end_utc)' : 'NULL';
            $plan = $hasSchedule ? 'TIMESTAMPDIFF(MINUTE,t.scheduled_start_utc,t.scheduled_end_utc)' : 'FLOOR(MOD(TIME_TO_SEC(t.end_time)-TIME_TO_SEC(t.start_time)+86400,86400)/60)';
            $verifiedStart = in_array('clock_verified',$taskColumns,true) ? "IF(t.clock_verified,{$taskStartExpr},NULL)" : 'NULL';
            $query = "
                SELECT
                    t.id AS task_id,
                    COALESCE(cand.name, '') AS candidate_name,
                    COALESCE(cl.company_name, cl.name, '') AS company_name,
                    COALESCE(t.title, '') AS title,
                    COALESCE(t.description, '') AS description,
                    t.due_date, {$deadline} AS end_epoch, UNIX_TIMESTAMP({$verifiedStart}) AS started_epoch,
                    t.start_time,
                    t.end_time,
                    {$verifiedStart} AS task_start_time,
                    {$taskEndExpr} AS task_end_time,
                    {$plan} AS duration,
                    COALESCE(tt.name, '') AS support_type,
                    COALESCE(tt.name, '') AS task_type,
                    COALESCE(t.status_id, 0) AS status_id,
                    COALESCE(ts.name, '') AS status_name,
                    ta.user_id AS assigned_to_id,
                    COALESCE(assigned_to_user.name, '') AS assigned_to_name,
                    {$assignedByExpr} AS assigned_by_name,
                    CASE WHEN ta.user_id = ? THEN 1 ELSE 0 END AS is_own_task,
                    {$fileUrlExpr} AS file_url,
                    {$feedbackOverallExpr} AS feedback_overall,
                    CASE WHEN tfb.id IS NULL THEN 'ADD' ELSE 'VIEW' END AS feedback_action
                FROM tasks t
                INNER JOIN task_assignments ta ON ta.id = (
                    SELECT ta2.id
                    FROM task_assignments ta2
                    WHERE ta2.task_id = t.id
                      {$activeWhere}
                    ORDER BY ta2.id DESC
                    LIMIT 1
                )
                LEFT JOIN candidates cand ON cand.id = t.candidate_id
                LEFT JOIN clients cl ON cl.id = t.client_id
                LEFT JOIN task_status_master ts ON ts.id = t.status_id
                LEFT JOIN task_types tt ON tt.id = t.task_type_id
                LEFT JOIN users assigned_to_user ON assigned_to_user.id = ta.user_id
                {$assignedByJoin}
                LEFT JOIN (
                    SELECT tf1.task_id, tf1.file_url
                    FROM task_files tf1
                    INNER JOIN (
                        SELECT task_id, MAX(id) AS max_id
                        FROM task_files
                        GROUP BY task_id
                    ) tf2 ON tf2.max_id = tf1.id
                ) tf_latest ON tf_latest.task_id = t.id
                LEFT JOIN task_feedback tfb ON tfb.task_id = t.id
                WHERE ta.user_id IN ($placeholders)
            ";

            $params = array_merge([$expertUserId], array_map('intval', $userIds));

            if ($status !== '' && strtolower($status) !== 'all') {
                $query .= " AND LOWER(COALESCE(ts.name, '')) = LOWER(?)";
                $params[] = $status;
            }
            if ($fromDate !== '') {
                $query .= " AND DATE(t.due_date) >= ?";
                $params[] = $fromDate;
            }
            if ($toDate !== '') {
                $query .= " AND DATE(t.due_date) <= ?";
                $params[] = $toDate;
            }
            if ($taskTypeId > 0) {
                $query .= " AND t.task_type_id = ?";
                $params[] = $taskTypeId;
            }
            if ($activeOnly) {
                $query .= " AND LOWER(COALESCE(ts.name, '')) IN ('pending', 'assigned', 'in progress', 'active')";
            }
            if ($feedbackOnly) {
                $query .= ' AND ' . FeedbackEligibility::sql('tt.name', 'ts.name');
            }

            $query .= " ORDER BY t.due_date DESC, t.start_time DESC, t.id DESC";

            $stmt = $conn->prepare($query);
            $stmt->execute($params);
            $tasks = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (!$hasSchedule) self::legacyDeadlines($tasks,'start_time','end_time');

            echo json_encode([
                'success' => true,
                'data' => $tasks,
            ]);
        } catch (Throwable $e) {
            error_log('Expert tasks: '.$e->getMessage());
            http_response_code(500);
            echo json_encode(['success'=>false,'message'=>'Unable to load expert tasks.']);
        }
    }

    private function getTableColumns(PDO $conn, string $tableName): array {
        $stmt = $conn->prepare("SHOW COLUMNS FROM {$tableName}");
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn ($row) => (string)$row['Field'], $rows);
    }

    private function getHierarchyUserIds(PDO $conn, int $rootUserId): array {
        $stmt = $conn->prepare("SELECT id FROM users WHERE team_lead_id = ?");
        $stmt->execute([$rootUserId]);
        $subUserIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        return array_values(array_unique(array_merge([$rootUserId], $subUserIds)));
    }



    public function LoadTaskForFeedback() {
        try {
            $db = new Database();
            $conn = $db->connect();
            $taskColumns = $this->getTableColumns($conn, 'tasks');
            $assignmentColumns = $this->getTableColumns($conn, 'task_assignments');
            $hasTaskStartTime = in_array('task_start_time', $taskColumns, true);
            $hasTaskEndTime = in_array('task_end_time', $taskColumns, true);
            $hasIsActive = in_array('is_active', $assignmentColumns, true);
            $times = TaskTiming::reportFields($conn);
            $assignmentJoin = $hasIsActive
                ? "LEFT JOIN task_assignments ta ON ta.task_id = t.id AND ta.is_active = 1"
                : "LEFT JOIN task_assignments ta ON ta.task_id = t.id";

            $payload = json_decode(file_get_contents("php://input"), true) ?: [];

            $search = trim((string)($payload['search'] ?? ''));
            $dateFrom = trim((string)($payload['date_from'] ?? ''));
            $dateTo = trim((string)($payload['date_to'] ?? ''));
            $page = max(1, (int)($payload['page'] ?? 1));
            $limit = max(1, min(100, (int)($payload['limit'] ?? 10)));
            $offset = ($page - 1) * $limit;

            $allowedSort = [
                'task_date' => 't.due_date',
                'candidate_name' => 'cand.name',
                'task_type' => 'tt.name',
                'status_name' => 'ts.name',
                'duration' => 't.duration',
            ];

            $sortByKey = strtolower(trim((string)($payload['sort_by'] ?? 'task_date')));
            $sortOrder = strtoupper(trim((string)($payload['sort_order'] ?? 'DESC'))) === 'ASC' ? 'ASC' : 'DESC';
            $sortColumn = $allowedSort[$sortByKey] ?? 't.due_date';

            $where = [FeedbackEligibility::sql('tt.name', 'ts.name')];
            $params = [];

            if ($search !== '') {
                $where[] = "(cand.name LIKE ? OR tt.name LIKE ? OR ts.name LIKE ? OR CAST(t.id AS CHAR) LIKE ?)";
                $like = '%' . $search . '%';
                array_push($params, $like, $like, $like, $like);
            }

            if ($dateFrom !== '') {
                $where[] = 'DATE(t.due_date) >= ?';
                $params[] = $dateFrom;
            }

            if ($dateTo !== '') {
                $where[] = 'DATE(t.due_date) <= ?';
                $params[] = $dateTo;
            }

            $whereClause = implode(' AND ', $where);

            $countSql = "
                SELECT COUNT(DISTINCT t.id)
                FROM tasks t
                LEFT JOIN candidates cand ON cand.id = t.candidate_id
                LEFT JOIN task_types tt ON tt.id = t.task_type_id
                LEFT JOIN task_status_master ts ON ts.id = t.status_id
                LEFT JOIN task_feedback tf ON tf.task_id = t.id
                {$assignmentJoin}
                LEFT JOIN users u ON u.id = ta.user_id
                WHERE {$whereClause}
            ";

            $countStmt = $conn->prepare($countSql);
            $countStmt->execute($params);
            $totalRecords = (int)$countStmt->fetchColumn();
            $totalPages = max(1, (int)ceil($totalRecords / $limit));

            $dataSql = "
                SELECT
                    t.id,
                    DATE(t.due_date) AS task_date,
                    COALESCE(cand.name, '') AS candidate_name,
                    COALESCE(tt.name, '') AS task_type,
                    COALESCE(ts.name, '') AS status_name,
                    {$times['duration']} AS duration,
                    {$times['start']} AS actual_from_time,
                    {$times['end']} AS actual_to_time,
                    tf.id AS feedback_id
                FROM tasks t
                LEFT JOIN candidates cand ON cand.id = t.candidate_id
                LEFT JOIN task_types tt ON tt.id = t.task_type_id
                LEFT JOIN task_status_master ts ON ts.id = t.status_id
                LEFT JOIN task_feedback tf ON tf.task_id = t.id
                {$assignmentJoin}
                LEFT JOIN users u ON u.id = ta.user_id
                WHERE {$whereClause}
                ORDER BY
                    CASE WHEN tf.id IS NULL THEN 0 ELSE 1 END ASC,
                    {$sortColumn} {$sortOrder},
                    t.id DESC
                LIMIT {$limit} OFFSET {$offset}
            ";

            $stmt = $conn->prepare($dataSql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $sourceTz = new DateTimeZone('UTC');
            $estTz = new DateTimeZone('America/New_York');

            $items = array_map(function ($row) use ($sourceTz, $estTz) {
                $taskDate = (string)($row['task_date'] ?? '');

                $convert = function ($value) use ($taskDate, $sourceTz, $estTz) {
                    if (!$value || !$taskDate) return null;
                    $raw = trim((string)$value);
                    if ($raw === '') return null;

                    $dateTime = DateTime::createFromFormat('Y-m-d H:i:s', $raw, $sourceTz)
                        ?: DateTime::createFromFormat('Y-m-d H:i', $raw, $sourceTz)
                        ?: DateTime::createFromFormat('Y-m-d H:i:s', "{$taskDate} {$raw}", $sourceTz)
                        ?: DateTime::createFromFormat('Y-m-d H:i', "{$taskDate} {$raw}", $sourceTz)
                        ?: DateTime::createFromFormat('H:i:s', $raw, $sourceTz)
                        ?: DateTime::createFromFormat('H:i', $raw, $sourceTz)
                        ?: DateTime::createFromFormat('Y-m-d', $taskDate, $sourceTz);

                    if (!$dateTime) {
                        try {
                            $dateTime = new DateTime("{$taskDate} {$raw}", $sourceTz);
                        } catch (Throwable $e) {
                            return null;
                        }
                    }

                    $dateTime->setTimezone($estTz);
                    return $dateTime;
                };

                $fromEst = $convert($row['actual_from_time'] ?? null);
                $toEst = $convert($row['actual_to_time'] ?? null);

                $fromText = $fromEst ? $fromEst->format('Y-m-d h:i:s A T') : null;
                $toText = $toEst ? $toEst->format('Y-m-d h:i:s A T') : null;

                return [
                    'id' => (int)$row['id'],
                    'task_date' => $taskDate,
                    'candidate_name' => (string)($row['candidate_name'] ?? ''),
                    'task_type' => (string)($row['task_type'] ?? ''),
                    'status_name' => (string)($row['status_name'] ?? ''),
                    'duration' => $row['duration'] === null ? null : (int)$row['duration'],
                    'actual_from_time_est' => $fromText,
                    'actual_to_time_est' => $toText,
                    'est_time_range' => ($fromText && $toText) ? "{$fromText} - {$toText}" : '--',
                    'has_feedback' => !empty($row['feedback_id']),
                    'feedback_id' => !empty($row['feedback_id']) ? (int)$row['feedback_id'] : null,
                ];
            }, $rows);

            echo json_encode([
                'success' => true,
                'data' => [
                    'items' => $items,
                    'pagination' => [
                        'current_page' => $page,
                        'total_pages' => $totalPages,
                        'total_records' => $totalRecords,
                        'per_page' => $limit,
                    ],
                ],
            ]);
        } catch (Throwable $e) {
            http_response_code(500);
            echo json_encode([
                'success' => false,
                'message' => 'Failed to load task reports for feedback: ' . $e->getMessage(),
            ]);
        }
    }

    public function cancelTask() {

    $data = json_decode(file_get_contents("php://input"));

    if (empty($data->task_id)) {
        echo json_encode(["error" => "task_id required"]);
        return;
    }

    $db = new Database();
    $conn = $db->connect();
    $taskId = (int)$data->task_id;

    try {
        $status_id = $conn->query("
            SELECT id FROM task_status_master WHERE name='Cancelled'
        ")->fetchColumn();

        if (!$status_id) {
            http_response_code(422);
            echo json_encode(["success" => false, "message" => "Cancelled status not configured"]);
            return;
        }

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

        $stmt = $conn->prepare("
            UPDATE tasks SET status_id=? WHERE id=?
        ");
        $stmt->execute([$status_id, $taskId]);
        $reason=trim((string)($data->reason ?? ''));
        if (in_array('cancellation_reason',$this->getTableColumns($conn,'tasks'),true)) {
            $conn->prepare("UPDATE tasks SET cancellation_reason=NULLIF(?,'') WHERE id=?")->execute([$reason,$taskId]);
        } elseif ($reason!=='') {
            $conn->rollBack();
            http_response_code(422);
            echo json_encode(['message'=>'Run manager_report_repair.sql to save cancellation reasons.']);
            return;
        }

        $this->deactivateTaskAssignments($conn, $taskId);

        $conn->commit();
        echo json_encode(["success" => true, "message" => "Task cancelled"]);
    } catch (Exception $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        LoggerService::logError('Task cancellation failed', [
            'task_id' => $taskId,
            'error' => $e->getMessage(),
        ]);
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Something went wrong. Please try again."]);
    }
}
    public function bulkAssign($assignedByUserId = null) {

    $data = json_decode(file_get_contents("php://input"));

    if (empty($data->task_ids) || empty($data->user_id)) {
        echo json_encode(["error" => "Invalid data"]);
        return;
    }

    $db = new Database();
    $conn = $db->connect();

    $status_id = $conn->query("
        SELECT id FROM task_status_master WHERE name='Assigned'
    ")->fetchColumn();

    $assigned = 0;
    $alreadyAssigned = 0;
    $notifiedTaskIds = [];
    $assignmentActorId = $assignedByUserId ?? ($data->assigned_by ?? null);

    try {
        $conn->beginTransaction();

        foreach ($data->task_ids as $task_id) {
            $taskId = (int)$task_id;
            $userId = (int)$data->user_id;

            $taskLockStmt = $conn->prepare("
                SELECT id
                FROM tasks
                WHERE id = ?
                FOR UPDATE
            ");
            $taskLockStmt->execute([$taskId]);
            if ((int)$taskLockStmt->fetchColumn() <= 0) {
                continue;
            }

            if ($this->activateOnlyExistingAssignmentForSameUser($conn, $taskId, $userId)) {
                // Repair stale Pending state when an active assignment already exists.
                $conn->prepare("UPDATE tasks SET status_id = ? WHERE id = ?")
                    ->execute([(int)$status_id, $taskId]);
                $alreadyAssigned++;
                continue;
            }

            $this->deactivateTaskAssignments($conn, $taskId);

            $this->insertActiveTaskAssignment($conn, $taskId, $userId, $assignmentActorId);

            $conn->prepare("
                UPDATE tasks SET status_id=? WHERE id=?
            ")->execute([$status_id, $taskId]);
            $assigned++;
            $notifiedTaskIds[] = $taskId;
        }

        $conn->commit();
    } catch (Exception $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        LoggerService::logError('Bulk task assign failed', ['error' => $e->getMessage()]);
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Something went wrong. Please try again."]);
        return;
    }

    $emailResults = [];
    foreach ($notifiedTaskIds as $taskId) {
        $emailResults[$taskId] = EmailService::sendTaskNotification($taskId, 'assigned', null, $assignmentActorId, (int)$data->user_id);
    }

    $message = $assigned === 0 && $alreadyAssigned > 0
        ? "Task is already assigned to selected expert."
        : "Bulk assign done";

    echo json_encode([
        "success" => true,
        "message" => $message,
        "assigned_count" => $assigned,
        "already_assigned_count" => $alreadyAssigned,
        "email_results" => $emailResults,
    ]);
}
    public function bulkUpdateStatus() {

    $data = json_decode(file_get_contents("php://input"));

    if (empty($data->task_ids) || empty($data->status)) {
        echo json_encode(["error" => "Invalid data"]);
        return;
    }

    $db = new Database();
    $conn = $db->connect();

    // GET STATUS ID
    $stmt = $conn->prepare("SELECT id FROM task_status_master WHERE name=?");
    $stmt->execute([$data->status]);
    $status_id = $stmt->fetchColumn();

    if (!$status_id) {
        echo json_encode(["error" => "Invalid status"]);
        return;
    }

    $taskIds = array_values(array_filter(array_map('intval', (array)$data->task_ids), static fn ($id) => $id > 0));
    if (!$taskIds) {
        echo json_encode(["error" => "Invalid data"]);
        return;
    }

    try {
        $conn->beginTransaction();
        $placeholders = implode(',', array_fill(0, count($taskIds), '?'));
        $lockStmt = $conn->prepare("SELECT id FROM tasks WHERE id IN ({$placeholders}) FOR UPDATE");
        $lockStmt->execute($taskIds);

        $updateStmt = $conn->prepare("UPDATE tasks SET status_id = ? WHERE id IN ({$placeholders})");
        $updateStmt->execute(array_merge([(int)$status_id], $taskIds));

        if (strtolower(trim((string)$data->status)) === 'cancelled') {
            foreach ($taskIds as $taskId) {
                $this->deactivateTaskAssignments($conn, $taskId);
            }
        }

        $conn->commit();
        echo json_encode(["success" => true, "message" => "Tasks updated"]);
    } catch (Exception $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        LoggerService::logError('Bulk task status update failed', [
            'status' => $data->status ?? null,
            'task_ids' => $taskIds,
            'error' => $e->getMessage(),
        ]);
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Something went wrong. Please try again."]);
    }
}
public function downloadFile() {

    if (!isset($_GET['file'])) {
        echo json_encode(["error" => "File missing"]);
        return;
    }

    $file = basename($_GET['file']); // 🔐 prevent path traversal

    $filePath = dirname(__DIR__) . "/supporting-document/" . $file;

    if (!file_exists($filePath)) {
        http_response_code(404);
        echo json_encode(["error" => "File not found"]);
        return;
    }

    // FORCE DOWNLOAD
    header("Content-Description: File Transfer");
    header("Content-Type: application/octet-stream");
    header("Content-Disposition: attachment; filename=\"" . $file . "\"");
    header("Content-Length: " . filesize($filePath));

    readfile($filePath);
    exit;
}
    // ================= CREATE =================
    public function create($user_id = 1, $user_role = '') {

        $db = new Database();
        $conn = $db->connect();

        try {

            // ✅ VALIDATION
            if (
                empty($_POST['client_id']) ||
                empty($_POST['task_type_id']) ||
                empty($_POST['title']) ||
                empty($_POST['due_date']) ||
                empty($_POST['start_time']) ||
                empty($_POST['duration'])
            ) {
                throw new Exception("Required fields missing");
            }

            if ($_POST['duration'] <= 0 || $_POST['duration'] > 500) {
                throw new Exception("Invalid duration");
            }

            // ✅ TIME CALCULATION
            $start_time = $_POST['start_time'];
            $duration = (int)$_POST['duration'];

            [, $start_time, $end_time, $scheduledStart, $scheduledEnd] =
                TaskTiming::schedule($_POST['due_date'], $start_time, $duration);

            // ✅ DEFAULT STATUS
            $status_id = $conn->query("SELECT id FROM task_status_master WHERE name='Pending'")->fetchColumn();
            $payment_status_id = $conn->query("SELECT id FROM payment_status_master WHERE name='Pending'")->fetchColumn();

            $conn->beginTransaction();

            $cols=TaskTiming::columns($conn);
            $utc=isset($cols['scheduled_start_utc'],$cols['scheduled_end_utc'],$cols['timing_version']);
            $extraColumns=$utc ? ',scheduled_start_utc,scheduled_end_utc,timing_version' : '';
            $extraValues=$utc ? ',?,?,1' : '';
            // ✅ INSERT TASK
            $stmt = $conn->prepare("
                INSERT INTO tasks (
                    client_id, candidate_id, poc_id,
                    task_type_id, status_id,
                    title, description,
                    due_date, start_time, end_time, duration{$extraColumns},
                    total_amount, payment_status_id, payment_mode
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?{$extraValues}, ?, ?, ?)
            ");

            $normalizedRole = strtolower(trim((string)$user_role));
            $canSetPrice = in_array($normalizedRole, ['admin', 'manager'], true);
            $amount = $canSetPrice ? (float)($_POST['total_amount'] ?? 0) : 0;

            $stmt->execute([
                $_POST['client_id'],
                $_POST['candidate_id'] ?? null,
                $_POST['poc_id'] ?? null,
                $_POST['task_type_id'],
                $status_id,
                $_POST['title'],
                $_POST['description'] ?? null,
                $_POST['due_date'],
                $start_time,
                $end_time,
                ...($utc ? [null,$scheduledStart,$scheduledEnd] : [$duration]),
                $amount,
                $payment_status_id,
                $_POST['payment_mode'] ?? null
            ]);

            $task_id = $conn->lastInsertId();

            // ✅ FILE UPLOAD
            $this->handleFileUpload($conn, $task_id, $user_id);

            $conn->commit();

            echo json_encode([
                "message" => "Task created",
                "task_id" => $task_id,
                "end_time" => $end_time
            ]);

        } catch (Exception $e) {
            $conn->rollback();
            LoggerService::logError('Task create failed', ['error' => $e->getMessage()]);
            echo json_encode(["success" => false, "message" => "Something went wrong. Please try again."]);
        }
    }


    // ================= LIST =================
    public function list() {

        header('Cache-Control: no-store, max-age=0');

        $db = new Database();
        $conn = $db->connect();

        $status = trim((string)($_GET['section'] ?? $_GET['status'] ?? ''));
        $excludeStatus = trim((string)($_GET['status_ne'] ?? ''));
        $client_id = filter_var($_GET['company_id'] ?? $_GET['client_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
        $candidateId = filter_var($_GET['candidate_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
        $taskTypeId = filter_var($_GET['task_type_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
        $assignedTo = filter_var($_GET['assigned_to'] ?? null, FILTER_VALIDATE_INT) ?: null;
        $dateFrom = trim((string)($_GET['date_from'] ?? $_GET['date'] ?? ''));
        $dateTo = trim((string)($_GET['date_to'] ?? $_GET['date'] ?? ''));
        $search = trim((string)($_GET['search'] ?? ''));
        $page = max(1, (int)($_GET['page'] ?? 1));
        $pageSize = min(100, max(1, (int)($_GET['page_size'] ?? 10)));
        $offset = ($page - 1) * $pageSize;

        $columns = $this->getTableColumns($conn,'tasks');
        $plan = in_array('scheduled_start_utc',$columns,true) && in_array('scheduled_end_utc',$columns,true)
            ? 'TIMESTAMPDIFF(MINUTE,t.scheduled_start_utc,t.scheduled_end_utc)'
            : 'FLOOR(MOD(TIME_TO_SEC(t.end_time)-TIME_TO_SEC(t.start_time)+86400,86400)/60)';
        $query = "
            SELECT
                t.id,
                t.client_id,
                t.candidate_id,
                t.poc_id,
                t.task_type_id,
                t.title,
                t.due_date,
                t.start_time,
                t.end_time,
                {$plan} AS duration,
                COALESCE(c.company_name, c.name) AS client_name,
                cand.name AS candidate_name,
                ts.name AS status,
                tt.name AS task_type,
                ta.user_id AS assigned_to_id,
                u.name AS assigned_to_name,
                CASE WHEN tf.id IS NULL THEN 0 ELSE 1 END AS has_attachment

            FROM tasks t
            LEFT JOIN clients c ON t.client_id = c.id
            LEFT JOIN candidates cand ON t.candidate_id = cand.id
            LEFT JOIN task_status_master ts ON t.status_id = ts.id
            LEFT JOIN task_types tt ON t.task_type_id = tt.id
            LEFT JOIN task_assignments ta ON ta.task_id = t.id AND ta.is_active = 1
            LEFT JOIN users u ON ta.user_id = u.id
            LEFT JOIN (SELECT task_id, MAX(id) AS id FROM task_files GROUP BY task_id) tf ON tf.task_id = t.id

            WHERE 1=1
        ";

        $params = [];

        if ($status !== '') {
            $normalizedStatus = str_replace('_', ' ', strtolower($status));
            if ($normalizedStatus === 'assigned') {
                // A small number of legacy rows remained Pending after an active
                // assignment was created. Treat only those rows as Assigned; an
                // active assignment must not pull In Progress/Completed tasks into
                // the Assigned section.
                $query .= " AND (LOWER(ts.name) = 'assigned' OR (LOWER(ts.name) = 'pending' AND ta.user_id IS NOT NULL))";
            } elseif ($normalizedStatus === 'pending') {
                $query .= " AND LOWER(ts.name) = 'pending' AND ta.user_id IS NULL";
            } elseif ($normalizedStatus === 'in progress') {
                $query .= " AND LOWER(ts.name) IN ('active', 'in progress')";
            } else {
                $query .= " AND LOWER(ts.name) = ?";
                $params[] = $normalizedStatus;
            }
        }
        if ($excludeStatus !== '') { $query .= " AND LOWER(ts.name) <> LOWER(?)"; $params[] = $excludeStatus; }

        if ($client_id) {
            $query .= " AND t.client_id = ?";
            $params[] = $client_id;
        }

        if ($candidateId) { $query .= " AND t.candidate_id = ?"; $params[] = $candidateId; }
        if ($taskTypeId) { $query .= " AND t.task_type_id = ?"; $params[] = $taskTypeId; }
        if ($assignedTo) { $query .= " AND ta.user_id = ?"; $params[] = $assignedTo; }
        if (($_GET['period'] ?? '') === '3m' && !$dateFrom && !$dateTo) {
            $query .= ' AND '.ReportWindow::RECENT;
            array_push($params,...ReportWindow::dates());
        }
        if ($dateFrom !== '') { $query .= " AND t.due_date >= ?"; $params[] = $dateFrom; }
        if ($dateTo !== '') { $query .= " AND t.due_date < DATE_ADD(?, INTERVAL 1 DAY)"; $params[] = $dateTo; }
        if ($search !== '') {
            $query .= " AND (CAST(t.id AS CHAR) LIKE ? OR t.title LIKE ? OR cand.name LIKE ? OR COALESCE(c.company_name,c.name) LIKE ?)";
            $term = '%' . $search . '%';
            array_push($params, $term, $term, $term, $term);
        }

        $sortColumns = ['id' => 't.id', 'due_date' => 't.due_date', 'candidate' => 'cand.name', 'client' => 'c.name', 'status' => 'ts.name', 'assigned_to_name' => 'u.name', 'time_start' => 't.start_time'];
        $sort = $sortColumns[$_GET['sort'] ?? 'due_date'] ?? 't.due_date';
        $direction = strtolower((string)($_GET['direction'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';
        $fromPosition = stripos($query, ' FROM tasks');
        $countSql = 'SELECT COUNT(DISTINCT t.id)' . substr($query, $fromPosition);
        $countStmt = $conn->prepare($countSql);
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();
        $query .= " ORDER BY {$sort} {$direction}, t.id DESC LIMIT {$pageSize} OFFSET {$offset}";

        $stmt = $conn->prepare($query);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            "success" => true,
            "data" => $rows,
            "pagination" => [
                'page' => $page, 'page_size' => $pageSize, 'total' => $total,
                'total_pages' => $total ? (int)ceil($total / $pageSize) : 0,
                'has_next' => $offset + count($rows) < $total, 'has_previous' => $page > 1,
            ],
        ]);
    }

    public function summary(): void {
        header('Cache-Control: no-store, max-age=0');
        $db = new Database(); $conn = $db->connect();
        $where = ['1=1']; $params = [];
        if (($_GET['period'] ?? '') === '3m' && empty($_GET['date_from']) && empty($_GET['date_to'])) {
            $where[]=ReportWindow::RECENT;
            $params=ReportWindow::dates();
        }
        if ($id = filter_var($_GET['company_id'] ?? null, FILTER_VALIDATE_INT)) { $where[] = 't.client_id = ?'; $params[] = $id; }
        if ($id = filter_var($_GET['candidate_id'] ?? null, FILTER_VALIDATE_INT)) { $where[] = 't.candidate_id = ?'; $params[] = $id; }
        if ($id = filter_var($_GET['task_type_id'] ?? null, FILTER_VALIDATE_INT)) { $where[] = 't.task_type_id = ?'; $params[] = $id; }
        if ($id = filter_var($_GET['assigned_to'] ?? null, FILTER_VALIDATE_INT)) { $where[] = 'ta.user_id = ?'; $params[] = $id; }
        if (!empty($_GET['date_from'])) { $where[] = 't.due_date >= ?'; $params[] = $_GET['date_from']; }
        if (!empty($_GET['date_to'])) { $where[] = 't.due_date < DATE_ADD(?, INTERVAL 1 DAY)'; $params[] = $_GET['date_to']; }
        if (($search = trim((string)($_GET['search'] ?? ''))) !== '') { $where[] = '(CAST(t.id AS CHAR) LIKE ? OR t.title LIKE ? OR cand.name LIKE ? OR COALESCE(c.company_name,c.name) LIKE ?)'; $term = "%{$search}%"; array_push($params, $term, $term, $term, $term); }
        // Keep these predicates identical to list(). Conditional distinct counts
        // avoid assignment-join duplicates and guarantee that every task belongs
        // to the same section in both the summary and paginated list queries.
        $sql = "SELECT
            COUNT(DISTINCT CASE WHEN LOWER(ts.name) = 'pending' AND ta.user_id IS NULL THEN t.id END) pending,
            COUNT(DISTINCT CASE WHEN LOWER(ts.name) IN ('active', 'in progress') THEN t.id END) in_progress,
            COUNT(DISTINCT CASE WHEN LOWER(ts.name) = 'assigned' OR (LOWER(ts.name) = 'pending' AND ta.user_id IS NOT NULL) THEN t.id END) assigned,
            COUNT(DISTINCT CASE WHEN LOWER(ts.name) = 'completed' THEN t.id END) completed,
            COUNT(DISTINCT CASE WHEN LOWER(ts.name) = 'cancelled' THEN t.id END) cancelled
            FROM tasks t
            LEFT JOIN task_status_master ts ON ts.id=t.status_id
            LEFT JOIN clients c ON c.id=t.client_id
            LEFT JOIN candidates cand ON cand.id=t.candidate_id
            LEFT JOIN task_assignments ta ON ta.task_id=t.id AND ta.is_active=1
            WHERE " . implode(' AND ', $where);
        $stmt = $conn->prepare($sql); $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $counts = [
            'pending' => (int)($row['pending'] ?? 0),
            'in_progress' => (int)($row['in_progress'] ?? 0),
            'assigned' => (int)($row['assigned'] ?? 0),
            'completed' => (int)($row['completed'] ?? 0),
            'cancelled' => (int)($row['cancelled'] ?? 0),
        ];
        echo json_encode(['success'=>true,'data'=>$counts]);
    }

    public function detail(int $taskId): void {
        $db = new Database(); $conn = $db->connect();
        $stmt = $conn->prepare("SELECT t.*, COALESCE(c.company_name,c.name) client_name, cand.name candidate_name, p.name poc_name, ts.name status, tt.name task_type, ps.name payment_status, ta.user_id assigned_to_id, u.name assigned_to_name, tf.file_url FROM tasks t LEFT JOIN clients c ON c.id=t.client_id LEFT JOIN candidates cand ON cand.id=t.candidate_id LEFT JOIN client_pocs p ON p.id=t.poc_id LEFT JOIN task_status_master ts ON ts.id=t.status_id LEFT JOIN task_types tt ON tt.id=t.task_type_id LEFT JOIN payment_status_master ps ON ps.id=t.payment_status_id LEFT JOIN task_assignments ta ON ta.task_id=t.id AND ta.is_active=1 LEFT JOIN users u ON u.id=ta.user_id LEFT JOIN task_files tf ON tf.id=(SELECT MAX(tf2.id) FROM task_files tf2 WHERE tf2.task_id=t.id) WHERE t.id=? LIMIT 1");
        $stmt->execute([$taskId]); $task = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$task) { http_response_code(404); echo json_encode(['success'=>false,'message'=>'Task not found']); return; }
        echo json_encode(['success'=>true,'data'=>$task]);
    }

    public function searchCandidates(): void {
        $db = new Database(); $conn = $db->connect();
        $companyId = filter_var($_GET['company_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
        $query = trim((string)($_GET['q'] ?? '')); $limit = min(50, max(1, (int)($_GET['limit'] ?? 20)));
        $sql = 'SELECT id, name FROM candidates WHERE TRIM(COALESCE(name,\'\')) <> \'\''; $params=[];
        if ($companyId) { $sql .= ' AND client_id = ?'; $params[]=$companyId; }
        if ($query !== '') { $sql .= ' AND name LIKE ?'; $params[]="%{$query}%"; }
        $sql .= " ORDER BY name ASC LIMIT {$limit}"; $stmt=$conn->prepare($sql); $stmt->execute($params);
        echo json_encode(['success'=>true,'data'=>$stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }

    public function bulkPriceList(): void {
        $db = new Database();
        $conn = $db->connect();

        try {
            $fromDate = $_GET['from_date'] ?? null;
            $toDate = $_GET['to_date'] ?? null;
            $clientId = $_GET['client_id'] ?? null;
            $search = trim((string)($_GET['search'] ?? ''));
            $assignmentOrderColumn = in_array('created_at', $this->getTableColumns($conn, 'task_assignments'), true)
                ? 'created_at'
                : 'id';

            $query = "
                SELECT
                    t.id,
                    t.title,
                    t.description,
                    t.created_at,
                    t.due_date,
                    t.start_time,
                    t.end_time,
                    t.total_amount,
                    LOWER(COALESCE(ts.name, 'pending')) AS status,
                    COALESCE(cand.name, '') AS candidate_name,
                    COALESCE(cl.company_name, cl.name, '') AS company_name,
                    COALESCE(cl.name, '') AS client_name,
                    COALESCE(tt.name, 'Support') AS support_type,
                    COALESCE(u.name, '') AS assigned_to_name,
                    LOWER(COALESCE(ps.name, 'pending')) AS payment_status,
                    LOWER(COALESCE(inv.status, '')) AS invoice_status,
                    COALESCE(pay.total_paid, 0) AS paid_amount,
                    GREATEST(t.total_amount - COALESCE(pay.total_paid, 0), 0) AS pending_amount
                FROM tasks t
                LEFT JOIN task_status_master ts ON ts.id = t.status_id
                LEFT JOIN payment_status_master ps ON ps.id = t.payment_status_id
                LEFT JOIN clients cl ON cl.id = t.client_id
                LEFT JOIN candidates cand ON cand.id = t.candidate_id
                LEFT JOIN task_types tt ON tt.id = t.task_type_id
                LEFT JOIN task_assignments ta ON ta.id = (
                    SELECT ta2.id
                    FROM task_assignments ta2
                    WHERE ta2.task_id = t.id
                      ORDER BY ta2.is_active DESC, ta2.{$assignmentOrderColumn} DESC
                    LIMIT 1
                )
                LEFT JOIN users u ON u.id = ta.user_id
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
            ";

            $params = [];
            if (!empty($fromDate)) {
                $query .= " AND DATE(t.created_at) >= ?";
                $params[] = $fromDate;
            }
            if (!empty($toDate)) {
                $query .= " AND DATE(t.created_at) <= ?";
                $params[] = $toDate;
            }
            if (!empty($clientId)) {
                $query .= " AND t.client_id = ?";
                $params[] = $clientId;
            }
            if ($search !== '') {
                $query .= " AND (
                    LOWER(COALESCE(cand.name, '')) LIKE ?
                    OR LOWER(COALESCE(cl.company_name, cl.name, '')) LIKE ?
                    OR LOWER(COALESCE(tt.name, '')) LIKE ?
                )";
                $searchTerm = '%' . strtolower($search) . '%';
                $params[] = $searchTerm;
                $params[] = $searchTerm;
                $params[] = $searchTerm;
            }

            $query .= "
                GROUP BY t.id
                HAVING pending_amount > 0 OR t.total_amount = 0
                ORDER BY t.created_at DESC, t.id DESC
            ";

            $stmt = $conn->prepare($query);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $summary = [
                'total_pending_tasks' => count($rows),
                'total_pending_amount' => array_reduce($rows, static function ($carry, $row) {
                    return $carry + (float)($row['pending_amount'] ?? 0);
                }, 0.0),
            ];

            echo json_encode(["success" => true, "data" => $rows, 'summary' => $summary]);
        } catch (Throwable $error) {
            http_response_code(500);
            echo json_encode(["success" => false, "message" => $error->getMessage()]);
        }
    }

    public function updatePrices(): void {
        $payload = json_decode(file_get_contents("php://input"), true);
        $items = is_array($payload) ? $payload : [];

        if (!$items) {
            http_response_code(422);
            echo json_encode(["success" => false, "message" => "Price updates payload is required."]);
            return;
        }

        $db = new Database();
        $conn = $db->connect();

        try {
            $conn->beginTransaction();

            $selectTask = $conn->prepare("
                SELECT t.id, LOWER(COALESCE(i.status, 'pending')) AS invoice_status
                FROM tasks t
                LEFT JOIN invoices i ON i.id = t.invoice_id
                WHERE t.id = ?
                LIMIT 1
            ");
            $updateStmt = $conn->prepare("UPDATE tasks SET total_amount = ? WHERE id = ?");
            $statusIdStmt = $conn->prepare("SELECT id FROM task_status_master WHERE LOWER(name) = LOWER(?) LIMIT 1");
            $updateTaskMetaStmt = $conn->prepare("UPDATE tasks SET status_id=COALESCE(?,status_id) WHERE id=?");
            $assigneeStmt = $conn->prepare("SELECT id FROM users WHERE LOWER(name) = LOWER(?) LIMIT 1");

            $updated = 0;
            foreach ($items as $item) {
                $taskId = (int)($item['task_id'] ?? 0);
                $amount = (float)($item['amount'] ?? 0);
                if ($taskId <= 0 || $amount < 0) {
                    continue;
                }

                $selectTask->execute([$taskId]);
                $task = $selectTask->fetch(PDO::FETCH_ASSOC);
                if (!$task) {
                    continue;
                }

                if (strtolower((string)($task['invoice_status'] ?? 'pending')) === 'paid') {
                    continue;
                }

                $updateStmt->execute([$amount, $taskId]);
                $updated += $updateStmt->rowCount();

                $updatedFields = is_array($item['updated_fields'] ?? null) ? $item['updated_fields'] : [];
                if ($updatedFields) {
                    $statusId = null;
                    if (!empty($updatedFields['status'])) {
                        $statusIdStmt->execute([trim((string)$updatedFields['status'])]);
                        $resolvedStatusId = $statusIdStmt->fetchColumn();
                        $statusId = $resolvedStatusId ? (int)$resolvedStatusId : null;
                    }

                    $date = !empty($updatedFields['date']) ? (string)$updatedFields['date'] : null;
                    $timeRaw = trim((string)($updatedFields['time_in_out'] ?? ''));
                    $startTime = null;
                    $endTime = null;
                    if ($timeRaw !== '') {
                        $parts = array_map('trim', preg_split('/[\\/\\-]/', $timeRaw));
                        if (count($parts) >= 2) {
                            $startTime = $parts[0];
                            $endTime = $parts[1];
                        }
                    }

                    if ($date || $startTime || $endTime) {
                        $load=$conn->prepare('SELECT due_date,start_time,end_time FROM tasks WHERE id=? FOR UPDATE');
                        $load->execute([$taskId]);
                        $old=$load->fetch(PDO::FETCH_ASSOC);
                        $day=$date ?: $old['due_date'];
                        $begin=TaskTiming::instant($day,$startTime ?: $old['start_time']);
                        $finish=TaskTiming::instant($day,$endTime ?: $old['end_time']);
                        if ($finish < $begin) $finish=$finish->modify('+1 day');
                        $cols=TaskTiming::columns($conn);
                        $utc=isset($cols['scheduled_start_utc'],$cols['scheduled_end_utc']);
                        $extra=$utc ? ',scheduled_start_utc=?,scheduled_end_utc=?' : ',duration=IF(task_start_time IS NULL,?,duration)';
                        $values=$utc ? [gmdate('Y-m-d H:i:s',$begin->getTimestamp()),gmdate('Y-m-d H:i:s',$finish->getTimestamp())]
                            : [intdiv($finish->getTimestamp()-$begin->getTimestamp(),60)];
                        $conn->prepare("UPDATE tasks SET due_date=?,start_time=?,end_time=?{$extra} WHERE id=?")
                            ->execute([$day,$begin->format('H:i:s'),$finish->format('H:i:s'),...$values,$taskId]);
                    }
                    $updateTaskMetaStmt->execute([$statusId, $taskId]);

                    $isCancellingTask = strtolower(trim((string)($updatedFields['status'] ?? ''))) === 'cancelled';
                    if ($isCancellingTask) {
                        $this->deactivateTaskAssignments($conn, $taskId);
                    }

                    if (!$isCancellingTask && !empty($updatedFields['assign_to'])) {
                        $assigneeStmt->execute([trim((string)$updatedFields['assign_to'])]);
                        $assigneeId = $assigneeStmt->fetchColumn();
                        if ($assigneeId && !$this->activateOnlyExistingAssignmentForSameUser($conn, $taskId, (int)$assigneeId)) {
                            $this->deactivateTaskAssignments($conn, $taskId);
                            $this->insertActiveTaskAssignment($conn, $taskId, (int)$assigneeId);
                        }
                    }
                }
            }

            $conn->commit();
            echo json_encode(["success" => true, "message" => "Task prices updated.", "updated_count" => $updated]);
        } catch (Throwable $error) {
            if ($conn->inTransaction()) $conn->rollBack();
            http_response_code(500);
            echo json_encode(["success" => false, "message" => $error->getMessage()]);
        }
    }

    private static function legacyDeadlines(array &$rows, string $start, string $end): void {
        $zone = (string)getenv('CRM_LEGACY_SCHEDULE_ZONE');
        if ($zone === '') return;
        foreach ($rows as &$row) {
            $row['end_epoch'] = TaskTiming::legacyDeadline((string)$row['due_date'],(string)$row[$start],(string)$row[$end],$zone);
        }
    }

    public function reportTasks($user): void {
        $db = new Database();
        $conn = $db->connect();

        try {
            $this->ensureTaskTimingColumns($conn);
            $assignmentOrderColumn = in_array('created_at', $this->getTableColumns($conn, 'task_assignments'), true)
                ? 'created_at'
                : 'id';
            $columns = $this->getTableColumns($conn,'tasks');
            $hasSchedule = in_array('scheduled_end_utc',$columns,true);
            $migrated = in_array('clock_verified',$columns,true);
            $started = $migrated ? 'IF(t.clock_verified,UNIX_TIMESTAMP(t.task_start_time),NULL)' : 'NULL';
            $actualMinutes = $migrated ? TaskDuration::actualMinutesSql('ts') : 't.duration';
            $endEpoch = $hasSchedule ? 'UNIX_TIMESTAMP(t.scheduled_end_utc)' : 'NULL';
            $rating = ($_GET['view'] ?? '') === 'candidates'
                ? '(SELECT f.overall FROM task_feedback f WHERE f.task_id=t.id ORDER BY f.id DESC LIMIT 1)' : 'NULL';
            $query = "
                SELECT
                    t.id,
                    t.title,
                    DATE(t.created_at) AS created_at,
                    t.task_start_time,
                    t.task_end_time,
                    {$actualMinutes} AS duration,
                    {$rating} AS feedback_overall,
                    t.due_date, {$endEpoch} AS end_epoch, {$started} AS started_epoch, t.start_time AS time_start, t.end_time AS time_end,
                    ta.assigned_at, ta.assigned_by AS assigned_by_id, assigner.name AS assigned_by, tt.name AS task_type,
                    t.total_amount,
                    LOWER(COALESCE(ts.name, 'pending')) AS status,
                    COALESCE(cl.company_name, cl.name, '') AS company_name,
                    COALESCE(cand.name, '') AS candidate_name,
                    COALESCE(u.name, '') AS assigned_to_name
                FROM tasks t
                LEFT JOIN task_status_master ts ON ts.id = t.status_id
                LEFT JOIN clients cl ON cl.id = t.client_id
                LEFT JOIN candidates cand ON cand.id = t.candidate_id
                LEFT JOIN task_assignments ta ON ta.id = (
                    SELECT ta2.id
                    FROM task_assignments ta2
                    WHERE ta2.task_id = t.id
                      ORDER BY ta2.is_active DESC, ta2.{$assignmentOrderColumn} DESC
                    LIMIT 1
                )
                LEFT JOIN users u ON u.id = ta.user_id
                LEFT JOIN users assigner ON assigner.id = ta.assigned_by
                LEFT JOIN task_types tt ON tt.id = t.task_type_id
                WHERE 1=1
            ";
            $params = [];

            if (!empty($_GET['status'])) {
                $query .= " AND LOWER(REPLACE(ts.name, ' ', '_')) = LOWER(?)";
                $params[] = (string)$_GET['status'];
            }
            if (!empty($_GET['from_date'])) {
                $query .= " AND t.due_date >= ?";
                $params[] = (string)$_GET['from_date'];
            }
            if (!empty($_GET['to_date'])) {
                $query .= " AND t.due_date <= ?";
                $params[] = (string)$_GET['to_date'];
            }
            if (!empty($_GET['task_type_id'])) {
                $query .= " AND t.task_type_id = ?";
                $params[] = (int)$_GET['task_type_id'];
            }
            if (!empty($_GET['client_id'])) {
                $query .= " AND t.client_id = ?";
                $params[] = (int)$_GET['client_id'];
            }
            if (!empty($_GET['candidate_id'])) {
                $query .= " AND t.candidate_id = ?";
                $params[] = (int)$_GET['candidate_id'];
            }
            if (!empty($_GET['assigned_user_id'])) {
                $query .= " AND EXISTS (SELECT 1 FROM task_assignments ta_filter WHERE ta_filter.task_id = t.id AND ta_filter.user_id = ? AND ta_filter.is_active = 1)";
                $params[] = (int)$_GET['assigned_user_id'];
            }

            $query .= " ORDER BY t.created_at DESC, t.id DESC";

            $stmt = $conn->prepare($query);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (!$hasSchedule) self::legacyDeadlines($rows,'time_start','time_end');

            echo json_encode(["success" => true, "data" => $rows]);
        } catch (Throwable $error) {
            http_response_code(500);
            echo json_encode(["success" => false, "message" => $error->getMessage()]);
        }
    }

    public function reportTaskAssignments(): void {
        $db = new Database();
        $conn = $db->connect();

        try {
            $assignmentOrderColumn = in_array('created_at', $this->getTableColumns($conn, 'task_assignments'), true)
                ? 'created_at'
                : 'id';
            $query = "
                SELECT
                    t.id AS task_id,
                    COALESCE(u.name, '') AS assigned_to_name,
                    DATE(t.created_at) AS created_at,
                    LOWER(COALESCE(ts.name, 'pending')) AS status
                FROM tasks t
                LEFT JOIN task_status_master ts ON ts.id = t.status_id
                LEFT JOIN task_assignments ta ON ta.id = (
                    SELECT ta2.id
                    FROM task_assignments ta2
                    WHERE ta2.task_id = t.id
                      ORDER BY ta2.is_active DESC, ta2.{$assignmentOrderColumn} DESC
                    LIMIT 1
                )
                LEFT JOIN users u ON u.id = ta.user_id
                WHERE 1=1
            ";
            $params = [];

            if (!empty($_GET['status'])) {
                $query .= " AND LOWER(COALESCE(ts.name, '')) = LOWER(?)";
                $params[] = (string)$_GET['status'];
            }
            if (!empty($_GET['from_date'])) {
                $query .= " AND DATE(t.created_at) >= ?";
                $params[] = (string)$_GET['from_date'];
            }
            if (!empty($_GET['to_date'])) {
                $query .= " AND DATE(t.created_at) <= ?";
                $params[] = (string)$_GET['to_date'];
            }

            $query .= " ORDER BY t.created_at DESC, t.id DESC";

            $stmt = $conn->prepare($query);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode(["success" => true, "data" => $rows]);
        } catch (Throwable $error) {
            http_response_code(500);
            echo json_encode(["success" => false, "message" => $error->getMessage()]);
        }
    }


    public function checkUpdates($user_id = null) {
        $db = new Database();
        $conn = $db->connect();

        try {
            $sinceId = max(0, (int)($_GET['since_id'] ?? 0));
            $windowMinutes = (int)($_GET['window_minutes'] ?? 30);
            if ($windowMinutes <= 0) $windowMinutes = 30;
            if ($windowMinutes > 180) $windowMinutes = 180;

            $newSql = "
                SELECT t.id, t.title, t.due_date, t.start_time
                FROM tasks t
                LEFT JOIN task_status_master ts ON t.status_id = ts.id
                WHERE t.id > ?
                  AND LOWER(COALESCE(ts.name, 'pending')) <> 'cancelled'
                ORDER BY t.id DESC
                LIMIT 20
            ";

            $newParams = [$sinceId];

            $schedule = TaskTiming::reportFields($conn)['scheduled'];
            $upcomingSql = "
                SELECT t.id, t.title, t.due_date, t.start_time
                FROM tasks t
                LEFT JOIN task_status_master ts ON t.status_id = ts.id
                WHERE LOWER(COALESCE(ts.name, 'pending')) IN ('pending', 'assigned', 'active')
                  AND {$schedule} BETWEEN UTC_TIMESTAMP() AND DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? MINUTE)
                ORDER BY t.due_date ASC, t.start_time ASC
                LIMIT 20
            ";

            $upcomingParams = [$windowMinutes];

            if ($user_id) {
                $assignmentFilter = " AND EXISTS (
                    SELECT 1
                    FROM task_assignments ta
                    WHERE ta.task_id = t.id
                      AND ta.user_id = ?
                      AND ta.is_active = 1
                )";
                $newSql = str_replace(" ORDER BY", $assignmentFilter . " ORDER BY", $newSql);
                $upcomingSql = str_replace(" ORDER BY", $assignmentFilter . " ORDER BY", $upcomingSql);
                $newParams[] = (int)$user_id;
                $upcomingParams[] = (int)$user_id;
            }

            $newStmt = $conn->prepare($newSql);
            $newStmt->execute($newParams);
            $newTasks = $newStmt->fetchAll(PDO::FETCH_ASSOC);

            $upcomingStmt = $conn->prepare($upcomingSql);
            $upcomingStmt->execute($upcomingParams);
            $upcomingTasks = $upcomingStmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                "success" => true,
                "new_tasks" => $newTasks,
                "upcoming_tasks" => $upcomingTasks,
            ]);
        } catch (Exception $e) {
            LoggerService::logError('Task check updates failed', [
                'user_id' => $user_id,
                'error' => $e->getMessage(),
            ]);
            http_response_code(500);
            echo json_encode([
                "success" => false,
                "message" => "Unable to check task updates right now.",
            ]);
        }
    }

    public function lastUpdate(): void {
        $db = new Database();
        $conn = $db->connect();

        try {
            $columns = $this->getTableColumns($conn, 'tasks');
            $updateColumn = in_array('updated_at', $columns, true) ? 'updated_at' : 'created_at';

            $stmt = $conn->query("SELECT COALESCE(MAX({$updateColumn}), MAX(created_at)) AS last_update FROM tasks");
            $lastUpdate = $stmt->fetchColumn();

            echo json_encode([
                'success' => true,
                'last_update' => $lastUpdate ?: null,
            ]);
        } catch (Throwable $error) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => $error->getMessage()]);
        }
    }


    // ================= UPDATE =================
    public function update($user_id) {

        $db = new Database();
        $conn = $db->connect();

        try {
            $rawInput = file_get_contents('php://input');
            $jsonInput = json_decode($rawInput ?: '', true);
            $payload = $_POST;

            if ((!is_array($payload) || count($payload) === 0) && is_array($jsonInput)) {
                $payload = $jsonInput;
            }

            LoggerService::logInfo('Task update request payload', [
                'task_id' => $payload['task_id'] ?? null,
                'has_description' => array_key_exists('description', $payload),
                'description_length' => strlen((string)($payload['description'] ?? '')),
                'keys' => array_keys($payload),
            ]);

            if (empty($payload['task_id'])) {
                throw new Exception("task_id required");
            }

            $start_time = trim((string)($payload['start_time'] ?? ''));
            $due_date = trim((string)($payload['due_date'] ?? ''));
            $duration = (int)($payload['duration'] ?? 0);

            if ($start_time === '') {
                throw new Exception("start_time required");
            }

            if ($due_date === '') {
                throw new Exception("due_date required");
            }

            if ($duration <= 0) {
                throw new Exception("duration required");
            }

            [, $start_time, $end_time, $scheduledStart, $scheduledEnd] =
                TaskTiming::schedule($due_date, $start_time, $duration);

            $conn->beginTransaction();

            $cols=TaskTiming::columns($conn);
            $utc=isset($cols['scheduled_start_utc'],$cols['scheduled_end_utc']);
            $extraSchedule=$utc ? 'scheduled_start_utc=?,scheduled_end_utc=?,' : 'duration=IF(task_start_time IS NULL,?,duration),';
            // ✅ UPDATE TASK
            $stmt = $conn->prepare("
                UPDATE tasks SET
                    client_id=?,
                    candidate_id=?,
                    poc_id=?,
                    task_type_id=?,
                    title=?,
                    description=?,
                    due_date=?,
                    start_time=?,
                    end_time=?,
                    {$extraSchedule}
                    total_amount=?,
                    payment_mode=?
                WHERE id=?
            ");

            $stmt->execute([
                $payload['client_id'] ?? null,
                $payload['candidate_id'] ?? null,
                $payload['poc_id'] ?? null,
                $payload['task_type_id'] ?? null,
                $payload['title'] ?? null,
                $payload['description'] ?? null,
                $due_date,
                $start_time,
                $end_time,
                ...($utc ? [$scheduledStart,$scheduledEnd] : [$duration]),
                $payload['total_amount'] ?? 0,
                $payload['payment_mode'] ?? null,
                $payload['task_id']
            ]);

            // FILE
            $this->handleFileUpload($conn, $payload['task_id'], $user_id);

            $conn->commit();
            EmailService::sendTaskNotification((int)$payload['task_id'], 'updated', null, (int)$user_id);

            echo json_encode(["success" => true, "message" => "Task updated"]);

        } catch (Exception $e) {
            $failedTaskId = $_POST['task_id'] ?? ($payload['task_id'] ?? null);
            if ($conn->inTransaction()) {
                $conn->rollback();
            }
            LoggerService::logError('Task update failed', [
                'task_id' => $failedTaskId,
                'error' => $e->getMessage()
            ]);
            http_response_code(500);
            echo json_encode(["success" => false, "message" => "Something went wrong. Please try again."]);
        }
    }


    // ================= FILE HANDLER =================
    private function handleFileUpload($conn, $task_id, $user_id) {

        if (!isset($_FILES['files'])) return;

        $uploadDir = dirname(__DIR__) . "/supporting-document/";
        if (!file_exists($uploadDir)) mkdir($uploadDir, 0755, true);

        foreach ($_FILES['files']['tmp_name'] as $key => $tmp) {

            if ($_FILES['files']['size'][$key] == 0) continue;

            $name = $_FILES['files']['name'][$key];
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

            if (!in_array($ext, ['pdf','doc','docx','png','jpg'])) {
                throw new Exception("Invalid file type");
            }

            $fileName = time() . "_" . uniqid() . "_" . preg_replace("/[^a-zA-Z0-9.]/", "_", $name);

            move_uploaded_file($tmp, $uploadDir . $fileName);

            $stmt = $conn->prepare("
                INSERT INTO task_files (task_id, file_url, uploaded_by)
                VALUES (?, ?, ?)
            ");

            $stmt->execute([$task_id, $fileName, $user_id]);
        }
    }


    // ================= ASSIGN =================
    public function assign($assignedByUserId = null) {

        $data = json_decode(file_get_contents("php://input"));

        $db = new Database();
        $conn = $db->connect();
        try {
            $status_id = $conn->query("
                SELECT id FROM task_status_master WHERE name='Assigned'
            ")->fetchColumn();

            $taskId = (int)$data->task_id;
            $userId = (int)$data->user_id;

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

            if ($this->activateOnlyExistingAssignmentForSameUser($conn, $taskId, $userId)) {
                // Re-activation must keep the task status consistent with its assignment.
                $conn->prepare("UPDATE tasks SET status_id = ? WHERE id = ?")
                    ->execute([(int)$status_id, $taskId]);
                $conn->commit();
                echo json_encode(["success" => true, "message" => "Task is already assigned to selected expert."]);
                return;
            }

            $this->deactivateTaskAssignments($conn, $taskId);

            $this->insertActiveTaskAssignment($conn, $taskId, $userId, $assignedByUserId);

            $conn->prepare("
                UPDATE tasks SET status_id=? WHERE id=?
            ")->execute([$status_id, $taskId]);
            $conn->commit();

            $emailResult = EmailService::sendTaskNotification($taskId, 'assigned', null, $assignedByUserId, $userId);

            echo json_encode([
                "success" => true,
                "message" => "Task assigned",
                "email_status" => $emailResult['email_status'] ?? 'failed',
                "email_error" => $emailResult['email_error'] ?? null,
            ]);
        } catch (Exception $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            LoggerService::logError('Task assign failed', [
                'task_id' => $data->task_id ?? null,
                'user_id' => $data->user_id ?? null,
                'assigned_by' => $assignedByUserId,
                'error' => $e->getMessage()
            ]);
            http_response_code(500);
            echo json_encode(["success" => false, "message" => "Something went wrong. Please try again."]);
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

    public function checkActiveTask($user_id) {
        $db = new Database();
        $conn = $db->connect();

        $statusId = $this->getStatusIdByName($conn, 'In Progress');
        if (!$statusId) {
            echo json_encode([
                "success" => true,
                "has_active_task" => false
            ]);
            return;
        }

        $stmt = $conn->prepare("
            SELECT t.id
            FROM task_assignments ta
            INNER JOIN tasks t ON t.id = ta.task_id
            WHERE ta.user_id = ?
              AND ta.is_active = 1
              AND t.status_id = ?
            LIMIT 1
        ");
        $stmt->execute([(int)$user_id, (int)$statusId]);
        $activeTaskId = (int)$stmt->fetchColumn();

        echo json_encode([
            "success" => true,
            "has_active_task" => $activeTaskId > 0,
            "active_task_id" => $activeTaskId > 0 ? $activeTaskId : null
        ]);
    }

    public function startTask($user_id) {
        $data = json_decode(file_get_contents("php://input"));

        if (empty($data->task_id)) {
            http_response_code(400);
            echo json_encode(["error" => "task_id required"]);
            return;
        }

        $db = new Database();
        $conn = $db->connect();
        $this->ensureTaskTimingColumns($conn);

        $inProgressStatusId = $this->getStatusIdByName($conn, 'In Progress');
        if (!$inProgressStatusId) {
            http_response_code(422);
            echo json_encode(["error" => "In Progress status not configured"]);
            return;
        }

        try {
            $conn->beginTransaction();

            $activeStmt = $conn->prepare("
                SELECT t.id
                FROM task_assignments ta
                INNER JOIN tasks t ON t.id = ta.task_id
                WHERE ta.user_id = ?
                  AND ta.is_active = 1
                  AND t.status_id = ?
                  AND t.id <> ?
                LIMIT 1
            ");
            $activeStmt->execute([(int)$user_id, (int)$inProgressStatusId, (int)$data->task_id]);
            $otherActiveTaskId = (int)$activeStmt->fetchColumn();
            if ($otherActiveTaskId > 0) {
                $conn->rollBack();
                http_response_code(409);
                echo json_encode([
                    "error" => "Another task is already in progress",
                    "active_task_id" => $otherActiveTaskId
                ]);
                return;
            }

            $assignmentStmt = $conn->prepare("
                SELECT id
                FROM task_assignments
                WHERE task_id = ? AND user_id = ? AND is_active = 1
                ORDER BY id DESC
                LIMIT 1
            ");
            $assignmentStmt->execute([(int)$data->task_id, (int)$user_id]);
            $assignmentId = (int)$assignmentStmt->fetchColumn();
            if ($assignmentId <= 0) {
                $conn->rollBack();
                http_response_code(403);
                echo json_encode(["error" => "Task is not assigned to this expert"]);
                return;
            }

            $taskStateStmt = $conn->prepare("SELECT task_start_time FROM tasks WHERE id = ? LIMIT 1");
            $taskStateStmt->execute([(int)$data->task_id]);
            $taskState = $taskStateStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if (!$taskState) {
                $conn->rollBack();
                http_response_code(404);
                echo json_encode(["error" => "Task not found"]);
                return;
            }
            if (!empty($taskState['task_start_time'])) {
                $conn->rollBack();
                http_response_code(409);
                echo json_encode(["error" => "Task already started"]);
                return;
            }

            $clock = isset(TaskTiming::columns($conn)['clock_verified']) ? 'clock_verified=1,' : '';
            $conn->prepare("UPDATE tasks SET status_id = ?, {$clock} task_start_time = UTC_TIMESTAMP() WHERE id = ?")
                ->execute([(int)$inProgressStatusId, (int)$data->task_id]);


            $conn->commit();
            EmailService::sendTaskNotification((int)$data->task_id, 'status_update', 'Status moved to In Progress', (int)$user_id);
            echo json_encode(["success" => true, "message" => "Task started"]);
        } catch (Exception $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            LoggerService::logError('Task start failed', [
                'task_id' => $data->task_id ?? null,
                'user_id' => $user_id,
                'error' => $e->getMessage()
            ]);
            http_response_code(500);
            echo json_encode(["success" => false, "message" => "Something went wrong. Please try again."]);
        }
    }

    public function endTask($user_id) {
        $data = json_decode(file_get_contents("php://input"));

        if (empty($data->task_id) || empty($data->status) || !isset($data->comment)) {
            http_response_code(400);
            echo json_encode(["error" => "task_id, status and comment are required"]);
            return;
        }

        $comment = trim((string)$data->comment);
        if ($comment === '') {
            http_response_code(422);
            echo json_encode(["error" => "Comment is required"]);
            return;
        }

        $allowedStatuses = ['Completed', 'Cancelled', 'No Show', 'Rescheduled'];
        if (!in_array((string)$data->status, $allowedStatuses, true)) {
            http_response_code(422);
            echo json_encode(["error" => "Invalid task end status"]);
            return;
        }

        $db = new Database();
        $conn = $db->connect();
        $this->ensureTaskTimingColumns($conn);

        $statusId = $this->getStatusIdByName($conn, (string)$data->status);
        if (!$statusId) {
            http_response_code(422);
            echo json_encode(["error" => "Status not configured"]);
            return;
        }

        try {
            $conn->beginTransaction();

            $assignmentStmt = $conn->prepare("
                SELECT id
                FROM task_assignments
                WHERE task_id = ? AND user_id = ? AND is_active = 1
                ORDER BY id DESC
                LIMIT 1
            ");
            $assignmentStmt->execute([(int)$data->task_id, (int)$user_id]);
            $assignmentId = (int)$assignmentStmt->fetchColumn();
            if ($assignmentId <= 0) {
                $conn->rollBack();
                http_response_code(403);
                echo json_encode(["error" => "Task is not assigned to this expert"]);
                return;
            }

            $taskStateStmt = $conn->prepare("SELECT task_start_time FROM tasks WHERE id = ? LIMIT 1");
            $taskStateStmt->execute([(int)$data->task_id]);
            $taskState = $taskStateStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if (!$taskState) {
                $conn->rollBack();
                http_response_code(404);
                echo json_encode(["error" => "Task not found"]);
                return;
            }
            if (empty($taskState['task_start_time'])) {
                $conn->rollBack();
                http_response_code(409);
                echo json_encode(["error" => "Task must be started before ending"]);
                return;
            }

            $columns = TaskTiming::columns($conn);
            $actor = isset($columns['completed_by'],$columns['completion_source']) ? "completed_by=@crm_actor, completion_source='Manual'," : '';
            $verified = isset($columns['clock_verified']) ? 'clock_verified=1 AND' : '';
            $conn->prepare("
                UPDATE tasks
                SET status_id = ?,
                    task_end_time = UTC_TIMESTAMP(), {$actor}
                    duration = IF({$verified} task_start_time<=UTC_TIMESTAMP(),TIMESTAMPDIFF(MINUTE, task_start_time, UTC_TIMESTAMP()),NULL)
                WHERE id = ?
            ")->execute([(int)$statusId, (int)$data->task_id]);

            if (strtolower(trim((string)$data->status)) === 'cancelled') {
                $this->deactivateTaskAssignments($conn, (int)$data->task_id);
            }

            $commentStmt = $conn->prepare("
                INSERT INTO task_comments (task_id, user_id, comment, created_at)
                VALUES (?, ?, ?, NOW())
            ");
            $commentStmt->execute([(int)$data->task_id, (int)$user_id, $comment]);

            $conn->commit();
            EmailService::sendTaskNotification((int)$data->task_id, 'status_update', $comment, (int)$user_id);
            echo json_encode(["success" => true, "message" => "Task updated"]);
        } catch (Exception $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            LoggerService::logError('Task end failed', [
                'task_id' => $data->task_id ?? null,
                'user_id' => $user_id,
                'status' => $data->status ?? null,
                'error' => $e->getMessage()
            ]);
            http_response_code(500);
            echo json_encode(["success" => false, "message" => "Something went wrong. Please try again."]);
        }
    }

    public function comments() {
        $taskId = isset($_GET['task_id']) ? (int)$_GET['task_id'] : 0;
        if ($taskId <= 0) {
            http_response_code(400);
            echo json_encode(["error" => "task_id required"]);
            return;
        }

        $db = new Database();
        $conn = $db->connect();

        $stmt = $conn->prepare("
            SELECT
                tc.id,
                tc.task_id,
                tc.user_id,
                COALESCE(u.name, '') AS user_name,
                tc.comment,
                tc.created_at
            FROM task_comments tc
            LEFT JOIN users u ON u.id = tc.user_id
            WHERE tc.task_id = ?
            ORDER BY tc.created_at DESC, tc.id DESC
        ");
        $stmt->execute([$taskId]);

        echo json_encode([
            "success" => true,
            "comments" => $stmt->fetchAll(PDO::FETCH_ASSOC),
        ]);
    }

    public function sendDailyReport($user_id) {
        $data = json_decode(file_get_contents('php://input'));
        $reportDate = is_object($data) && isset($data->report_date) ? (string)$data->report_date : null;
        try {
            $result = EmailService::sendDailyReportForUser((int)$user_id, $reportDate);
        } catch (InvalidArgumentException $e) {
            http_response_code(422);
            echo json_encode(["success" => false, "message" => $e->getMessage()]);
            return;
        } catch (Throwable $e) {
            LoggerService::logError('Daily report request failed', ['user_id' => (int)$user_id, 'error' => $e->getMessage()]);
            $unavailable = $e instanceof PDOException && (string)$e->getCode() === '42S02';
            http_response_code($unavailable ? 503 : 500);
            echo json_encode([
                'success' => false,
                'message' => $unavailable
                    ? 'Daily report delivery is unavailable. Ask an administrator to install the daily report database setup.'
                    : 'Unable to prepare the report for delivery. Please try again.',
            ]);
            return;
        }

        echo json_encode([
            "success" => ($result['email_status'] ?? '') !== 'failed',
            "email_status" => $result['email_status'] ?? 'failed',
            "email_error" => ($result['email_status'] ?? '') === 'failed' ? 'Email delivery failed. Ask an administrator to check the mail configuration.' : ($result['email_error'] ?? null),
            "message" => "Daily report processed",
        ]);
    }

    private function getStatusIdByName(PDO $conn, string $statusName) {
        $stmt = $conn->prepare("SELECT id FROM task_status_master WHERE name = ? LIMIT 1");
        $stmt->execute([$statusName]);
        return $stmt->fetchColumn();
    }
}
