<?php
final class ReportWindow
{
    public static function dates(?DateTimeImmutable $now = null): array
    {
        $zone = new DateTimeZone('America/New_York');
        $today = ($now ?? new DateTimeImmutable())->setTimezone($zone);
        $month = $today->modify('first day of this month')->modify('-3 months');
        $day = min((int)$today->format('j'), (int)$month->format('t'));
        return [$month->format('Y-m-').sprintf('%02d', $day), $today->format('Y-m-d')];
    }

    // Queries use the same task and status aliases. Keep open work regardless of age.
    public const OPEN = "LOWER(REPLACE(COALESCE(ts.name,'pending'),'_',' ')) IN ('pending','assigned','active','in progress','running')";
    public const DATE = "COALESCE(t.due_date,DATE(t.task_end_time),DATE(t.created_at))";
    public const RECENT = '(' . self::OPEN . ' OR ' . self::DATE . ' BETWEEN ? AND ?)';
}
