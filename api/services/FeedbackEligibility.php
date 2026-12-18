<?php

class FeedbackEligibility {
    private const REQUIRED_TYPES = [
        'interview support', 'interview support - google doc', 'otter support',
        'jdc', 'ruc', 'resume + ruc', 'tac', 'mock',
        'free counselling', 'free counseling', 'free counseling call',
        'training', 'training session',
    ];

    public static function templateKey(string $taskType, ?int $taskTypeId = null): string {
        $renames = require dirname(__DIR__) . '/config/task_type_renames.php';
        if (isset($renames[$taskTypeId])) {
            return $renames[$taskTypeId][2];
        }

        $normalized = self::normalize($taskType);
        foreach ($renames as [$oldName, $newName, $template]) {
            if (in_array($normalized, [self::normalize($oldName), self::normalize($newName)], true)) {
                return $template;
            }
        }
        return $normalized;
    }

    public static function isEligible(string $taskType, string $status, ?int $taskTypeId = null): bool {
        return strtolower(trim($status)) === 'completed'
            && in_array(self::templateKey($taskType, $taskTypeId), self::REQUIRED_TYPES, true);
    }

    public static function sql(string $taskTypeExpression = 'tt.name', string $statusExpression = 'ts.name', string $taskTypeIdExpression = 'tt.id'): string {
        $keys = array_keys(require dirname(__DIR__) . '/config/feedback.php');
        $types = implode(', ', array_map(static fn ($key) => "'" . str_replace("'", "''", $key) . "'", $keys));
        return "LOWER(TRIM({$statusExpression})) = 'completed' AND EXISTS (
            SELECT 1 FROM task_type_feedback_templates fmt
            WHERE fmt.task_type_id = {$taskTypeIdExpression} AND fmt.template_key IN ({$types})
        )";
    }

    private static function normalize(string $value): string {
        return strtolower(trim(preg_replace('/\s+/', ' ', $value) ?? $value));
    }
}
