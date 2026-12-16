<?php
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../services/TaskTiming.php';
require_once __DIR__ . '/../config/database.php';
$options = getopt('', ['apply','schedule-zone:','actual-zone:','assignment-zone:','backup:','zones:']);
$apply = isset($options['apply']);
$zones = isset($options['zones']) ? json_decode(file_get_contents($options['zones']),true,512,JSON_THROW_ON_ERROR) : [];
if (!is_array($zones)) throw new InvalidArgumentException('Expected per-record zone map');
$db = (new Database())->connect();
$db->exec("SET time_zone='+00:00'");
$zone = $options['schedule-zone'] ?? 'Asia/Kolkata';
$actualZone = $options['actual-zone'] ?? null;
$assignedZone = $options['assignment-zone'] ?? null;
foreach (array_filter([$zone,$actualZone,$assignedZone]) as $z) new DateTimeZone($z);
if ($apply) {
    $backup = $options['backup'] ?? '';
    if (!is_file($backup) || !filesize($backup) || !isset($options['schedule-zone'])) {
        throw new RuntimeException('Provide --backup=/path/to/verified-backup and --schedule-zone=IANA_ZONE');
    }
    foreach (explode(';',file_get_contents(__DIR__.'/task_timing.sql')) as $sql) {
        if (preg_match('/ALTER TABLE (\w+)\s+(.+)/s',trim($sql),$match)) {
            $table=$match[1];
            $existing=$db->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);
            $add=[];
            foreach (explode(',', $match[2]) as $clause) {
                if (!preg_match('/ADD COLUMN IF NOT EXISTS (\w+)/',$clause,$col)) throw new RuntimeException('Invalid DDL');
                if (!in_array($col[1],$existing,true)) $add[]=str_replace('IF NOT EXISTS ','',$clause);
            }
            if ($add) $db->exec("ALTER TABLE `$table` ".implode(',', $add));
        } elseif (trim($sql)) $db->exec($sql);
    }
}
$stats = ['tasks'=>0,'schedule_review'=>0,'unverified_actual'=>0,'missing_end'=>0,'duration_mismatch'=>0,'assignment_review'=>0];
$db->beginTransaction();
try {
    if ($apply) {
        $save = $db->prepare("UPDATE tasks SET due_date=?,start_time=?,end_time=?,scheduled_start_utc=?,scheduled_end_utc=?,task_start_time=?,task_end_time=?,clock_verified=?,timing_version=1,actual_start_et=?,actual_end_et=? WHERE id=?");
        $snapshot = $db->prepare("INSERT INTO task_timing_history(task_id,event_type,recorded_utc,metadata) VALUES(?,'Original',UTC_TIMESTAMP(),?)");
    }
    $versioned=(bool)$db->query("SHOW COLUMNS FROM tasks LIKE 'timing_version'")->fetchColumn();
    $scope=$versioned ? ' WHERE t.timing_version=0'.($actualZone || !empty($zones['actual']) ? ' OR t.clock_verified=0' : '') : '';
    foreach ($db->query("SELECT t.id,t.due_date,t.start_time,t.end_time,t.task_start_time,t.task_end_time,t.duration,s.name status" .
        ($versioned ? ',t.timing_version' : '') . " FROM tasks t LEFT JOIN task_status_master s ON s.id=t.status_id" .
        $scope.($apply ? ' FOR UPDATE' : '')) as $r) {
        $stats['tasks']++;
        $day=$r['due_date']; $from=$r['start_time']; $to=$r['end_time'];
        $a=$r['task_start_time']; $b=$r['task_end_time'];
        $verified=!$a && !$b;
        if (!$b && strtolower((string)$r['status'])==='completed') $stats['missing_end']++;
        if ($a && $b && intdiv(TaskTiming::seconds($a,$b) ?? -60,60)!==(int)$r['duration']) $stats['duration_mismatch']++;
        $source=$zones['actual'][$r['id']] ?? $actualZone;
        if (!$verified && $source) {
            try {
                $convert=static function($value) use ($source) {
                    if (!$value) return null;
                    [$date,$time]=explode(' ', $value);
                    return gmdate('Y-m-d H:i:s',TaskTiming::instant($date,$time,$source)->getTimestamp());
                };
                [$a,$b]=[$convert($a),$convert($b)];
                $verified=true;
            } catch (InvalidArgumentException $e) { $verified=false; }
        }
        if (!$verified) $stats['unverified_actual']++;
        if (!empty($r['timing_version'])) {
            // A reviewed retry must never shift a schedule that was already migrated.
            if ($apply && $verified) {
                $stamp=static fn($value)=>$value ? (new DateTimeImmutable($value,new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(TaskTiming::ZONE))->format('Y-m-d H:i:sP') : null;
                $db->prepare('UPDATE tasks SET task_start_time=?,task_end_time=?,actual_start_et=?,actual_end_et=?,clock_verified=1 WHERE id=?')
                    ->execute([$a,$b,$stamp($a),$stamp($b),$r['id']]);
            }
            continue;
        }
        $start=$end=null;
        try {
            if (!$day || !$from) throw new InvalidArgumentException();
            $scheduleZone=$zones['schedule'][$r['id']] ?? $zone;
            $at=TaskTiming::instant($day,$from,$scheduleZone);
            $finish=null;
            if ($to) {
                $next=$to<$from ? $at->modify('+1 day')->format('Y-m-d') : $day;
                $finish=TaskTiming::instant($next,$to,$scheduleZone);
            }
            $start=gmdate('Y-m-d H:i:s',$at->getTimestamp());
            $end=$finish ? gmdate('Y-m-d H:i:s',$finish->getTimestamp()) : null;
            $et=new DateTimeZone(TaskTiming::ZONE);
            $day=$at->setTimezone($et)->format('Y-m-d');
            $from=$at->setTimezone($et)->format('H:i:s');
            $to=$finish?->setTimezone($et)->format('H:i:s');
        } catch (InvalidArgumentException $e) {
            if ($from || $to) {
                $stats['schedule_review']++;
                if ($apply) throw new RuntimeException('Review invalid schedule on task '.$r['id']);
            }
        }
        if ($apply) {
            $snapshot->execute([$r['id'],json_encode(array_filter($r,'is_string',ARRAY_FILTER_USE_KEY),JSON_THROW_ON_ERROR)]);
            $stamp=static fn($value)=>$value && $verified ? (new DateTimeImmutable($value,new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(TaskTiming::ZONE))->format('Y-m-d H:i:sP') : null;
            $save->execute([$day,$from,$to,$start,$end,$a,$b,(int)$verified,$stamp($a),$stamp($b),$r['id']]);
        }
    }
    foreach ($db->query("SELECT id,assigned_at FROM task_assignments".($versioned?' WHERE assigned_utc IS NULL':'').($apply?' FOR UPDATE':'')) as $row) {
        $origin=$zones['assignment'][$row['id']] ?? $assignedZone;
        if (!$origin || !$row['assigned_at']) { $stats['assignment_review']++; continue; }
        try {
            [$day,$time]=explode(' ',$row['assigned_at']);
            $utc=gmdate('Y-m-d H:i:s',TaskTiming::instant($day,$time,$origin)->getTimestamp());
            $et=(new DateTimeImmutable($utc,new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(TaskTiming::ZONE))->format('Y-m-d H:i:sP');
            if ($apply) $db->prepare('UPDATE task_assignments SET assigned_utc=?,assigned_et=? WHERE id=?')->execute([$utc,$et,$row['id']]);
        } catch (InvalidArgumentException $e) { $stats['assignment_review']++; }
    }
    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    throw $e;
}
if ($apply) {
    foreach (explode("\n--\n",file_get_contents(__DIR__.'/task_events.sql')) as $sql) {
        preg_match('/CREATE TRIGGER (\w+)/',$sql,$match);
        $db->exec("DROP TRIGGER IF EXISTS ".$match[1]);
        $db->exec($sql);
    }
}
echo ($apply?'Applied':'Dry run').' '.json_encode($stats).PHP_EOL;
