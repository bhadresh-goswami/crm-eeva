<?php

final class TaskDuration
{
    // Count only measured intervals with a known source timezone.
    public static function actualMinutesSql(string $statusAlias): string
    {
        return "CASE
                WHEN t.clock_verified=0 OR t.task_end_time < t.task_start_time THEN NULL
                WHEN t.task_start_time IS NOT NULL AND t.task_end_time IS NOT NULL
                    THEN GREATEST(TIMESTAMPDIFF(MINUTE, t.task_start_time, t.task_end_time), 0)
                WHEN LOWER(REPLACE({$statusAlias}.name, '_', ' ')) = 'in progress' AND t.task_start_time IS NOT NULL
                    THEN GREATEST(TIMESTAMPDIFF(MINUTE, t.task_start_time, UTC_TIMESTAMP()), 0)
                ELSE NULL
            END";
    }
}
