<?php
require_once __DIR__.'/../services/TaskTiming.php';

function checkTiming($actual, $expected): void {
    if ($actual !== $expected) {
        throw new RuntimeException(json_encode(['expected'=>$expected,'actual'=>$actual]));
    }
}

date_default_timezone_set('Asia/Kolkata');
[, ,$clock,$a,$b]=TaskTiming::schedule('2026-03-08','01:30',60);
checkTiming($clock,'03:30:00');
checkTiming(TaskTiming::seconds($a,$b),3600);
checkTiming(TaskTiming::eastern($a),'2026-03-08 01:30:00 AM EST');
checkTiming(TaskTiming::eastern($b),'2026-03-08 03:30:00 AM EDT');
[, ,$clock,$a,$b]=TaskTiming::schedule('2026-11-01','00:30',120);
checkTiming($clock,'01:30:00');
checkTiming(TaskTiming::eastern($b),'2026-11-01 01:30:00 AM EST');
checkTiming(TaskTiming::seconds($a,$b),7200);
foreach ([['2026-03-08','02:30'],['2026-11-01','01:30'],['2026-02-30','14:45']] as [$day,$time]) {
    try {
        TaskTiming::instant($day,$time);
        throw new RuntimeException('Invalid time was silently accepted');
    } catch (InvalidArgumentException $expected) {}
}
[$day,$clock]=TaskTiming::schedule('2026-12-15','02:30',60,'Asia/Kolkata');
checkTiming([$day,$clock],['2026-12-14','16:00:00']);
$row=['status'=>'Completed','clock_verified'=>1,'scheduled_start_utc'=>'2026-12-16 04:45:00',
    'scheduled_end_utc'=>'2026-12-16 05:45:00','task_start_time'=>'2026-12-16 04:50:00',
    'task_end_time'=>'2026-12-16 06:05:25','duration'=>75];
$now='2026-12-16 06:10:00';
$result=TaskTiming::describe($row,$now);
checkTiming($result['quality'],'Matches');
checkTiming($result['actual_seconds'],4525);
checkTiming($result['extra_seconds'],925);
checkTiming($result['late_end'],1225);
checkTiming($result['late_start'],300);
$row['duration']=60;
checkTiming(TaskTiming::describe($row,$now)['quality'],'Duration mismatch');
$row['clock_verified']=0;
checkTiming(TaskTiming::describe($row,$now)['actual_seconds'],null);
$row['clock_verified']=1;
$row['task_end_time']=null;
checkTiming(TaskTiming::describe($row,$now)['quality'],'Missing end');
$row['status']='In Progress';
checkTiming(TaskTiming::describe($row,$now)['actual_seconds'],4800);
$row['status']='Completed';
$row['task_end_time']='2026-12-16 04:00:00';
$row['clock_verified']=0;
checkTiming(TaskTiming::describe($row,$now)['quality'],'End before start');
checkTiming(TaskTiming::describe($row,$now)['actual_seconds'],null);
echo "Task timing tests passed\n";
checkTiming(TaskTiming::legacyDeadline('2026-12-16','09:00','09:45',''),null);
checkTiming(TaskTiming::legacyDeadline('2026-12-16','23:45','00:30','America/New_York'),strtotime('2026-12-17 05:30 UTC'));
checkTiming(TaskTiming::legacyDeadline('2026-12-16','23:45','00:30','Asia/Kolkata'),strtotime('2026-12-16 19:00 UTC'));
checkTiming(TaskTiming::legacyDeadline('2026-11-01','00:30','01:30','America/New_York'),null);

$previousZone=getenv('CRM_LEGACY_SCHEDULE_ZONE');
putenv('CRM_LEGACY_SCHEDULE_ZONE=Asia/Kolkata');
$legacy=['due_date'=>'2026-12-16','start_time'=>'23:30:00','end_time'=>'00:15:00','timing_version'=>0];
checkTiming(TaskTiming::displaySchedule($legacy),['2026-12-16 18:00:00','2026-12-16 18:45:00',true]);
checkTiming(TaskTiming::displaySchedule(['scheduled_start_utc'=>'2026-12-16 03:00:00']+$legacy),
    ['2026-12-16 03:00:00',null,false]);
checkTiming(TaskTiming::displaySchedule(['due_date'=>null]+$legacy),[null,null,false]);
checkTiming(TaskTiming::displaySchedule(['timing_version'=>1]+$legacy),[null,null,false]);
putenv($previousZone===false?'CRM_LEGACY_SCHEDULE_ZONE':'CRM_LEGACY_SCHEDULE_ZONE='.$previousZone);
