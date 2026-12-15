<?php

final class TaskDuration
{
    // The creation form stores planned minutes in duration until the task ends.
    public static function actualMinutesSql(string $statusAlias): string
    {
        return "CASE
                WHEN t.task_start_time IS NOT NULL AND t.task_end_time IS NOT NULL
                    THEN GREATEST(TIMESTAMPDIFF(MINUTE, t.task_start_time, t.task_end_time), 0)
                WHEN LOWER(REPLACE({$statusAlias}.name, '_', ' ')) = 'in progress' AND t.task_start_time IS NOT NULL
                    THEN GREATEST(TIMESTAMPDIFF(MINUTE, t.task_start_time, COALESCE(CONVERT_TZ(UTC_TIMESTAMP(), 'UTC', 'Asia/Kolkata'), NOW())), 0)
                WHEN LOWER({$statusAlias}.name) = 'completed' THEN t.duration
                ELSE NULL
            END";
    }
}
