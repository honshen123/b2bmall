<?php
declare(strict_types=1);

/**
 * B2B 订货商城数据库版本化迁移执行器（V14.7 MySQL 8 生产级安全版）
 * 用法:
 *   php database/migrate.php                     # 执行所有未应用的 SQL 迁移（含唯一索引前历史重复数据冲突检查与 SHA-256 校验）
 *   php database/migrate.php --status            # 查看已执行、待执行与校验异常状态
 *   php database/migrate.php --check-duplicates  # 仅检查唯一索引目标表的历史重复数据并输出安全修复方案
 *   php database/migrate.php --allow-drift       # 仅在明确知情时跳过 checksum 漂移阻断并刷新记录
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
        PDO::ATTR_ERRMODE                  => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES         => true,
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

/**
 * 唯一索引创建前历史重复数据冲突检查定义（按迁移版本号分组）
 * 严格遵循安全原则：发现历史重复数据时仅输出冲突记录与人工安全修复方案，绝不自动删除业务数据。
 *
 * @return array<string, array<int, array{table:string, index:string, columns:string[], remediation:string}>>
 */
function getUniqueIndexSpecsByVersion(): array
{
    return [
        '004' => [
            [
                'table'       => 'order_items',
                'index'       => 'uk_order_outer_oi',
                'columns'     => ['order_id', 'outer_oi_id'],
                'remediation' => '核对重复 outer_oi_id 的订单明细，将历史重复行的 outer_oi_id 规范化为 CONCAT(order_no, "-", id) 后再重新执行迁移（禁止直接删除订单明细）。',
            ],
            [
                'table'       => 'order_shipment_batches',
                'index'       => 'uk_order_erp_io',
                'columns'     => ['order_id', 'erp_io_id'],
                'remediation' => '核对同一订单重复的 erp_io_id 出库批次，确认主批次后将关联包裹迁移至主批次并将冗余草稿批次的 erp_io_id 标记归档后缀（禁止直接 DELETE 历史发货记录）。',
            ],
            [
                'table'       => 'order_packages',
                'index'       => 'uk_batch_tracking',
                'columns'     => ['shipment_batch_id', 'tracking_no'],
                'remediation' => '核对同批次重复物流单号包裹，合并其 order_package_items 归属并人工确认后再建唯一索引。',
            ],
            [
                'table'       => 'order_package_items',
                'index'       => 'uk_pkg_order_item',
                'columns'     => ['package_id', 'order_item_id'],
                'remediation' => '核对同一包裹重复绑定的 order_item_id，汇总核实真实发货数量与 order_items.shipped_qty 一致后再手工合并。',
            ],
        ],
        '005' => [
            [
                'table'       => 'order_packages',
                'index'       => 'uk_batch_erp_pkg',
                'columns'     => ['shipment_batch_id', 'erp_package_id'],
                'remediation' => '核对同批次重复 erp_package_id 包裹，人工核实 ERP 包裹明细归属并保留权威包裹记录后再执行迁移。',
            ],
        ],
        '006' => [
            [
                'table'       => 'erp_sync_tasks',
                'index'       => 'uk_env_type_biz',
                'columns'     => ['env', 'task_type', 'biz_id'],
                'remediation' => '核对重复的 ERP 同步任务（优先保留 task_status=SUCCESS 或最新一条记录），将历史冗余记录先备份归档表后再清理冲突键。',
            ],
            [
                'table'       => 'order_package_items',
                'index'       => 'uk_batch_erp_out_item',
                'columns'     => ['shipment_batch_id', 'erp_out_item_id'],
                'remediation' => '核对同批次重复 erp_out_item_id 明细，与聚水潭出库单核对实发数量后手工修复。',
            ],
        ],
    ];
}

function tableAndColumnsExist(PDO $pdo, string $table, array $columns): bool
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME IN (" .
        implode(',', array_fill(0, count($columns), '?')) . ")"
    );
    $stmt->execute(array_merge([$table], $columns));
    return (int) $stmt->fetchColumn() === count($columns);
}

function indexExists(PDO $pdo, string $table, string $indexName): bool
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?"
    );
    $stmt->execute([$table, $indexName]);
    return (int) $stmt->fetchColumn() > 0;
}

/**
 * 检查指定版本将创建的唯一索引是否存在历史重复数据冲突。
 * 返回冲突数量（0 表示无冲突）。
 */
function checkUniqueIndexConflicts(PDO $pdo, ?string $targetVersion = null): int
{
    $specsByVersion = getUniqueIndexSpecsByVersion();
    $versions = $targetVersion !== null ? [$targetVersion] : array_keys($specsByVersion);
    $conflictTotal = 0;

    foreach ($versions as $ver) {
        foreach ($specsByVersion[$ver] ?? [] as $spec) {
            $table = $spec['table'];
            $index = $spec['index'];
            $cols = $spec['columns'];

            if (indexExists($pdo, $table, $index)) {
                continue;
            }
            if (!tableAndColumnsExist($pdo, $table, $cols)) {
                continue;
            }

            $quotedCols = array_map(static fn (string $c): string => "`{$c}`", $cols);
            $colList = implode(', ', $quotedCols);
            $notNullConds = implode(' AND ', array_map(static fn (string $c): string => "{$c} IS NOT NULL", $quotedCols));
            $sql = "SELECT {$colList}, COUNT(*) AS dup_cnt, GROUP_CONCAT(id ORDER BY id ASC SEPARATOR ',') AS row_ids " .
                "FROM `{$table}` WHERE {$notNullConds} GROUP BY {$colList} HAVING COUNT(*) > 1 LIMIT 20";

            $dups = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($dups)) {
                $conflictTotal += count($dups);
                fwrite(STDERR, "\n[DUPLICATE_CONFLICT] 迁移 {$ver} 创建唯一索引 `{$table}`.`{$index}` ({$colList}) 前发现历史重复数据！\n");
                fwrite(STDERR, "安全原则：系统严禁自动删除业务历史数据，已中止索引创建。冲突记录如下：\n");
                foreach ($dups as $d) {
                    $keyDesc = [];
                    foreach ($cols as $c) {
                        $keyDesc[] = "{$c}=" . (string) ($d[$c] ?? 'NULL');
                    }
                    fwrite(STDERR, sprintf("  - %s | count=%s | ids=[%s]\n", implode(', ', $keyDesc), (string) $d['dup_cnt'], (string) $d['row_ids']));
                }
                fwrite(STDERR, "安全修复方案：{$spec['remediation']}\n");
            }
        }
    }

    return $conflictTotal;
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
$checkDupsOnly = in_array('--check-duplicates', $args, true);

if ($checkDupsOnly) {
    $conflicts = checkUniqueIndexConflicts($pdo, null);
    if ($conflicts > 0) {
        exit(3);
    }
    echo "Duplicate conflict check passed (0 conflicts).\n";
    exit(0);
}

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
                if (checkUniqueIndexConflicts($pdo, $version) > 0) {
                    exit(3);
                }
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

    if (checkUniqueIndexConflicts($pdo, $version) > 0) {
        exit(3);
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
