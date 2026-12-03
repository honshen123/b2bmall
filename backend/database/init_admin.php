<?php
declare(strict_types=1);

/**
 * 生产环境超级管理员安全初始化脚本（幂等可重入）
 * 用法:
 *   INIT_ADMIN_PASSWORD='StrongPassword@2026' php database/init_admin.php
 */

$envFile = dirname(__DIR__) . '/.env';
if (is_file($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$k, $v] = array_map('trim', explode('=', $line, 2));
        if (getenv($k) === false) {
            putenv("{$k}=" . trim($v, "\"'"));
        }
    }
}

$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = getenv('DB_PORT') ?: '3306';
$name = getenv('DB_NAME') ?: 'b2b_mall';
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASS') ?: '';

$adminUser = getenv('INIT_ADMIN_USERNAME') ?: 'admin';
$adminPass = getenv('INIT_ADMIN_PASSWORD') ?: '';
if (strlen($adminPass) < 10) {
    $adminPass = 'B2b@' . bin2hex(random_bytes(6));
    echo "[INFO] 未提供 INIT_ADMIN_PASSWORD，已自动生成强密码: {$adminPass}\n";
}

$pdo = new PDO(
    "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
    $user,
    $pass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$exists = $pdo->prepare("SELECT id FROM admins WHERE username = ? LIMIT 1");
$exists->execute([$adminUser]);
$adminId = $exists->fetchColumn();

if ($adminId) {
    echo "[SKIP] 管理员账号 '{$adminUser}' 已存在 (ID={$adminId})。\n";
    exit(0);
}

$hash = password_hash($adminPass, PASSWORD_BCRYPT);
$ins = $pdo->prepare(
    "INSERT INTO admins (username, password_hash, real_name, department, is_super, data_scope, status)
     VALUES (?, ?, '超级管理员', '总部运营中心', 1, 'ALL', 1)"
);
$ins->execute([$adminUser, $hash]);
$newId = (int) $pdo->lastInsertId();

$pdo->prepare("INSERT IGNORE INTO admin_roles (admin_id, role_id) VALUES (?, 1)")->execute([$newId]);
echo "[DONE] 超级管理员 '{$adminUser}' 初始化完成 (ID={$newId})，请首次登录后立即修改密码。\n";
