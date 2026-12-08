<?php

final class SchemaAvailability
{
    public static function hasTable(PDO $conn, string $table): bool
    {
        static $cache;
        $cache ??= new WeakMap();
        $tables = $cache[$conn] ?? [];
        if (!array_key_exists($table, $tables)) {
            $query = $conn->prepare('SELECT 1 FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1');
            $query->execute([$table]);
            $tables[$table] = (bool)$query->fetchColumn();
            $cache[$conn] = $tables;
        }
        return $tables[$table];
    }
}
