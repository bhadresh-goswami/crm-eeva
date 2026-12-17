<?php
require_once __DIR__.'/../services/ReportWindow.php';
require_once __DIR__.'/../services/TaskTiming.php';
require_once dirname(__DIR__) . '/services/TaskDuration.php';

require_once dirname(__DIR__) . '/models/FeedbackModel.php';
require_once dirname(__DIR__) . '/services/FeedbackEligibility.php';

class ManagerReportsController {
    private PDO $conn;

    public function __construct() {
        $db = new Database();
        $this->conn = $db->connect();
    }

    public function teamWorkload(): void {
        [$defaultFrom,$today] = ReportWindow::dates();
        $from = $_GET['from'] ?? $defaultFrom;
        $to = $_GET['to'] ?? $today;
        foreach ([$from,$to] as $date) {
            if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)
                || !checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4))
                || $from > $to) {
                http_response_code(422);
                echo json_encode(['message'=>'Select a valid date range.']);
                return;
            }
        }
        $open = ReportWindow::OPEN;
        $day = ReportWindow::DATE;
        $includeOpen = ($_GET['include_open'] ?? '1') === '1';
        $filter = $includeOpen ? ReportWindow::RECENT : "$day BETWEEN ? AND ?";
        $migrated = $this->hasColumn('tasks','scheduled_end_utc') && $this->hasColumn('tasks','scheduled_start_utc');
        $late = $migrated ? 'COALESCE(t.scheduled_end_utc < UTC_TIMESTAMP(), t.due_date < ?)' : 't.due_date < ?';
        $legacyMinutes='FLOOR(MOD(TIME_TO_SEC(t.end_time)-TIME_TO_SEC(t.start_time)+86400,86400)/60)';
        $minutes = $migrated ? "COALESCE(TIMESTAMPDIFF(MINUTE,t.scheduled_start_utc,t.scheduled_end_utc),$legacyMinutes)" : $legacyMinutes;
        $timing=$this->timingExpressions();
        $worked=str_replace('tsm.name','ts.name',$timing['reportSeconds']);
        // Select a single current assignee so duplicate active assignments cannot inflate totals.
        $stmt = $this->conn->prepare("SELECT a.user_id AS ownerId,
            COALESCE(NULLIF(TRIM(u.name),''),'Unassigned') AS coordinatorName,
            SUM(LOWER(ts.name)='assigned' OR (ts.name='Pending' AND a.user_id IS NOT NULL)) assignedTasks,
            SUM(COALESCE(ts.name,'Pending')='Pending' AND a.user_id IS NULL) pendingTasks,
            SUM(LOWER(REPLACE(ts.name,'_',' ')) IN ('active','in progress','running')) inProgressTasks,
            SUM(LOWER(ts.name)='completed') completedTasks,
            SUM(($open) AND ($late)) overdueTasks,
            SUM($open) totalActiveTasks,
            SUM($worked) workedSeconds, COUNT($worked) timedTasks,
            COUNT(CASE WHEN {$timing['start']} IS NOT NULL THEN $worked END) verifiedTasks,
            SUM(CASE WHEN $day BETWEEN ? AND ? AND LOWER(ts.name)<>'cancelled'
                THEN GREATEST(0,COALESCE($minutes,0)) ELSE 0 END) totalWorkMinutes
            FROM tasks t LEFT JOIN task_status_master ts ON ts.id=t.status_id
            LEFT JOIN (SELECT task_id,MAX(id) id FROM task_assignments WHERE is_active=1 GROUP BY task_id) last_a ON last_a.task_id=t.id
            LEFT JOIN task_assignments a ON a.id=last_a.id
            LEFT JOIN users u ON u.id=a.user_id
            WHERE $filter GROUP BY a.user_id,u.name");
        $stmt->execute([$today,$from,$to,$from,$to]);
        $rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            foreach ($row as $key=>$value) {
                if ($key!=='coordinatorName') $row[$key]=(int)$value;
            }
        }
        echo json_encode(['success'=>true,'from'=>$from,'to'=>$to,'data'=>$rows]);
    }

    private function tableExists(string $table): bool {
        $stmt = $this->conn->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?");
        $stmt->execute([$table]);
        return (int)$stmt->fetchColumn() > 0;
    }

    private function hasColumn(string $table, string $column): bool {
        $stmt = $this->conn->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?");
        $stmt->execute([$table, $column]);
        return (int)$stmt->fetchColumn() > 0;
    }

    private function feedbackFields(): string {
        $fields=[];
        foreach (FeedbackModel::EXTENDED_FIELDS as $field) {
            $fields[]=$this->hasColumn('task_feedback',$field) ? "tf.`$field`" : "NULL AS `$field`";
        }
        return implode(', ', $fields);
    }

    private function baseSelect(): string {
        $companyTable = 'clients';
        $statusTable = $this->tableExists('task_status') ? 'task_status' : 'task_status_master';
        $assignedByColumn = $this->hasColumn('tasks', 'assigned_by') ? 't.assigned_by' : 'ta.assigned_by';

        return "
            FROM tasks t
            LEFT JOIN candidates cd ON cd.id = t.candidate_id
            LEFT JOIN {$companyTable} c_task ON c_task.id = t.client_id
            LEFT JOIN {$companyTable} c_candidate ON c_candidate.id = cd.client_id
            LEFT JOIN {$companyTable} c_client ON c_client.id = t.client_id
            LEFT JOIN task_assignments ta ON ta.id = (
                SELECT ta2.id
                FROM task_assignments ta2
                WHERE ta2.task_id = t.id
                  ORDER BY ta2.is_active DESC,ta2.id DESC
                LIMIT 1
            )
            LEFT JOIN users u ON u.id = ta.user_id
            LEFT JOIN users assigned_by_user ON assigned_by_user.id = {$assignedByColumn}
            LEFT JOIN task_feedback tf ON tf.id=(SELECT MAX(f.id) FROM task_feedback f WHERE f.task_id=t.id)
            LEFT JOIN users feedback_expert ON feedback_expert.id = tf.expert_id
            LEFT JOIN task_types tt ON tt.id = t.task_type_id
            LEFT JOIN {$statusTable} tsm ON tsm.id = t.status_id
            LEFT JOIN (
                SELECT tc1.*
                FROM task_comments tc1
                INNER JOIN (
                    SELECT task_id, MAX(id) AS latest_id
                    FROM task_comments
                    GROUP BY task_id
                ) latest_comment ON latest_comment.latest_id = tc1.id
            ) latest_task_comment ON latest_task_comment.task_id = t.id
        ";
    }

    private function applyFilters(array &$params, ?array $input=null): string {
        $input ??= $_GET;
        $candidateId = isset($input['candidate_id']) && $input['candidate_id'] !== '' ? (int)$input['candidate_id'] : null;
        $expertId = isset($input['expert_id']) && $input['expert_id'] !== '' ? (int)$input['expert_id'] : null;
        $taskTypeId = isset($input['task_type_id']) && $input['task_type_id'] !== '' ? (int)$input['task_type_id'] : null;
        $clientId = isset($input['client_id']) && $input['client_id'] !== '' ? (int)$input['client_id'] : null;
        $companyId = isset($input['company_id']) && $input['company_id'] !== '' ? (int)$input['company_id'] : null;
        $statusId = isset($input['status_id']) && $input['status_id'] !== '' ? (int)$input['status_id'] : null;
        $fromDate = $input['from_date'] ?? null;
        $toDate = $input['to_date'] ?? null;

        $where = ["1=1"];
        if ($candidateId !== null) { $where[] = "t.candidate_id = :candidate_id"; $params[':candidate_id'] = $candidateId; }
        if ($expertId !== null) { $where[] = "ta.user_id = :expert_id"; $params[':expert_id'] = $expertId; }
        if ($taskTypeId !== null) { $where[] = "t.task_type_id = :task_type_id"; $params[':task_type_id'] = $taskTypeId; }
        if ($clientId !== null) { $where[] = "COALESCE(t.client_id,cd.client_id) = :client_id"; $params[':client_id'] = $clientId; }
        if ($companyId !== null) { $where[] = "(t.client_id = :company_id OR cd.client_id = :company_id)"; $params[':company_id'] = $companyId; }
        if ($statusId !== null) { $where[] = "t.status_id = :status_id"; $params[':status_id'] = $statusId; }
        if (!empty($fromDate)) { $where[] = "t.due_date >= :from_date"; $params[':from_date'] = $fromDate; }
        if (!empty($toDate)) { $where[] = "t.due_date <= :to_date"; $params[':to_date'] = $toDate; }
        return implode(' AND ', $where);
    }

    private function reportOrder(bool $client=false): string {
        $columns=['taskId'=>'task_id','candidate'=>'candidate_name','taskType'=>'task_type',
            'technicalExpert'=>'technical_expert','assignedBy'=>'assigned_by','clientCompany'=>'company_name',
            'status'=>'task_status','dueDate'=>'t.due_date','schedule'=>'COALESCE(scheduled_start_time, TIMESTAMP(t.due_date,t.start_time)-INTERVAL 330 MINUTE)',
            'duration'=>'duration','feedbackSubmittedDate'=>'feedback_date','averageScore'=>'average_score'];
        if ($client) $columns=['candidate'=>'candidate_name','status'=>'task_status','dueDate'=>'t.due_date',
            'clientName'=>'client_name','expertName'=>'expert_name','taskStartTime'=>'task_start_time',
            'technical'=>'technical','communication'=>'communication','confidence'=>'confidence',
            'projectExplanation'=>'project_explanation','overall'=>'overall','areaOfImprovements'=>'area_of_improvements','comments'=>'comments'];
        $column=$columns[$_GET['sort'] ?? ''] ?? null;
        $dir=($_GET['direction'] ?? '')==='asc'?'ASC':'DESC';
        return $column ? "$column $dir, t.id DESC" : 't.due_date DESC, t.id DESC';
    }

    private function paginateClause(array &$params): string {
        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = max(1, min(200, (int)($_GET['limit'] ?? 20)));
        $offset = ($page - 1) * $limit;
        $params[':offset'] = $offset;
        $params[':limit'] = $limit;
        return " LIMIT :offset, :limit";
    }

    private function completedTaskWhere(): string {
        return FeedbackEligibility::sql('tt.name', 'tsm.name');
    }

    // Only project verified clocks. Old installations and partial migrations may
    // have independent task and assignment schemas.
    private function timingExpressions(): array {
        $columns = $this->conn->query("SELECT CONCAT(TABLE_NAME,'.',COLUMN_NAME)
            FROM information_schema.columns WHERE table_schema=DATABASE()
            AND table_name IN ('tasks','task_assignments')
            AND column_name IN ('clock_verified','task_start_time','task_end_time',
                'scheduled_start_utc','scheduled_end_utc','assigned_utc','duration')")->fetchAll(PDO::FETCH_COLUMN);
        $has = array_fill_keys($columns,true);
        $verified = isset($has['tasks.clock_verified'],$has['tasks.task_start_time'],$has['tasks.task_end_time']);
        // Historical clocks can support an estimate when stored whole minutes agree.
        // Never use planned minutes alone or change the clock verification flag.
        $trusted = $verified ? 't.clock_verified=1' : '0';
        $matching = isset($has['tasks.duration']) ? 't.duration=TIMESTAMPDIFF(MINUTE,t.task_start_time,t.task_end_time)' : '0';
        $seconds = isset($has['tasks.task_start_time'],$has['tasks.task_end_time'])
            ? "CASE WHEN LOWER(tsm.name)='completed' AND t.task_end_time>=t.task_start_time
                AND ($trusted OR $matching) THEN TIMESTAMPDIFF(SECOND,t.task_start_time,t.task_end_time) END"
            : 'NULL';
        return [
            'rawStart'=>isset($has['tasks.task_start_time'])?'t.task_start_time':'NULL',
            'reportSeconds'=>$seconds,
            'start'=>$verified ? 'IF(t.clock_verified,t.task_start_time,NULL)' : 'NULL',
            'end'=>$verified ? 'IF(t.clock_verified,t.task_end_time,NULL)' : 'NULL',
            'duration'=>$verified ? TaskDuration::actualMinutesSql('tsm') : 'NULL',
            'finished'=>$verified ? 'IF(t.clock_verified AND t.task_end_time>=t.task_start_time,TIMESTAMPDIFF(MINUTE,t.task_start_time,t.task_end_time),NULL)' : 'NULL',
            'scheduledStart'=>isset($has['tasks.scheduled_start_utc']) ? 't.scheduled_start_utc' : 'NULL',
            'scheduledEnd'=>isset($has['tasks.scheduled_end_utc']) ? 't.scheduled_end_utc' : 'NULL',
            'assigned'=>isset($has['task_assignments.assigned_utc']) ? 'ta.assigned_utc' : 'NULL',
        ];
    }

    private function bindListParams(PDOStatement $stmt, array $params): void {
        foreach ($params as $k => $v) {
            $type = in_array($k, [':offset', ':limit', ':candidate_id', ':expert_id', ':task_type_id', ':client_id', ':company_id', ':status_id'], true) ? PDO::PARAM_INT : PDO::PARAM_STR;
            $stmt->bindValue($k, $v, $type);
        }
    }


    private function formatEasternFromUtc(?string $value): string {
        if ($value === null || trim($value) === '') return 'N/A';
        try {
            $dt = new DateTime(trim($value), new DateTimeZone('UTC'));
            $dt->setTimezone(new DateTimeZone('America/New_York'));
            return $dt->format('m-d-Y h:i A T');
        } catch (Throwable $e) {
            return 'N/A';
        }
    }

    private function runListReport(string $extraWhere = '', string $baseWhere = '', bool $includeSchedule = false, bool $includePaginationMeta = false): void {
        try {
            $params = [];
            $where = $baseWhere !== '' ? $baseWhere : '1=1';
            $filterWhere = $this->applyFilters($params);
            if ($filterWhere !== '1=1') $where .= " AND {$filterWhere}";
            if ($extraWhere) $where .= " AND {$extraWhere}";
            if ($extraWhere === 'tf.id IS NULL' && ($_GET['summary'] ?? '') === 'expert') {
                $stmt = $this->conn->prepare("SELECT COALESCE(NULLIF(TRIM(u.name),''),'N/A') AS expertName,
                    COUNT(DISTINCT t.id) AS pending_count " . $this->baseSelect() . "
                    WHERE {$where} GROUP BY expertName ORDER BY pending_count DESC, expertName");
                $this->bindListParams($stmt, $params);
                $stmt->execute();
                $summary = [];
                foreach ($stmt as $row) {
                    $summary[] = ['expertName'=>$row['expertName'], 'count'=>(int)$row['pending_count']];
                }
                echo json_encode(['success'=>true,'summary'=>$summary], JSON_THROW_ON_ERROR);
                return;
            }
            $timing = $this->timingExpressions();
            $scheduleSelect = '';
            if ($includeSchedule) {
                $scheduledStartExpr = $timing['scheduledStart'];
                $scheduledEndExpr = $timing['scheduledEnd'];
                $version=$this->hasColumn('tasks','timing_version')?'t.timing_version':'0';
                $scheduleSelect = ", t.start_time,t.end_time,$version AS timing_version,
                {$scheduledStartExpr} AS scheduled_start_time,
                {$scheduledEndExpr} AS scheduled_end_time";
            }
            $paginationMeta = null;
            if ($includePaginationMeta) {
                $page = max(1, (int)($_GET['page'] ?? 1));
                $limit = max(1, min(200, (int)($_GET['limit'] ?? 20)));
                $countStmt = $this->conn->prepare("SELECT COUNT(DISTINCT t.id) " . $this->baseSelect() . " WHERE {$where}");
                $this->bindListParams($countStmt, $params);
                $countStmt->execute();
                $totalRecords = (int)$countStmt->fetchColumn();
                $totalPages = max(1, (int)ceil($totalRecords / $limit));
                if ($page > $totalPages) {
                    $page = $totalPages;
                }
                $params[':offset'] = ($page - 1) * $limit;
                $params[':limit'] = $limit;
                $limitClause = " LIMIT :offset, :limit";
                $paginationMeta = ['total_records' => $totalRecords, 'total_pages' => $totalPages, 'page' => $page, 'limit' => $limit];
            } else {
                $limitClause = $this->paginateClause($params);
            }
            $durationExpr = 'FLOOR(('.$timing['reportSeconds'].')/60)';
            $sql = "SELECT DISTINCT
                t.id AS task_id,
                COALESCE(cd.name, 'N/A') AS candidate_name,
                COALESCE(c_task.company_name, c_candidate.company_name, c_client.company_name, 'N/A') AS company_name,
                COALESCE(tt.name, 'N/A') AS task_type,
                COALESCE(u.name, feedback_expert.name, 'N/A') AS technical_expert,
                DATE(t.due_date) AS due_date,
                {$durationExpr} AS duration,
                {$timing['assigned']} AS assigned_at, {$timing['start']} task_start_time, {$timing['end']} task_end_time,
                COALESCE({$timing['start']},{$timing['scheduledStart']}) AS eastern_source_time,
                COALESCE(tsm.name, 'N/A') AS status_name,
                COALESCE(tsm.name, 'N/A') AS task_status,
                COALESCE(assigned_by_user.name, 'N/A') AS assigned_by,
                CASE
                    WHEN LOWER(COALESCE(tsm.name, '')) = 'completed' AND tf.id IS NOT NULL THEN 'Submitted'
                    WHEN LOWER(COALESCE(tsm.name, '')) = 'completed' THEN 'Pending'
                    ELSE 'Not Available'
                END AS feedback_status,
                tf.created_at AS feedback_date{$scheduleSelect},
                ROUND(((COALESCE(tf.communication,0) + COALESCE(tf.technical,0) + COALESCE(tf.confidence,0) + COALESCE(tf.project_explanation,0)) /
                    NULLIF(
                        (CASE WHEN tf.communication IS NOT NULL THEN 1 ELSE 0 END +
                         CASE WHEN tf.technical IS NOT NULL THEN 1 ELSE 0 END +
                         CASE WHEN tf.confidence IS NOT NULL THEN 1 ELSE 0 END +
                         CASE WHEN tf.project_explanation IS NOT NULL THEN 1 ELSE 0 END),0
                    )),2) AS average_score
                " . $this->baseSelect() . "
                WHERE {$where}
                ORDER BY " . $this->reportOrder() . $limitClause;
            $stmt = $this->conn->prepare($sql);
            $this->bindListParams($stmt, $params);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $rows = array_map(function (array $row) {
                if (array_key_exists('scheduled_start_time',$row)) {
                    [$row['scheduled_start_time'],$row['scheduled_end_time'],$row['estimated_schedule']]=TaskTiming::displaySchedule($row+[
                        'scheduled_start_utc'=>$row['scheduled_start_time'],'scheduled_end_utc'=>$row['scheduled_end_time']]);
                    unset($row['start_time'],$row['end_time']);
                    $row['estimated_duration']=$row['duration']!==null && !$row['task_start_time'];
                }
                $row['est_time'] = $this->formatEasternFromUtc(isset($row['eastern_source_time']) ? (string)$row['eastern_source_time'] : null);
                foreach (['assigned_at','task_start_time','task_end_time','feedback_date','scheduled_start_time','scheduled_end_time'] as $field) {
                    if (isset($row[$field])) $row[$field]=TaskTiming::eastern($row[$field]);
                }
                if (!empty($row['estimated_start'])) $row['est_time'].=' (estimated)';
                unset($row['eastern_source_time']);
                return $row;
            }, $rows);
            $response = ['success' => true, 'data' => $rows];
            if ($paginationMeta !== null) {
                $response = array_merge($response, $paginationMeta, ['pagination' => $paginationMeta]);
            }
            echo json_encode($response);
        } catch (Throwable $e) {
            http_response_code(500);
            error_log('Manager report query failed: '.$e->getMessage());
            echo json_encode(['success'=>false,'message'=>'Unable to load the report. Please retry.']);
        }
    }

    public function recalculateTaskDuration(): void {
        try {
            if ($this->timingExpressions()['duration'] === 'NULL') {
                http_response_code(409);
                echo json_encode(['success'=>false,'message'=>'Duration recalculation requires verified task timestamps.']);
                return;
            }
            $skipped=(int)$this->conn->query("SELECT COUNT(*) FROM tasks WHERE clock_verified=0 OR task_start_time IS NULL OR task_end_time IS NULL OR task_start_time>task_end_time")->fetchColumn();
            $sql = "UPDATE tasks SET duration=TIMESTAMPDIFF(MINUTE,task_start_time,task_end_time)
                WHERE clock_verified=1 AND task_end_time>=task_start_time AND (duration IS NULL OR duration=0)";
            $stmt = $this->conn->prepare($sql);
            $stmt->execute();

            echo json_encode([
                'success' => true,
                'updated' => $stmt->rowCount(),
                'skipped' => $skipped,
            ]);
        } catch (Throwable $e) {
            http_response_code(500);
            error_log(__METHOD__.': '.$e->getMessage());
            echo json_encode(['success'=>false,'message'=>'Unable to process this report. Please retry.']);
        }
    }

    public function feedbackPending(): void { $this->runListReport('tf.id IS NULL', $this->completedTaskWhere(), true, true); }
    public function tasksSummary(): void { $this->runListReport('', '', true, true); }
    public function feedbackReport(): void { $this->runListReport('tf.id IS NOT NULL', $this->completedTaskWhere(), true, true); }

    public function feedbackForClient(): void {
        try {
            $timing = $this->timingExpressions();
            $params = [];
            $where = $this->completedTaskWhere();
            $filterWhere = $this->applyFilters($params);
            if ($filterWhere !== '1=1') $where .= " AND {$filterWhere}";
            $where .= " AND tf.id IS NOT NULL";

            $page = max(1, (int)($_GET['page'] ?? 1));
            $limit = max(1, min(200, (int)($_GET['limit'] ?? 20)));
            $countStmt = $this->conn->prepare("SELECT COUNT(DISTINCT t.id) " . $this->baseSelect() . " WHERE {$where}");
            $this->bindListParams($countStmt, $params);
            $countStmt->execute();
            $totalRecords = (int)$countStmt->fetchColumn();
            $totalPages = max(1, (int)ceil($totalRecords / $limit));
            if ($page > $totalPages) $page = $totalPages;
            $params[':offset'] = ($page - 1) * $limit;
            $params[':limit'] = $limit;


            $sql = "SELECT DISTINCT
                t.id AS task_id,
                COALESCE(cd.name, 'N/A') AS candidate_name,
                COALESCE(tsm.name, 'N/A') AS task_status,
                {$timing['start']} AS task_start_time,
                CASE
                    WHEN t.due_date IS NULL THEN 'N/A'
                    ELSE DATE_FORMAT(t.due_date, '%d-%m-%Y')
                END AS due_date,
                COALESCE(c_task.company_name, c_candidate.company_name, c_client.company_name, 'N/A') AS client_name,
                COALESCE(u.name, feedback_expert.name, 'N/A') AS expert_name,
                tf.communication,
                tf.technical,
                tf.confidence,
                tf.project_explanation,
                tf.overall,
                tf.area_of_improvements,
                {$this->feedbackFields()},
                tf.created_at AS feedback_date, COALESCE(latest_task_comment.comment, '') AS comments
                " . $this->baseSelect() . "
                WHERE {$where}
                ORDER BY " . $this->reportOrder(true) . "
                LIMIT :offset, :limit";
            $stmt = $this->conn->prepare($sql);
            $this->bindListParams($stmt, $params);
            $stmt->execute();
            $rows = array_map(
                static fn (array $row): array => FeedbackModel::map(array_replace($row,[
                    'task_start_time'=>TaskTiming::eastern($row['task_start_time']),
                    'feedback_date'=>TaskTiming::eastern($row['feedback_date']??null)
                ])),
                $stmt->fetchAll(PDO::FETCH_ASSOC)
            );
            echo json_encode([
                'success' => true,
                'data' => $rows,
                'total_records' => $totalRecords,
                'total_pages' => $totalPages,
                'page' => $page,
                'limit' => $limit,
                'pagination' => ['total_records' => $totalRecords, 'total_pages' => $totalPages, 'page' => $page, 'limit' => $limit],
            ]);
        } catch (Throwable $e) {
            http_response_code(500);
            error_log(__METHOD__.': '.$e->getMessage());
            echo json_encode(['success'=>false,'message'=>'Unable to process this report. Please retry.']);
        }
    }

    private const FAILURE_REASONS = [
        'Client rejection','Technical expert issue','Interview rejection','Task rejection','Other rejection'
    ];

    public function finalOutcome(array $user, ?array $input): void {
        $write=$_SERVER['REQUEST_METHOD']==='POST';
        $id=(int)($input['task_id'] ?? 0);
        $role=$user['role'] ?? '';
        if (!$id || empty($user['id']) || !in_array($role,['manager','coordinator'],true)) {
            http_response_code(403);
            echo json_encode(['message'=>'Access denied']);
            return;
        }
        $db=$this->conn;
        try {
            if (!$this->tableExists('task_final_outcomes')) {
                http_response_code(503);
                echo json_encode(['message'=>'Install task_final_outcomes.sql before recording final outcomes.']);
                return;
            }
            if ($write) $db->beginTransaction();
            $task=$db->prepare("SELECT LOWER(TRIM(s.name)) FROM tasks t JOIN task_status_master s ON s.id=t.status_id
                WHERE t.id=?".($write?' FOR UPDATE':''));
            $task->execute([$id]);
            if ($task->fetchColumn()!=='completed') {
                throw new DomainException('Only completed tasks can receive a final outcome.',422);
            }
            $history=$db->prepare("SELECT o.id,o.outcome,o.reason,o.final_comment,o.actor_role,u.name AS author,o.recorded_utc
                FROM task_final_outcomes o LEFT JOIN users u ON u.id=o.actor_id WHERE o.task_id=? ORDER BY o.id DESC");
            $history->execute([$id]);
            $rows=$history->fetchAll(PDO::FETCH_ASSOC);
            if ($write) {
                $outcome=$input['outcome'] ?? '';
                $reason=$outcome==='failed' ? ($input['reason'] ?? '') : null;
                $comment=is_string($input['comment'] ?? null) ? trim($input['comment']) : '';
                if (!in_array($outcome,['success','failed'],true) ||
                    ($outcome==='failed' && !in_array($reason,self::FAILURE_REASONS,true)) ||
                    !preg_match('/\S/u',$comment) || mb_strlen($comment)>2000) {
                    throw new DomainException('Choose a valid outcome and failure reason and enter a final comment (up to 2,000 characters).',422);
                }
                if ((int)($input['previous_id'] ?? -1)!==(int)($rows[0]['id'] ?? 0)) {
                    throw new DomainException('Another reviewer saved a decision. Reopen the task to review it first.',409);
                }
                $db->prepare("INSERT INTO task_final_outcomes(task_id,outcome,reason,final_comment,actor_id,actor_role,recorded_utc)
                    VALUES(?,?,?,?,?,?,UTC_TIMESTAMP())")->execute([$id,$outcome,$reason,$comment,$user['id'],$role]);
                $db->commit();
                echo json_encode(['success'=>true]);
                return;
            }
            foreach ($rows as &$row) $row['at']=TaskTiming::eastern($row['recorded_utc']);
            echo json_encode(['history'=>$rows,'reasons'=>self::FAILURE_REASONS],JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $known=$e instanceof DomainException;
            if (!$known) error_log(__METHOD__.': '.$e->getMessage());
            http_response_code($known?$e->getCode():500);
            echo json_encode(['message'=>$known?$e->getMessage():'Unable to process the final outcome.']);
        }
    }

    // Completion measures work. The latest review determines its business result.
    private function techGroups(): array {
        $installed=$this->tableExists('task_final_outcomes');
        $join=$installed ? " LEFT JOIN task_final_outcomes decision ON decision.id=(
            SELECT o.id FROM task_final_outcomes o WHERE o.task_id=t.id ORDER BY o.id DESC LIMIT 1)
            LEFT JOIN users reviewer ON reviewer.id=decision.actor_id " : '';
        $fields=$installed ? "decision.outcome,decision.reason,decision.final_comment,decision.actor_role,
            reviewer.name AS author,decision.recorded_utc," : '';
        $status="LOWER(TRIM(REPLACE(REPLACE(tsm.name,'-',' '),'_',' ')))";
        $completed="$status='completed'";
        $result=$installed?'decision.outcome':'NULL';
        return [$join,$fields,[
            'completed'=>$completed,
            'success'=>"($status IN ('success','successful') OR ($completed AND $result='success'))",
            'failed'=>"($status IN ('failed','rejected') OR ($completed AND $result='failed'))",
            'other'=>"$status IN ('cancelled','canceled','no show','noshow','rescheduled')"
        ]];
    }

    public function techVsTasks(): void {
        try {
            $params = [];
            $where = $this->applyFilters($params) . ' AND ta.user_id IS NOT NULL';
            $order=$_GET['sort'] ?? '';
            $order=in_array($order,['technical_expert','total_completed_hours','completed_count','success_count','failed_count','other_count','success_ratio'],true)
                ? $order.(($_GET['direction'] ?? '')==='asc'?' ASC':' DESC') : 'success_ratio DESC, completed_count DESC';
            [$join,,$groups]=$this->techGroups();
            $other=$groups['other'];
            $failed=$groups['failed'];
            $success=$groups['success'];
            if (isset($groups[$_GET['status'] ?? ''])) $where.=' AND '.$groups[$_GET['status']];
            $timing = $this->timingExpressions();
            $seconds = $timing['reportSeconds'];
            $sql = "SELECT
                ta.user_id AS expert_id,
                MAX(t.id) AS task_id,
                u.name AS technical_expert,
                ROUND(SUM({$seconds})/3600,2) AS total_completed_hours,
                SUM({$seconds}) AS completed_seconds,
                COUNT({$seconds}) AS timed_count,
                COUNT(CASE WHEN {$timing['start']} IS NOT NULL THEN {$seconds} END) AS verified_count,
                COUNT(DISTINCT CASE WHEN LOWER(tsm.name)='completed' THEN t.id END) AS completed_count,
                SUM(CASE WHEN {$success} THEN 1 ELSE 0 END) AS success_count,
                SUM(CASE WHEN {$failed} THEN 1 ELSE 0 END) AS failed_count,
                SUM(CASE WHEN {$other} THEN 1 ELSE 0 END) AS other_count,
                ROUND((SUM(CASE WHEN {$success} THEN 1 ELSE 0 END) / NULLIF(SUM(CASE WHEN {$success} OR {$failed} THEN 1 ELSE 0 END),0)) * 100,2) AS success_ratio
                " . $this->baseSelect() . $join . "
                WHERE {$where}
                GROUP BY ta.user_id, u.name
                ORDER BY $order, ta.user_id" . $this->paginateClause($params);
            $stmt = $this->conn->prepare($sql);
            foreach ($params as $k => $v) {
                $type = in_array($k, [':offset', ':limit', ':candidate_id', ':expert_id', ':task_type_id', ':client_id', ':company_id', ':status_id'], true) ? PDO::PARAM_INT : PDO::PARAM_STR;
                $stmt->bindValue($k, $v, $type);
            }
            $stmt->execute();
            echo json_encode(['success' => true, 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
        } catch (Throwable $e) {
            http_response_code(500);
            error_log(__METHOD__.': '.$e->getMessage());
            echo json_encode(['success'=>false,'message'=>'Unable to process this report. Please retry.']);
        }
    }

    public function techVsTaskDetails(): void {
        try {
            $request = $_SERVER['REQUEST_METHOD'] === 'POST'
                ? (json_decode(file_get_contents('php://input'), true) ?? [])
                : $_GET;

            $expertId = (int)($request['expert_id'] ?? 0);
            if ($expertId <= 0) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Expert ID is required']);
                return;
            }

            $status = strtolower(trim((string)($request['status'] ?? '')));
            [$join,$fields,$groups]=$this->techGroups();
            $allowedStatuses = array_keys($groups);
            if ($status !== '' && !in_array($status, $allowedStatuses, true)) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Invalid status filter']);
                return;
            }
            $limit = max(1, min(5000, (int)($request['limit'] ?? 1000)));

            $timing = $this->timingExpressions();
            $seconds = $timing['reportSeconds'];

            $params = [':limit'=>$limit];
            $where = [$this->applyFilters($params,$request)];
            if ($status!=='') $where[]=$groups[$status];
            if (isset($groups[$request['group_filter'] ?? ''])) $where[]=$groups[$request['group_filter']];

            $sql = "SELECT DISTINCT
                t.id AS task_id, {$fields}
                COALESCE(cd.name, 'N/A') AS candidate_name,
                COALESCE(c_task.company_name, c_candidate.company_name, c_client.company_name, 'N/A') AS client_company,
                COALESCE(tt.name, 'N/A') AS task_type,
                COALESCE(tsm.name, 'N/A') AS task_status,
                DATE(t.due_date) AS task_date,
                COALESCE({$timing['start']},{$timing['rawStart']},{$timing['scheduledStart']}) AS eastern_source_time,
                IF({$timing['start']} IS NULL AND {$timing['rawStart']} IS NOT NULL,1,0) AS estimated_start,
                FLOOR(({$seconds})/60) AS duration,
                IF({$timing['start']} IS NULL AND ({$seconds}) IS NOT NULL,1,0) AS estimated,
                CASE
                    WHEN LOWER(COALESCE(tsm.name, '')) = 'completed' AND tf.id IS NOT NULL THEN 'Submitted'
                    WHEN LOWER(COALESCE(tsm.name, '')) = 'completed' THEN 'Pending'
                    ELSE 'Not Available'
                END AS feedback_status,
                COALESCE(tf.overall, 0) AS average_score,
                COALESCE(assigned_by_user.name, 'N/A') AS assigned_by
                " . $this->baseSelect() . $join . "
                WHERE " . implode(' AND ', $where) . "
                ORDER BY t.created_at DESC
                LIMIT :limit";

            $stmt = $this->conn->prepare($sql);
            foreach ($params as $k => $v) {
                $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
            }
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $rows = array_map(function (array $row) {
                if (isset($row['recorded_utc'])) $row['reviewed_at']=TaskTiming::eastern($row['recorded_utc']);
                $row['est_time'] = $this->formatEasternFromUtc(isset($row['eastern_source_time']) ? (string)$row['eastern_source_time'] : null);
                foreach (['assigned_at','task_start_time','task_end_time','feedback_date','scheduled_start_time','scheduled_end_time'] as $field) {
                    if (isset($row[$field])) $row[$field]=TaskTiming::eastern($row[$field]);
                }
                if (!empty($row['estimated_start'])) $row['est_time'].=' (estimated)';
                unset($row['eastern_source_time']);
                return $row;
            }, $rows);
            echo json_encode(['success' => true, 'data' => $rows]);
        } catch (Throwable $e) {
            http_response_code(500);
            error_log(__METHOD__.': '.$e->getMessage());
            echo json_encode(['success'=>false,'message'=>'Unable to process this report. Please retry.']);
        }
    }

    public function taskDetails(int $id): void {
        try {
            $timing = $this->timingExpressions();
            $sql = "SELECT
                t.id AS task_id,
                COALESCE(cd.name, 'N/A') AS candidate,
                COALESCE(c_task.company_name, c_candidate.company_name, c_client.company_name, 'N/A') AS company_name,
                COALESCE(u.name, 'N/A') AS technical_expert,
                COALESCE(tt.name, 'N/A') AS task_type,
                COALESCE(tsm.name, 'N/A') AS status_name,
                COALESCE(tsm.name, 'N/A') AS task_status,
                DATE(t.due_date) AS due_date,
                {$timing['start']} AS task_start_time,
                {$timing['end']} AS task_end_time,
                {$timing['finished']} AS duration,
                latest_task_comment.comment AS initial_comment,
                tf.communication,
                tf.technical,
                tf.confidence,
                tf.project_explanation,
                tf.overall,
                tf.area_of_improvements,
                {$this->feedbackFields()},
                tf.created_at AS feedback_date,
                ((COALESCE(tf.communication,0) + COALESCE(tf.technical,0) + COALESCE(tf.confidence,0) + COALESCE(tf.project_explanation,0)) / 4) AS average_score
                " . $this->baseSelect() . "
                WHERE t.id = :task_id
                LIMIT 1";
            $stmt = $this->conn->prepare($sql);
            $stmt->bindValue(':task_id', $id, PDO::PARAM_INT);
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) { http_response_code(404); echo json_encode(['success'=>false,'message'=>'Task not found']); return; }
            foreach (['task_start_time','task_end_time','feedback_date'] as $field) $row[$field]=TaskTiming::eastern($row[$field]);
            echo json_encode(['success' => true, 'data' => FeedbackModel::map($row)]);
        } catch (Throwable $e) {
            http_response_code(500);
            error_log(__METHOD__.': '.$e->getMessage());
            echo json_encode(['success'=>false,'message'=>'Unable to process this report. Please retry.']);
        }
    }

    public function expertAvailabilityMatrix(): void {
        try {
            $date = (string)($_GET['date'] ?? date('Y-m-d'));
            $expertId = isset($_GET['expert_id']) && $_GET['expert_id'] !== '' ? (int)$_GET['expert_id'] : null;
            $taskTypeId = isset($_GET['task_type_id']) && $_GET['task_type_id'] !== '' ? (int)$_GET['task_type_id'] : null;
            $status = strtolower(trim((string)($_GET['status'] ?? '')));

            $startEastern = new DateTime($date . ' 00:00:00', new DateTimeZone('America/New_York'));
            $endEastern = (clone $startEastern)->modify('+1 day');
            $startUtc = (clone $startEastern)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $endUtc = (clone $endEastern)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');

            $expertWhere = ["u.status = 'active'", "LOWER(COALESCE(r.name,'')) LIKE '%expert%'"];
            $expertParams = [];
            if ($expertId !== null) { $expertWhere[] = 'u.id = :expert_id'; $expertParams[':expert_id'] = $expertId; }
            $expertsStmt = $this->conn->prepare("SELECT DISTINCT u.id, u.name FROM users u LEFT JOIN roles r ON r.id=u.role_id WHERE " . implode(' AND ', $expertWhere) . " ORDER BY u.name ASC");
            foreach ($expertParams as $k => $v) { $expertsStmt->bindValue($k, $v, PDO::PARAM_INT); }
            $expertsStmt->execute();
            $experts = $expertsStmt->fetchAll(PDO::FETCH_ASSOC);

            $legacyZone = null;
            $taskWhere = ['ta.user_id IS NOT NULL'];
            $slotSelect = $this->timingExpressions()['scheduledStart'];
            if ($slotSelect === 'NULL') {
                // Same source default as migrate_task_timing.php. Convert in PHP
                // because shared MySQL hosts may lack named time zone tables.
                $legacyZone = new DateTimeZone(getenv('CRM_LEGACY_SCHEDULE_ZONE') ?: 'Asia/Kolkata');
                $slotSelect = 'TIMESTAMP(t.due_date,t.start_time)';
                $taskWhere[] = 't.due_date BETWEEN :first_day AND :last_day AND t.start_time IS NOT NULL';
                $params = [
                    ':first_day'=>(clone $startEastern)->setTimezone($legacyZone)->format('Y-m-d'),
                    ':last_day'=>(clone $endEastern)->modify('-1 second')->setTimezone($legacyZone)->format('Y-m-d'),
                ];
            } else {
                $taskWhere[] = 't.scheduled_start_utc >= :start_utc AND t.scheduled_start_utc < :end_utc';
                $params = [':start_utc'=>$startUtc, ':end_utc'=>$endUtc];
            }
            if ($expertId !== null) { $taskWhere[] = 'ta.user_id = :expert_id'; $params[':expert_id'] = $expertId; }
            if ($taskTypeId !== null) { $taskWhere[] = 't.task_type_id = :task_type_id'; $params[':task_type_id'] = $taskTypeId; }
            if ($status !== '') { $taskWhere[] = 'LOWER(REPLACE(tsm.name, " ", "_")) = :status'; $params[':status'] = $status; }

            $taskSql = "SELECT ta.user_id expert_id, cd.name candidate_name, tt.name task_type, LOWER(REPLACE(COALESCE(tsm.name,'assigned'),' ','_')) status_key,
                {$slotSelect} AS slot_start
                FROM tasks t
                INNER JOIN task_assignments ta ON ta.task_id=t.id AND ta.is_active=1
                LEFT JOIN candidates cd ON cd.id=t.candidate_id
                LEFT JOIN task_types tt ON tt.id=t.task_type_id
                LEFT JOIN task_status_master tsm ON tsm.id=t.status_id
                WHERE " . implode(' AND ', $taskWhere) . " ORDER BY slot_start ASC";
            $stmt = $this->conn->prepare($taskSql);
            foreach ($params as $k => $v) { $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR); }
            $stmt->execute();
            $tasks = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $slots = [];
            $cursor = new DateTime($startUtc,new DateTimeZone('UTC'));
            while ($cursor < $endEastern) {
                $next = (clone $cursor)->modify('+30 minutes');
                $slotKey = $cursor->format('Y-m-d H:i');
                $slots[$slotKey] = ['slot_key' => $slotKey, 'est_label' => (clone $cursor)->setTimezone(new DateTimeZone('America/New_York'))->format('h:i A T') . ' - ' . (clone $next)->setTimezone(new DateTimeZone('America/New_York'))->format('h:i A T'), 'tasks_by_expert' => []];
                $cursor = $next;
            }
            $utc = new DateTimeZone('UTC');
            $invalidSlots = 0;
            foreach ($tasks as $task) {
                $stamp = (string)$task['slot_start'];
                try {
                    $dt = TaskTiming::instant(substr($stamp,0,10),substr($stamp,11,8),$legacyZone?->getName() ?? 'UTC')
                        ->setTimezone($utc);
                } catch (InvalidArgumentException $e) {
                    $invalidSlots++;
                    continue;
                }
                $minute = ((int)$dt->format('i') >= 30) ? '30' : '00';
                $key = $dt->format('Y-m-d H:') . $minute;
                if (!isset($slots[$key])) continue;
                $slots[$key]['tasks_by_expert'][(string)$task['expert_id']] = [
                    'candidate_name' => (string)($task['candidate_name'] ?? 'N/A'),
                    'task_type' => (string)($task['task_type'] ?? 'N/A'),
                    'status_key' => (string)($task['status_key'] ?? 'assigned'),
                ];
            }

            $filterTaskTypes = $this->conn->query("SELECT id, name FROM task_types WHERE status='active' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
            $statusOptions = [
              ['key' => 'assigned', 'label' => 'Assigned'], ['key' => 'running', 'label' => 'Running'], ['key' => 'completed', 'label' => 'Completed'], ['key' => 'no_show', 'label' => 'No Show'], ['key' => 'rescheduled', 'label' => 'Rescheduled']
            ];
            echo json_encode(['success' => true, 'data' => ['date' => $date, 'legacy_zone'=>$legacyZone?->getName(), 'invalid_slots'=>$invalidSlots, 'experts' => $experts, 'slots' => array_values($slots), 'filters' => ['experts' => $experts, 'task_types' => $filterTaskTypes, 'statuses' => $statusOptions]]]);
        } catch (Throwable $e) {
            http_response_code(500);
            error_log(__METHOD__.': '.$e->getMessage());
            echo json_encode(['success'=>false,'message'=>'Unable to process this report. Please retry.']);
        }
    }
}
