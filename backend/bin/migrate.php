<?php
declare(strict_types=1);

/**
 * Applies pending SQL migrations from backend/migrations.
 * Creates the database if it does not exist.
 *
 * Usage: C:\xampp\php\php.exe backend\bin\migrate.php
 */

require dirname(__DIR__) . '/src/bootstrap.php';

$cfg = Database::config()['db'];

try {
    $server = Database::server();
    $server->exec(sprintf(
        'CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
        $cfg['name']
    ));
    echo "Database '{$cfg['name']}' ready.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Could not connect/create database: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

$pdo = Database::pdo();
$pdo->exec(
    'CREATE TABLE IF NOT EXISTS schema_migrations (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        filename VARCHAR(191) NOT NULL,
        applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_schema_migrations_filename (filename)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
);

$applied = $pdo->query('SELECT filename FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
$applied = array_flip($applied);

$files = glob(dirname(__DIR__) . '/migrations/*.sql') ?: [];
sort($files);

$ran = 0;
foreach ($files as $file) {
    $name = basename($file);
    if (isset($applied[$name])) {
        echo "skip  $name\n";
        continue;
    }
    echo "apply $name ... ";
    $sql = file_get_contents($file);
    foreach (splitSql($sql) as $statement) {
        $pdo->exec($statement);
    }
    $stmt = $pdo->prepare('INSERT INTO schema_migrations (filename) VALUES (?)');
    $stmt->execute([$name]);
    echo "ok\n";
    $ran++;
}

echo $ran === 0 ? "Nothing to migrate.\n" : "Applied $ran migration(s).\n";

/** Splits a SQL file into statements, ignoring line comments. */
function splitSql(string $sql): array
{
    $statements = [];
    $buffer = '';
    foreach (preg_split('/\r?\n/', $sql) as $line) {
        $trim = ltrim($line);
        if ($trim === '' || str_starts_with($trim, '--') || str_starts_with($trim, '#')) {
            continue;
        }
        $buffer .= $line . "\n";
        if (str_ends_with(rtrim($line), ';')) {
            $stmt = trim($buffer);
            if ($stmt !== '' && $stmt !== ';') {
                $statements[] = rtrim($stmt, ';');
            }
            $buffer = '';
        }
    }
    $tail = trim($buffer);
    if ($tail !== '') {
        $statements[] = rtrim($tail, ';');
    }
    return $statements;
}
