<?php
// =========================================================
// NoteSphere - Push local XAMPP changes up to Aiven
// Reads the Aiven credentials from .env via db_config.php.
// Only inserts/updates rows; it never deletes from Aiven.
// =========================================================

require_once __DIR__ . '/../includes/db_config.php';

/** @var PDO $pdo */
$aiven = $pdo;

try {
    $local = new PDO(
        'mysql:host=127.0.0.1;port=3306;dbname=1notesphere_db;charset=utf8mb4',
        'root',
        '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (Throwable $e) {
    echo "Cannot connect to local MySQL: " . $e->getMessage() . "\n";
    exit(1);
}

function columns(PDO $db, string $table): array
{
    return array_map(
        static fn($row) => $row['Field'],
        $db->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_ASSOC)
    );
}

// Tables that are safe to push from localhost to Aiven.
$tables = ['users', 'announcements', 'system_settings'];

foreach ($tables as $table) {
    try {
        $srcCols = columns($local, $table);
        $dstCols = columns($aiven, $table);
    } catch (Throwable $e) {
        echo "[$table] Skipped (schema missing): " . $e->getMessage() . "\n";
        continue;
    }

    $columns = array_values(array_intersect($srcCols, $dstCols));
    $updates = array_values(array_diff($columns, ['user_id', 'id']));

    $quoted = array_map(static fn($c) => "`$c`", $columns);
    $placeholders = implode(', ', array_fill(0, count($columns), '?'));
    $updateSql = implode(', ', array_map(static fn($c) => "`$c` = VALUES(`$c`)", $updates));

    $sql = "INSERT INTO `$table` (" . implode(', ', $quoted) . ")
            VALUES ($placeholders)
            ON DUPLICATE KEY UPDATE $updateSql";

    $rows = $local->query('SELECT ' . implode(', ', $quoted) . " FROM `$table`")
        ->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $aiven->prepare($sql);
    $changed = 0;

    foreach ($rows as $row) {
        $stmt->execute(array_map(static fn($c) => $row[$c], $columns));
        $changed += $stmt->rowCount();
    }

    echo "[$table] local rows: " . count($rows) . " | Aiven rows affected: $changed\n";
}

echo "\nDone. Aiven now has the local updates.\n";
