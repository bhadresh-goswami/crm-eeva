<?php
require_once __DIR__.'/../services/TaskTiming.php';

require_once dirname(__DIR__) . "/config/database.php";
require_once dirname(__DIR__) . "/services/FeedbackEligibility.php";
require_once dirname(__DIR__) . "/services/LoggerService.php";

class ExpertReportsController {
    public function daily($authUser): void {
        try {
            $userId = is_array($authUser) ? (int)($authUser['id'] ?? 0) : (int)($authUser->id ?? 0);
            $date = trim((string)($_GET['report_date'] ?? ''));
            $parsed = DateTime::createFromFormat('!Y-m-d', $date ?: (new DateTime('now', new DateTimeZone('America/New_York')))->format('Y-m-d'));
            if (!$parsed || ($date !== '' && $parsed->format('Y-m-d') !== $date)) { throw new InvalidArgumentException('report_date must use YYYY-MM-DD format'); }
            $date = $parsed->format('Y-m-d');
            $conn = (new Database())->connect();
            $times = TaskTiming::reportFields($conn);
            $stmt = $conn->prepare("SELECT t.id, t.title, t.description, DATE(t.due_date) task_date, COALESCE(c.name,'') candidate_name, COALESCE(tt.name,'Unspecified') task_type, COALESCE(ts.name,'Pending') status_name, {$times['scheduled']} start_time,{$times['deadline']} end_time,{$times['start']} task_start_time,{$times['end']} task_end_time, tf.id feedback_id, COALESCE(tf.area_of_improvements,'') feedback, COALESCE(tf.overall,0) feedback_score FROM tasks t LEFT JOIN candidates c ON c.id=t.candidate_id LEFT JOIN task_types tt ON tt.id=t.task_type_id LEFT JOIN task_status_master ts ON ts.id=t.status_id LEFT JOIN task_feedback tf ON tf.id=(SELECT MAX(feedback.id) FROM task_feedback feedback WHERE feedback.task_id=t.id) WHERE EXISTS (SELECT 1 FROM task_assignments ta WHERE ta.task_id=t.id AND ta.user_id=? AND ta.id=(SELECT a.id FROM task_assignments a WHERE a.task_id=t.id ORDER BY a.is_active DESC,a.id DESC LIMIT 1)) AND DATE(t.due_date)=? ORDER BY t.start_time,t.id");
            $stmt->execute([$userId, $date]); $tasks = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $summary = ['assigned'=>count($tasks),'completed'=>0,'pending'=>0,'cancelled'=>0,'scheduled_minutes'=>0,'actual_minutes'=>0,'pending_feedback'=>0]; $types=[]; $positive=[]; $negative=[]; $eligible=0; $successful=0;
            foreach ($tasks as &$task) {
                $status=strtolower(trim((string)$task['status_name']));
                if (in_array($status,['completed','success'],true)) $summary['completed']++; elseif (str_contains($status,'cancel') || str_contains($status,'reschedul')) $summary['cancelled']++; else $summary['pending']++;
                $type=(string)$task['task_type']; $types[$type]=($types[$type]??0)+1;
                $task['planned_minutes']=intdiv(TaskTiming::seconds($task['start_time'],$task['end_time'])??0,60);
                $seconds=TaskTiming::seconds($task['task_start_time'],$task['task_end_time']);
                $task['actual_minutes']=$seconds===null ? null : intdiv($seconds,60);
                foreach (['start_time','end_time','task_start_time','task_end_time'] as $key) {
                    $task[$key]=TaskTiming::eastern($task[$key]);
                }
                $summary['scheduled_minutes']+=$task['planned_minutes']; $summary['actual_minutes']+=$task['actual_minutes'];
                if (in_array($status,['success','rejected'],true)) { $eligible++; if($status==='success')$successful++; }
                $feedback=trim(strip_tags((string)$task['feedback'])); if($feedback!=='') { $item=['text'=>$feedback,'task_type'=>$type,'candidate_name'=>$task['candidate_name']]; if((float)$task['feedback_score']>=3.5)$positive[]=$item; else $negative[]=$item; }
            } unset($task); ksort($types);
            $feedbackEligibleSql = FeedbackEligibility::sql('tt.name', 'ts.name');
            $pendingStmt = $conn->prepare("SELECT t.id task_id, DATE(t.due_date) task_date, COALESCE(c.name,'') candidate_name, COALESCE(tt.name,'Unspecified') task_type, {$times['end']} completed_at FROM tasks t LEFT JOIN candidates c ON c.id=t.candidate_id LEFT JOIN task_types tt ON tt.id=t.task_type_id LEFT JOIN task_status_master ts ON ts.id=t.status_id LEFT JOIN task_feedback tf ON tf.id=(SELECT MAX(feedback.id) FROM task_feedback feedback WHERE feedback.task_id=t.id) WHERE EXISTS (SELECT 1 FROM task_assignments ta WHERE ta.task_id=t.id AND ta.user_id=? AND ta.id=(SELECT a.id FROM task_assignments a WHERE a.task_id=t.id ORDER BY a.is_active DESC,a.id DESC LIMIT 1)) AND DATE(t.due_date)<=? AND tf.id IS NULL AND ({$feedbackEligibleSql}) ORDER BY t.due_date DESC,t.id DESC");
            $pendingStmt->execute([$userId,$date]); $pendingFeedback=$pendingStmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($pendingFeedback as &$pendingRow) $pendingRow['completed_at']=TaskTiming::eastern($pendingRow['completed_at']);
            unset($pendingRow);
            $pendingFeedbackCounts=[]; foreach($pendingFeedback as $item){$pendingFeedbackCounts[$item['task_type']]=($pendingFeedbackCounts[$item['task_type']]??0)+1;} ksort($pendingFeedbackCounts);
            $summary['pending_feedback']=count($pendingFeedback);
            $breakStmt=$conn->prepare("SELECT COALESCE(SUM(TIMESTAMPDIFF(MINUTE,break_in_time,CASE WHEN break_out_time IS NOT NULL THEN break_out_time WHEN status='break' AND created_date=CURDATE() THEN NOW() ELSE break_in_time END)),0) FROM user_sessions WHERE user_id=? AND created_date=?"); $breakStmt->execute([$userId,$date]);
            $sent = null;
            $deliveryAvailable = true;
            try {
                $delivery = $conn->prepare('SELECT status, sent_at FROM technical_expert_daily_report_deliveries WHERE user_id = ? AND report_date = ? LIMIT 1');
                $delivery->execute([$userId, $date]);
                $sent = $delivery->fetch(PDO::FETCH_ASSOC) ?: null;
                if (isset($sent['sent_at'])) $sent['sent_at']=TaskTiming::eastern($sent['sent_at']);
            } catch (PDOException $error) {
                if ((string)$error->getCode() !== '42S02') {
                    throw $error;
                }
                $deliveryAvailable = false;
            }
            $userStmt=$conn->prepare('SELECT name,email FROM users WHERE id=?'); $userStmt->execute([$userId]); $expert=$userStmt->fetch(PDO::FETCH_ASSOC);
            echo json_encode(['success'=>true,'data'=>['report_date'=>$date,'expert'=>$expert,'summary'=>$summary,'task_types'=>$types,'tasks'=>$tasks,'break_minutes'=>(int)$breakStmt->fetchColumn(),'success_ratio'=>['eligible'=>$eligible,'successful'=>$successful,'other'=>$eligible-$successful,'percentage'=>$eligible?round($successful/$eligible*100):null],'pending_feedback'=>$pendingFeedback,'pending_feedback_counts'=>$pendingFeedbackCounts,'positive_feedback'=>array_slice($positive,0,3),'negative_feedback'=>array_slice($negative,0,3),'delivery'=>$sent,'delivery_available'=>$deliveryAvailable]]);
        } catch (InvalidArgumentException $error) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => $error->getMessage()]);
        } catch (Throwable $error) {
            LoggerService::logError('Daily work report failed', ['user_id' => $userId, 'error' => $error->getMessage()]);
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Unable to load the daily work report. Please try again.']);
        }
    }
    public function index($authUser): void {
        try {
            $db = new Database();
            $conn = $db->connect();

            $expertUserId = is_array($authUser) ? (int)($authUser['id'] ?? 0) : (int)($authUser->id ?? 0);
            if ($expertUserId <= 0) {
                http_response_code(401);
                echo json_encode(['success' => false, 'message' => 'Unauthorized']);
                return;
            }



            $page = max(1, (int)($_GET['page'] ?? 1));
            $limit = max(1, min(500, (int)($_GET['limit'] ?? 20)));
            $offset = ($page - 1) * $limit;
            $candidateName = trim((string)($_GET['candidate_name'] ?? ''));
            $taskType = trim((string)($_GET['task_type'] ?? ''));
            $statusName = trim((string)($_GET['status_name'] ?? ''));
            $dateFrom = trim((string)($_GET['date_from'] ?? ''));
            $dateTo = trim((string)($_GET['date_to'] ?? ''));
            $search = trim((string)($_GET['search'] ?? ''));
            $feedbackStatus = strtolower(trim((string)($_GET['feedback_status'] ?? '')));
            $feedbackGroup = strtolower(trim((string)($_GET['feedback_group'] ?? '')));

            $where = ["ta.user_id = ?"];
            $params = [$expertUserId];
            if ($candidateName !== '') { $where[] = "LOWER(COALESCE(c.name, '')) = LOWER(?)"; $params[] = $candidateName; }
            if ($taskType !== '') { $where[] = "LOWER(COALESCE(tt.name, '')) = LOWER(?)"; $params[] = $taskType; }
            if ($statusName !== '') { $where[] = "LOWER(COALESCE(ts.name, '')) = LOWER(?)"; $params[] = $statusName; }
            $zone=new DateTimeZone(TaskTiming::ZONE);
            $boundary=static fn($value)=>gmdate('Y-m-d H:i:s',(new DateTimeImmutable($value,$zone))->getTimestamp());
            foreach ([[$dateFrom,'>='],[$dateTo,'<']] as [$day,$operator]) {
                if (!$day) continue;
                $day=(new DateTimeImmutable($day,$zone))->modify($operator==='<'?'+1 day':'+0 days')->format('Y-m-d');
                $where[]="((tf.id IS NULL AND t.due_date $operator ?) OR (tf.id IS NOT NULL AND tf.created_at $operator ?))";
                array_push($params,$day,$boundary($day));
            }
            if ($search !== '') {
                $where[] = "(LOWER(COALESCE(c.name, '')) LIKE LOWER(?) OR LOWER(COALESCE(tt.name, '')) LIKE LOWER(?) OR LOWER(COALESCE(ex.name, '')) LIKE LOWER(?) OR CAST(t.id AS CHAR) LIKE ?)";
                $term = '%' . $search . '%';
                array_push($params, $term, $term, $term, $term);
            }
            $eligibleSql = FeedbackEligibility::sql('tt.name', 'ts.name');
            if ($feedbackStatus === 'pending') { $where[] = "({$eligibleSql}) AND tf.id IS NULL"; }
            if ($feedbackStatus === 'submitted') { $where[] = 'tf.id IS NOT NULL'; }
            $week=$boundary('monday this week midnight');
            $month=$boundary('first day of this month midnight');
            $next=$boundary('first day of next month midnight');
            $nextWeek=$boundary('monday next week midnight');
            if ($feedbackGroup === 'pending') {
                $where[] = "({$eligibleSql}) AND tf.id IS NULL";
            } elseif ($feedbackGroup === 'week') {
                $where[] = "tf.created_at >= '$week' AND tf.created_at < '$nextWeek'";
            } elseif ($feedbackGroup === 'month') {
                $where[] = "tf.created_at >= '$month' AND tf.created_at < '$next' AND tf.created_at < '$week'";
            } elseif ($feedbackGroup === 'earlier') {
                $where[] = "tf.created_at < '$month' AND tf.created_at < '$week'";
            }
            $whereClause = implode(' AND ', $where);

            $baseFrom = "
                FROM tasks t
                LEFT JOIN task_assignments ta ON ta.id = (
                    SELECT ta2.id FROM task_assignments ta2
                    WHERE ta2.task_id = t.id
                      ORDER BY ta2.is_active DESC,ta2.id DESC LIMIT 1
                )
                LEFT JOIN users ex ON ex.id = ta.user_id
                LEFT JOIN candidates c ON c.id = t.candidate_id
                LEFT JOIN task_status_master ts ON ts.id = t.status_id
                LEFT JOIN task_types tt ON tt.id = t.task_type_id
                LEFT JOIN task_feedback tf ON tf.task_id = t.id
                WHERE {$whereClause}
            ";

            $countStmt = $conn->prepare("SELECT COUNT(DISTINCT t.id) {$baseFrom}");
            $countStmt->execute($params);
            $total = (int)$countStmt->fetchColumn();
            $pages = max(1, (int)ceil($total / $limit));
            $limitClause = $feedbackGroup === 'pending' ? '' : "LIMIT {$limit} OFFSET {$offset}";

            $times = TaskTiming::reportFields($conn);
            $listSql = "
                SELECT
                    t.id AS task_id,
                    DATE(t.due_date) AS task_date,
                    COALESCE(c.name, '') AS candidate_name,
                    COALESCE(ex.name, '') AS expert_name,
                    COALESCE(tt.name, '') AS task_type,
                    COALESCE(ts.name, '') AS status_name,
                    COALESCE(t.start_time, '') AS start_time,
                    COALESCE(t.end_time, '') AS end_time,
                    {$times['duration']} AS duration,
                    {$times['scheduled']} scheduled_start_utc,{$times['deadline']} scheduled_end_utc,
                    CASE
                        WHEN tf.id IS NOT NULL THEN 'Submitted'
                        WHEN {$eligibleSql} THEN 'Pending'
                        ELSE 'Not Available'
                    END AS feedback_status,
                    DATE_FORMAT(tf.created_at, '%Y-%m-%d %H:%i') AS feedback_submitted_at,
                    t.created_at,
                    tf.id AS feedback_id
                {$baseFrom}
                ORDER BY COALESCE(tf.created_at, t.due_date) DESC, t.created_at DESC
                {$limitClause}
            ";
            $stmt = $conn->prepare($listSql);
            $stmt->execute($params);
            $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($items as &$item) {
                foreach (['scheduled_start_utc','scheduled_end_utc','feedback_submitted_at','created_at'] as $field) {
                    $item[$field]=TaskTiming::eastern($item[$field]);
                }
            }
            unset($item);

            $badgeStmt = $conn->prepare("SELECT COALESCE(tt.name,'Unknown') AS task_type, COUNT(*) AS total {$baseFrom} GROUP BY COALESCE(tt.name,'Unknown') ORDER BY task_type ASC");
            $badgeStmt->execute($params);
            $badges = $badgeStmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode(['success' => true, 'data' => ['items' => $items, 'task_type_counts' => $badges, 'pagination' => ['current_page' => $page, 'total_pages' => $pages, 'total_records' => $total, 'per_page' => $limit]]]);
        } catch (Throwable $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
    }
}
