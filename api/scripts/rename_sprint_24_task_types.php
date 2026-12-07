<?php

// Supply a PDO MySQL DSN and credentials for the intended database explicitly.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

$mode = $argv[1] ?? '--check';
$dsn = getenv('TASK_TYPE_MIGRATION_DSN');
if (!in_array($mode, ['--check', '--apply', '--rollback'], true) || $argc > 2
    || !$dsn || !str_starts_with($dsn, 'mysql:')) {
    fwrite(STDERR, "Usage: set TASK_TYPE_MIGRATION_DSN, TASK_TYPE_MIGRATION_USER and TASK_TYPE_MIGRATION_PASSWORD. Run with --check, --apply or --rollback.\n");
    exit(2);
}

$phase = 'connect';
try {
    $conn = new PDO($dsn, (string)getenv('TASK_TYPE_MIGRATION_USER'), (string)getenv('TASK_TYPE_MIGRATION_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $phase = 'preflight';
    $renames = require dirname(__DIR__) . '/config/task_type_renames.php';
    $table = $conn->query("
        SELECT ENGINE FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'task_types'
    ")->fetchColumn();
    if ($table !== 'InnoDB') {
        throw new LogicException('task_types must be an InnoDB table in the selected database.');
    }

    $maxLength = (int)$conn->query("
        SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'task_types' AND COLUMN_NAME = 'name'
    ")->fetchColumn();

    $conn->beginTransaction();
    $before = $conn->query('SELECT * FROM task_types ORDER BY id FOR UPDATE')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    $oldCount = 0;
    $newCount = 0;
    foreach ($renames as $id => [$oldName, $newName]) {
        $current = $before[$id]['name'] ?? null;
        $oldCount += (int)($current === $oldName);
        $newCount += (int)($current === $newName);
        if (max(strlen($oldName), strlen($newName)) > $maxLength) {
            throw new LogicException("The title for ID {$id} exceeds the name column length.");
        }
    }
    $expectedCount = count($renames);
    if ($oldCount !== $expectedCount && $newCount !== $expectedCount) {
        throw new LogicException('Task types are missing, mixed, or have unexpected names. No changes were committed.');
    }
    if ($mode === '--check' || ($mode === '--apply' && $newCount === $expectedCount)
        || ($mode === '--rollback' && $oldCount === $expectedCount)) {
        $conn->rollBack();
        echo ($oldCount === $expectedCount ? 'All seven original titles are present.' : 'All seven new titles are present.') . "\n";
        exit(0);
    }

    $triggers = (int)$conn->query("
        SELECT COUNT(*) FROM information_schema.TRIGGERS
        WHERE EVENT_OBJECT_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = 'task_types'
          AND EVENT_MANIPULATION = 'UPDATE'
    ")->fetchColumn();
    if ($triggers !== 0) {
        throw new LogicException('An UPDATE trigger is present on task_types. Review its side effects before applying the rename.');
    }

    $phase = 'update';
    $expected = $before;
    $collision = $conn->prepare('SELECT id FROM task_types WHERE name = ? AND id <> ? LIMIT 1');
    $update = $conn->prepare('UPDATE task_types SET name = ? WHERE id = ? AND BINARY name = BINARY ?');
    foreach ($renames as $id => [$oldName, $newName]) {
        [$from, $to] = $mode === '--apply' ? [$oldName, $newName] : [$newName, $oldName];
        $collision->execute([$to, $id]);
        if ($collision->fetchColumn() !== false) {
            throw new LogicException("The target title for ID {$id} is already in use.");
        }

        $update->execute([$to, $id, $from]);
        if ($update->rowCount() !== 1) {
            throw new LogicException("Expected to update exactly one row for ID {$id}.");
        }
        $expected[$id]['name'] = $to;
    }

    $after = $conn->query('SELECT * FROM task_types ORDER BY id')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    if ($expected !== $after) {
        throw new LogicException('Unexpected task_types changes detected.');
    }

    $phase = 'commit';
    $conn->commit();
    echo "Updated exactly seven task-type titles.\n";
} catch (Throwable $error) {
    if (isset($conn) && $conn->inTransaction()) {
        $conn->rollBack();
    }

    // PDO errors can contain hostnames, database identifiers or user names.
    $message = $error instanceof LogicException ? $error->getMessage() : "Migration failed during {$phase}. Run --check before retrying.";
    fwrite(STDERR, $message . "\n");
    exit(1);
}
