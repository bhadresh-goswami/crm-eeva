<?php

require_once __DIR__ . '/SchemaAvailability.php';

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

    public static function sql(PDO $conn, string $taskTypeExpression = 'tt.name', string $statusExpression = 'ts.name', string $taskTypeIdExpression = 'tt.id'): string {
        $types = implode(', ', array_map(static fn (string $type): string => "'" . str_replace("'", "''", $type) . "'", self::REQUIRED_TYPES));
        $ids = implode(', ', array_keys(require dirname(__DIR__) . '/config/task_type_renames.php'));
        $mapping = SchemaAvailability::hasTable($conn, 'task_type_feedback_templates')
            ? " OR EXISTS (SELECT 1 FROM task_type_feedback_templates fm WHERE fm.task_type_id = {$taskTypeIdExpression})"
            : '';
        return "LOWER(TRIM(COALESCE({$statusExpression}, ''))) = 'completed' AND ({$taskTypeIdExpression} IN ({$ids}){$mapping} OR LOWER(TRIM(COALESCE({$taskTypeExpression}, ''))) IN ({$types}))";
    }

    private static function normalize(string $value): string {
        return strtolower(trim(preg_replace('/\s+/', ' ', $value) ?? $value));
    }
}
