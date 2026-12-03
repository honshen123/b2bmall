<?php
declare(strict_types=1);

/**
 * B2B 订货商城数据库版本化迁移执行器
 * 用法:
 *   php database/migrate.php                   # 执行所有未应用的 SQL 迁移（并校验已执行文件 SHA-256）
 *   php database/migrate.php --status          # 查看已执行、待执行与校验异常状态
 *   php database/migrate.php --allow-drift     # 仅在明确知情时跳过 checksum 漂移阻断
 */

$envFile = dirname(__DIR__) . '/.env';
if (is_file($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$k, $v] = array_map('trim', explode('=', $line, 2));
        $v = trim($v, "\"'");
        if (getenv($k) === false) {
            putenv("{$k}={$v}");
        }
    }
}

$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = getenv('DB_PORT') ?: '3306';
$name = getenv('DB_NAME') ?: 'b2b_mall';
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASS') ?: '';

$pdo = new PDO(
    "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
    $user,
    $pass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$pdo->exec("CREATE TABLE IF NOT EXISTS `schema_migrations` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `version` VARCHAR(64) NOT NULL,
  `filename` VARCHAR(160) NOT NULL,
  `checksum` CHAR(64) NOT NULL,
  `executed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_version` (`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci");

$rows = $pdo->query("SELECT version, filename, checksum, executed_at FROM schema_migrations ORDER BY version ASC")
    ->fetchAll(PDO::FETCH_ASSOC);
$applied = [];
foreach ($rows as $row) {
    $applied[(string) $row['version']] = $row;
}

$sqlFiles = glob(__DIR__ . '/sql/*.sql') ?: [];
sort($sqlFiles);

$args = $argv ?? [];
$statusOnly = in_array('--status', $args, true);
$allowDrift = in_array('--allow-drift', $args, true);
$hasDrift = false;

foreach ($sqlFiles as $file) {
    $fname = basename($file);
    $version = explode('_', $fname)[0];
    $sql = (string) file_get_contents($file);
    $checksum = hash('sha256', $sql);

    if (isset($applied[$version])) {
        $savedChecksum = (string) ($applied[$version]['checksum'] ?? '');
        if ($savedChecksum !== '' && !hash_equals($savedChecksum, $checksum)) {
            $hasDrift = true;
            fwrite(STDERR, "[CHECKSUM_MISMATCH] {$fname} (db={$savedChecksum}, file={$checksum})\n");
            if (!$statusOnly && !$allowDrift) {
                fwrite(STDERR, "迁移文件已被修改，终止执行！如需增量变更请新建更高版本号 SQL 文件。\n");
                exit(2);
            }
        } else {
            echo "[APPLIED] {$fname} ({$applied[$version]['executed_at']})\n";
        }
        continue;
    }

    if ($statusOnly) {
        echo "[PENDING] {$fname}\n";
        continue;
    }

    echo "[RUNNING] {$fname} ... ";
    $pdo->exec($sql);
    $stmt = $pdo->prepare("INSERT INTO schema_migrations (version, filename, checksum) VALUES (?, ?, ?)");
    $stmt->execute([$version, $fname, $checksum]);
    echo "OK\n";
}

if ($hasDrift && !$allowDrift) {
    exit(2);
}
echo "Migration check finished.\n";
