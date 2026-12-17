<?php
require_once __DIR__.'/../services/TaskTiming.php';

final class TimingReportController
{
    public function index(): void
    {
        $db = (new Database())->connect();
        // Before migration only expose the basic report, with no correction controls.
        if (!$db->query("SHOW COLUMNS FROM tasks LIKE 'timing_version'")->fetchColumn()) {
            $rows=$db->query("SELECT t.id,t.title,t.duration,t.due_date,t.task_start_time,t.task_end_time,creator.name assigned_by,s.name status,tt.name task_type,
                c.name candidate_name,cl.company_name,u.name assigned_to_name
                FROM tasks t LEFT JOIN task_status_master s ON s.id=t.status_id
                LEFT JOIN task_types tt ON tt.id=t.task_type_id LEFT JOIN candidates c ON c.id=t.candidate_id
                LEFT JOIN clients cl ON cl.id=t.client_id LEFT JOIN task_assignments a ON a.id=(
                    SELECT x.id FROM task_assignments x WHERE x.task_id=t.id ORDER BY x.is_active DESC,x.id DESC LIMIT 1)
                LEFT JOIN users creator ON creator.id=a.assigned_by LEFT JOIN users u ON u.id=a.user_id ORDER BY t.id DESC")->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode(['success'=>true,'timing_version'=>0,'data'=>$rows],JSON_THROW_ON_ERROR);
            return;
        }
        $where = [];
        $params = [];
        foreach (['from'=>'t.due_date >= ?', 'to'=>'t.due_date <= ?', 'task'=>'t.id = ?'] as $key=>$condition) {
            if (!empty($_GET[$key])) {
                $where[] = $condition;
                $params[] = $_GET[$key];
            }
        }
        $filter = $where ? 'WHERE '.implode(' AND ', $where) : '';
        $stmt = $db->prepare("SELECT t.id,t.title,t.due_date,t.start_time,t.end_time,t.timing_version,t.scheduled_start_utc,t.scheduled_end_utc,
            t.task_start_time,t.task_end_time,t.clock_verified,t.duration,t.completion_source,
            s.name status,tt.name task_type,c.name candidate,cl.company_name company,
            ta.assigned_at,ta.assigned_utc,ta.assigned_by,ta.user_id,ta.id assignment_id,
            expert.name expert,creator.name coordinator,finisher.name completed_by,
            (SELECT AVG((f.communication+f.technical+f.confidence+f.project_explanation)/4)
                FROM task_feedback f WHERE f.task_id=t.id) score
            FROM tasks t LEFT JOIN task_status_master s ON s.id=t.status_id
            LEFT JOIN task_types tt ON tt.id=t.task_type_id LEFT JOIN candidates c ON c.id=t.candidate_id
            LEFT JOIN clients cl ON cl.id=COALESCE(t.client_id,c.client_id)
            LEFT JOIN task_assignments ta ON ta.id=(SELECT a.id FROM task_assignments a
                WHERE a.task_id=t.id ORDER BY a.is_active DESC,a.id DESC LIMIT 1)
            LEFT JOIN users expert ON expert.id=ta.user_id LEFT JOIN users creator ON creator.id=ta.assigned_by
            LEFT JOIN users finisher ON finisher.id=t.completed_by
            $filter ORDER BY t.due_date DESC,t.id DESC");
        $stmt->execute($params);
        $rows=[];
        $now=gmdate('Y-m-d H:i:s');
        foreach ($stmt as $r) {
            [$r['scheduled_start_utc'],$r['scheduled_end_utc'],$estimated]=TaskTiming::displaySchedule($r);
            $item=TaskTiming::describe($r,$now);
            $item['estimated_schedule']=$estimated;
            if ($estimated) $item['late_start']=$item['late_end']=null;
            foreach (['id','title','due_date','task_type','status','company','candidate','expert','coordinator','completed_by','completion_source','score'] as $key) {
                $item[$key]=$r[$key];
            }
            $item['assigned_at']=TaskTiming::eastern($r['assigned_utc']) ?? ($r['assigned_at'] ? TaskTiming::eastern($r['assigned_at']).' (estimated)' : ($r['assignment_id']?'Time missing':'Unassigned'));
            if (!$r['clock_verified']) {
                $item['unverified_seconds']=TaskTiming::seconds($r['task_start_time'],$r['task_end_time']);
                $item['stored_minutes']=$r['duration'];
                $item['zone_unknown']=true;
                foreach (['task_start_time'=>'actual_start','task_end_time'=>'actual_end'] as $key=>$target) {
                    if ($r[$key]) $item[$target]=TaskTiming::eastern($r[$key]).' (estimated)';
                }
                if (strtolower($r['status'] ?? '')==='completed' && isset($item['unverified_seconds'],$r['duration'])
                    && intdiv($item['unverified_seconds'],60)===(int)$r['duration']) {
                    $item['estimated_seconds']=$item['unverified_seconds'];
                }
                $item['start_missing']=!$r['task_start_time'];
                $item['end_missing']=!$r['task_end_time'];
                if (isset($item['unverified_seconds'],$r['duration'])) {
                    $item['clock_mismatch']=intdiv($item['unverified_seconds'],60)!==(int)$r['duration'];
                }
            }
            if (!empty($_GET['task'])) $item['history']=$this->history($db,(int)$r['id']);
            $rows[]=$item;
        }
        echo json_encode(['success'=>true,'timing_version'=>1,'data'=>$rows],JSON_THROW_ON_ERROR);
    }

    private function history(PDO $db,int $id): array
    {
        $query=$db->prepare("SELECT h.event_type,h.recorded_utc,h.metadata,u.name actor,expert.name expert
            FROM task_timing_history h LEFT JOIN users u ON u.id=h.actor_id
            LEFT JOIN task_assignments a ON a.id=h.assignment_id LEFT JOIN users expert ON expert.id=a.user_id
            WHERE h.task_id=? AND h.event_type <> 'Original' ORDER BY h.id");
        $query->execute([$id]);
        $events=[];
        foreach ($query as $event) {
            $data=json_decode($event['metadata'],true);
            $events[]=['event'=>$event['event_type'],'at'=>TaskTiming::eastern($event['recorded_utc']),
                'actor'=>$event['actor'],'expert'=>$event['expert'],'reason'=>$data['reason']??null,
                'schedule'=>isset($data['date']) ? trim($data['date'].' '.($data['start']??'').' – '.($data['end']??'')).' ET' : null];
        }
        $legacy=$db->prepare("SELECT a.assigned_at,a.assigned_utc,e.name expert,u.name actor FROM task_assignments a
            LEFT JOIN users e ON e.id=a.user_id LEFT JOIN users u ON u.id=a.assigned_by
            WHERE a.task_id=? AND NOT EXISTS(SELECT 1 FROM task_timing_history h WHERE h.assignment_id=a.id AND h.event_type='Assigned') ORDER BY a.id");
        $legacy->execute([$id]);
        $prior=[];
        foreach ($legacy as $row) $prior[]=['event'=>'Assigned','at'=>TaskTiming::eastern($row['assigned_utc']) ?? ($row['assigned_at'] ? TaskTiming::eastern($row['assigned_at']).' (estimated)' : 'Time missing'),'expert'=>$row['expert'],'actor'=>$row['actor']];
        return array_merge($prior,$events);
    }
}
