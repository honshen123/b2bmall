<?php
declare(strict_types=1);

/**
 * B2B 订货商城数据库版本化迁移执行器（MySQL 8 生产级安全版）
 * 用法:
 *   php database/migrate.php                   # 执行所有未应用的 SQL 迁移（并校验已执行文件 SHA-256）
 *   php database/migrate.php --status          # 查看已执行、待执行与校验异常状态
 *   php database/migrate.php --allow-drift     # 仅在明确知情时跳过 checksum 漂移阻断并刷新记录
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

$host = getenv('DB_HOST') ?: (getenv('DATABASE_HOSTNAME') ?: '127.0.0.1');
$port = getenv('DB_PORT') ?: (getenv('DATABASE_HOSTPORT') ?: '3306');
$name = getenv('DB_NAME') ?: (getenv('DATABASE_DATABASE') ?: 'b2b_mall');
$user = getenv('DB_USER') ?: (getenv('DATABASE_USERNAME') ?: 'root');
$pass = getenv('DB_PASS') !== false ? (string) getenv('DB_PASS') : ((string) (getenv('DATABASE_PASSWORD') ?: ''));

$pdo = new PDO(
    "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
    $user,
    $pass,
    [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES   => true,
        PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
    ]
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

/**
 * 将 SQL 文件按分号安全切分为独立语句（正确处理单/双引号、反引号、转义与 -- / /* 注释）
 * 逐条执行并彻底消费结果集，避免 MySQL 8 PREPARE/EXECUTE SELECT 1 触发 2014 unbuffered query 错误
 *
 * @return string[]
 */
function splitSqlStatements(string $sql): array
{
    $statements = [];
    $buffer = '';
    $len = strlen($sql);
    $inSingle = false;
    $inDouble = false;
    $inBacktick = false;
    $inLineComment = false;
    $inBlockComment = false;

    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

        if ($inLineComment) {
            if ($ch === "\n") {
                $inLineComment = false;
            }
            continue;
        }
        if ($inBlockComment) {
            if ($ch === '*' && $next === '/') {
                $inBlockComment = false;
                $i++;
            }
            continue;
        }

        if (!$inSingle && !$inDouble && !$inBacktick) {
            if ($ch === '-' && $next === '-') {
                $inLineComment = true;
                $i++;
                continue;
            }
            if ($ch === '/' && $next === '*') {
                $inBlockComment = true;
                $i++;
                continue;
            }
        }

        if ($ch === "'" && !$inDouble && !$inBacktick) {
            $escaped = ($i > 0 && $sql[$i - 1] === '\\');
            if (!$escaped) {
                $inSingle = !$inSingle;
            }
        } elseif ($ch === '"' && !$inSingle && !$inBacktick) {
            $escaped = ($i > 0 && $sql[$i - 1] === '\\');
            if (!$escaped) {
                $inDouble = !$inDouble;
            }
        } elseif ($ch === '`' && !$inSingle && !$inDouble) {
            $inBacktick = !$inBacktick;
        }

        if ($ch === ';' && !$inSingle && !$inDouble && !$inBacktick) {
            $trimmed = trim($buffer);
            if ($trimmed !== '') {
                $statements[] = $trimmed;
            }
            $buffer = '';
            continue;
        }

        $buffer .= $ch;
    }

    $tail = trim($buffer);
    if ($tail !== '') {
        $statements[] = $tail;
    }

    return $statements;
}

function executeSqlBatchSafely(PDO $pdo, string $sql): void
{
    foreach (splitSqlStatements($sql) as $statement) {
        $stmt = $pdo->query($statement);
        if ($stmt instanceof PDOStatement) {
            do {
                if ($stmt->columnCount() > 0) {
                    $stmt->fetchAll(PDO::FETCH_ASSOC);
                }
            } while ($stmt->nextRowset());
            $stmt->closeCursor();
        }
    }
}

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
                fwrite(STDERR, "迁移文件已被修改，终止执行！如需增量变更请新建更高版本号 SQL 文件，或使用 --allow-drift 升级。\n");
                exit(2);
            }
            if (!$statusOnly && $allowDrift) {
                echo "[RE-APPLYING DRIFTED] {$fname} ... ";
                executeSqlBatchSafely($pdo, $sql);
                $upd = $pdo->prepare("UPDATE schema_migrations SET filename = ?, checksum = ?, executed_at = NOW() WHERE version = ?");
                $upd->execute([$fname, $checksum, $version]);
                echo "OK\n";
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
    executeSqlBatchSafely($pdo, $sql);
    $stmt = $pdo->prepare("INSERT INTO schema_migrations (version, filename, checksum) VALUES (?, ?, ?)");
    $stmt->execute([$version, $fname, $checksum]);
    echo "OK\n";
}

if ($hasDrift && !$allowDrift) {
    exit(2);
}
echo "Migration check finished.\n";
