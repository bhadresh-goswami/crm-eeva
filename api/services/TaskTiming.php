<?php
final class TaskTiming
{
    public const ZONE = 'America/New_York';

    public static function columns(PDO $db): array
    {
        return array_fill_keys($db->query('SHOW COLUMNS FROM tasks')->fetchAll(PDO::FETCH_COLUMN),true);
    }

    // Only verified timestamps may be presented as actual Eastern times.
    public static function reportFields(PDO $db): array
    {
        $columns = self::columns($db);
        $known = isset($columns['clock_verified'],$columns['task_start_time'],$columns['task_end_time']);
        return [
            'start'=>$known ? 'IF(t.clock_verified,t.task_start_time,NULL)' : 'NULL',
            'end'=>$known ? 'IF(t.clock_verified,t.task_end_time,NULL)' : 'NULL',
            'duration'=>$known ? 'IF(t.clock_verified AND t.task_end_time>=t.task_start_time,TIMESTAMPDIFF(MINUTE,t.task_start_time,t.task_end_time),NULL)' : 'NULL',
            'scheduled'=>isset($columns['scheduled_start_utc']) ? 't.scheduled_start_utc' : 'NULL',
            'deadline'=>isset($columns['scheduled_end_utc']) ? 't.scheduled_end_utc' : 'NULL',
        ];
    }

    // Never infer a deadline from a legacy wall clock without an explicit source zone.
    public static function legacyDeadline(string $date, string $start, string $end, string $zone): ?int
    {
        if (!$zone || !$date || !$start || !$end || $start === $end) return null;
        try {
            $at = self::instant($date,$start,$zone);
            $day = $end < $start ? $at->modify('+1 day')->format('Y-m-d') : $date;
            $until = self::instant($day,$end,$zone);
            return $until > $at ? $until->getTimestamp() : null;
        } catch (Exception $e) {
            return null;
        }
    }

    // Display only. Never persist an inferred zone or use it for reminders.
    public static function displaySchedule(array $r): array
    {
        $s=$r['scheduled_start_utc'] ?? null;
        $e=$r['scheduled_end_utc'] ?? null;
        if ($s || $e || !empty($r['timing_version']) || empty($r['due_date']) || empty($r['start_time'])) {
            return [$s,$e,false];
        }
        try {
            $date=$r['due_date'];
            $start=$r['start_time'];
            $end=$r['end_time'] ?? '';
            $zone=getenv('CRM_LEGACY_SCHEDULE_ZONE') ?: 'Asia/Kolkata';
            $at=self::instant($date,$start,$zone);
            $finish=self::legacyDeadline($date,$start,$end,$zone);
            return [gmdate('Y-m-d H:i:s',$at->getTimestamp()),$finish ? gmdate('Y-m-d H:i:s',$finish) : null,true];
        } catch (Exception $e) {
            return [null,null,false];
        }
    }

    public static function eastern(?string $utc): ?string
    {
        if (!$utc) return null;
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone(self::ZONE))->format('Y-m-d h:i:s A T');
    }

    public static function instant(string $date, string $time, string $zone = self::ZONE): DateTimeImmutable
    {
        $wall = $date . ' ' . (strlen($time) === 5 ? $time . ':00' : $time);
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $wall, new DateTimeZone($zone));
        if (!$dt || $dt->format('Y-m-d H:i:s') !== $wall) {
            throw new InvalidArgumentException("Invalid or missing local time in $zone");
        }
        foreach ([-3600, 3600] as $shift) {
            if ($dt->setTimestamp($dt->getTimestamp() + $shift)->format('Y-m-d H:i:s') === $wall) {
                throw new InvalidArgumentException("Ambiguous local time in $zone. Choose a time outside the repeated hour.");
            }
        }
        return $dt;
    }

    public static function schedule(string $date, string $start, int $minutes, string $zone = self::ZONE): array
    {
        if ($minutes < 1 || $minutes >= 1440) throw new InvalidArgumentException('Invalid planned duration');
        $at = self::instant($date, $start, $zone)->setTimezone(new DateTimeZone(self::ZONE));
        $end = $at->setTimestamp($at->getTimestamp() + 60 * $minutes);
        return [$at->format('Y-m-d'), $at->format('H:i:s'), $end->format('H:i:s'),
            gmdate('Y-m-d H:i:s', $at->getTimestamp()), gmdate('Y-m-d H:i:s', $end->getTimestamp())];
    }

    public static function seconds(?string $start, ?string $end): ?int
    {
        if (!$start || !$end) return null;
        $seconds = strtotime($end . ' UTC') - strtotime($start . ' UTC');
        return $seconds < 0 ? null : $seconds;
    }

    // All report endpoints use the same projection. Preserve zero and unknown separately.
    public static function describe(array $row, string $now): array
    {
        $running = in_array(strtolower(str_replace('_',' ', $row['status'])), ['active','in progress'], true);
        $known = (bool)$row['clock_verified'];
        $start = $known ? $row['task_start_time'] : null;
        $end = $known ? $row['task_end_time'] : null;
        $until = $end ?: ($running ? $now : null);
        $actual = self::seconds($start, $until);
        $planned = self::seconds($row['scheduled_start_utc'], $row['scheduled_end_utc']);
        $stored = $row['duration'] === null ? null : (int)$row['duration'];
        $quality = match (true) {
            !$row['task_start_time'] && strtolower($row['status'])==='completed' => 'Missing start',
            !$row['task_end_time'] && strtolower($row['status'])==='completed' => 'Missing end',
            $row['task_start_time'] && $row['task_end_time'] && $row['task_end_time'] < $row['task_start_time'] => 'End before start',
            !$known => 'Timezone unverified',
            !$start && !$end && !$running && strtolower($row['status']) !== 'completed' => 'Not started',
            !$start => 'Missing start',
            !$until => 'Missing end',
            $actual === null => 'Invalid interval',
            $running && !$end => 'Running',
            $stored === null => 'Missing duration',
            $stored !== intdiv($actual, 60) => 'Duration mismatch',
            default => 'Matches'
        };
        $late = self::seconds($row['scheduled_end_utc'], $until);
        return [
            'scheduled_start' => self::eastern($row['scheduled_start_utc']),
            'scheduled_end' => self::eastern($row['scheduled_end_utc']),
            'actual_start' => self::eastern($start), 'actual_end' => self::eastern($end),
            'planned_seconds' => $planned, 'actual_seconds' => $actual,
            'stored_minutes' => $end ? $stored : null, 'quality' => $quality,
            'extra_seconds' => isset($planned, $actual) ? max(0, $actual - $planned) : null,
            'late_start' => $start && $row['scheduled_start_utc'] ? self::seconds($row['scheduled_start_utc'], $start) ?? 0 : null,
            'late_end' => $until && $row['scheduled_end_utc'] ? $late ?? 0 : null,
            'as_of' => self::eastern($now)
        ];
    }
}
