<?php
require_once __DIR__.'/TaskTiming.php';

final class TimingCorrection
{
    public function __construct(private PDO $db) {}

    private function snapshot(int $id): array
    {
        $stmt=$this->db->prepare("SELECT t.id,s.name status,t.clock_verified,t.duration,
            t.scheduled_start_utc,t.scheduled_end_utc,t.task_start_time,t.task_end_time,
            a.id assignment_id,a.user_id,a.assigned_at,a.assigned_utc
            FROM tasks t LEFT JOIN task_status_master s ON s.id=t.status_id
            LEFT JOIN task_assignments a ON a.id=(SELECT id FROM task_assignments
                WHERE task_id=t.id ORDER BY is_active DESC,id DESC LIMIT 1)
            WHERE t.id=? FOR UPDATE");
        $stmt->execute([$id]);
        $row=$stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new InvalidArgumentException('Unknown task.');
        return $row;
    }

    private static function stamp(string $utc): string
    {
        return (new DateTimeImmutable($utc,new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone(TaskTiming::ZONE))->format('Y-m-d H:i:sP');
    }

    private static function parse(string $value): string
    {
        if (!preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2}(?::\d{2})?)$/D',$value,$m)) {
            throw new InvalidArgumentException('Enter the full Eastern date and time.');
        }
        return gmdate('Y-m-d H:i:s',TaskTiming::instant($m[1],$m[2])->getTimestamp());
    }

    public function run(int $actor, array $input): array
    {
        if ($actor<=0) throw new InvalidArgumentException('Missing administrator.');
        $action=$input['action']??'';
        $id=(int)($input['task']??0);
        $this->db->beginTransaction();
        try {
            $before=$this->snapshot($id);
            $version=hash('sha256',json_encode($before,JSON_THROW_ON_ERROR));
            if ($action==='read') {
                $this->db->commit();
                return ['record'=>$before,'version'=>$version];
            }
            if (!hash_equals($version,(string)($input['version']??''))) {
                throw new InvalidArgumentException('Task changed. Close and reopen the editor.');
            }
            $changes=$input['changes']??[];
            $reason=trim((string)($input['reason']??''));
            if (!$changes || !is_array($changes) || !$reason || strlen($reason)>1000) {
                throw new InvalidArgumentException('Select a correction and enter a reason.');
            }
            $after=$before;
            $pairs=['scheduled_start_utc','scheduled_end_utc','task_start_time','task_end_time','assigned_utc'];
            foreach ($changes as $key=>$value) {
                if (!in_array($key,$pairs,true) || !is_string($value)) throw new InvalidArgumentException('Invalid field.');
                $after[$key]=self::parse($value);
            }
            $schedule=isset($changes['scheduled_start_utc']) || isset($changes['scheduled_end_utc']);
            $actual=isset($changes['task_start_time']) || isset($changes['task_end_time']);
            $assigned=isset($changes['assigned_utc']);
            if ($assigned && !$before['assignment_id']) throw new InvalidArgumentException('No assignment exists.');
            if ($schedule) {
                $planned=TaskTiming::seconds($after['scheduled_start_utc'],$after['scheduled_end_utc']);
                if (!isset($changes['scheduled_start_utc'],$changes['scheduled_end_utc']) || !$planned || $planned>=86400) {
                    throw new InvalidArgumentException('Enter both schedule times in order, under 24 hours apart.');
                }
            }
            if ($actual) {
                if (in_array(strtolower($before['status']),['pending','assigned','in progress','active','in_progress'],true)) {
                    throw new InvalidArgumentException('Finish the task before correcting actual times.');
                }
                $seconds=TaskTiming::seconds($after['task_start_time'],$after['task_end_time']);
                if (!isset($changes['task_start_time'],$changes['task_end_time']) || $seconds===null || strtotime($after['task_end_time'].' UTC')>time()) {
                    throw new InvalidArgumentException('Enter both actual times in order, ending no later than now.');
                }
                $after['clock_verified']=1;
                $after['duration']=intdiv($seconds,60);
            }
            $digest=hash('sha256',json_encode([$version,$actor,$changes,$reason],JSON_THROW_ON_ERROR));
            if ($action==='preview') {
                $this->db->commit();
                return ['token'=>$digest,'timing'=>TaskTiming::describe($after,gmdate('Y-m-d H:i:s')),
                    'assigned'=>TaskTiming::eastern($after['assigned_utc'])];
            }
            if ($action!=='save' || !hash_equals($digest,(string)($input['token']??''))) {
                throw new InvalidArgumentException('Preview the current changes first.');
            }
            if ($schedule) {
                $start=self::stamp($after['scheduled_start_utc']);
                $finish=self::stamp($after['scheduled_end_utc']);
                $this->db->prepare('UPDATE tasks SET due_date=?,start_time=?,end_time=?,scheduled_start_utc=?,scheduled_end_utc=? WHERE id=?')
                    ->execute([substr($start,0,10),substr($start,11,8),substr($finish,11,8),$after['scheduled_start_utc'],$after['scheduled_end_utc'],$id]);
            }
            if ($actual) {
                $start=$after['task_start_time'];
                $end=$after['task_end_time'];
                // Historical endpoints can have different offsets from today's connection.
                $this->db->exec('SET @crm_saved_offset=@crm_et_offset');
                $this->db->exec('SET @crm_et_offset=NULL');
                try {
                    $this->db->prepare('UPDATE tasks SET task_start_time=?,task_end_time=?,actual_start_et=?,actual_end_et=?,clock_verified=1,duration=? WHERE id=?')
                        ->execute([$start,$end,self::stamp($start),self::stamp($end),$after['duration'],$id]);
                } finally {
                    $this->db->exec('SET @crm_et_offset=@crm_saved_offset');
                }
            }
            if ($assigned) {
                $this->db->prepare('UPDATE task_assignments SET assigned_utc=?,assigned_et=?,assigned_at=? WHERE id=?')
                    ->execute([$after['assigned_utc'],self::stamp($after['assigned_utc']),$after['assigned_utc'],$before['assignment_id']]);
            }
            $metadata=json_encode(['reason'=>$reason,'before'=>$before,'after'=>$this->snapshot($id)],JSON_THROW_ON_ERROR);
            $this->db->prepare("INSERT INTO task_timing_history(task_id,assignment_id,actor_id,event_type,recorded_utc,metadata)
                VALUES(?,?,?,'Timing corrected',UTC_TIMESTAMP(),?)")->execute([$id,$before['assignment_id'],$actor,$metadata]);
            $this->db->commit();
            return ['saved'=>true];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }
}
