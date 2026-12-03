# B2B 供应链门店订货商城 — Linux + Nginx 生产部署手册

## 1. 服务器基础环境要求

| 组件 | 推荐版本 | 必需扩展 / 说明 |
| --- | --- | --- |
| OS | Ubuntu 22.04 LTS / Rocky Linux 9 | x86_64，建议 4C8G 起步 |
| Nginx | 1.24+ | 支持 HTTPS (TLS 1.2/1.3) 与 WebSocket Upgrade |
| PHP | 8.3+ (FPM + CLI) | `pdo_mysql`, `redis`, `openssl`, `json`, `fileinfo`, `mbstring`, `bcmath`, `pcntl`, `posix` |
| MySQL | 8.0+ | InnoDB，字符集 `utf8mb4`，排序规则 `utf8mb4_0900_ai_ci` |
| Redis | 7.0+ | 开启密码认证与 AOF 持久化（DB 0 缓存/锁，DB 1 队列） |
| Node.js | 18.20+ / 20 LTS | 仅用于三端前端构建（可在 CI/CD 机完成） |
| Supervisor | 4.2+ | 守护 Redis 队列消费与 Workerman WebSocket 进程 |

---

## 2. 后端部署与空库初始化

```bash
# 1. 拉取代码并安装依赖
cd /var/www/b2bmall/backend
composer install --no-dev --optimize-autoloader

# 2. 配置环境变量（务必替换所有 CHANGE_ME_*）
cp .env.example .env
vim .env
chmod 600 .env

# 3. 创建空数据库（MySQL 8）
mysql -uroot -p -e "CREATE DATABASE IF NOT EXISTS b2b_mall DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;"
mysql -uroot -p -e "CREATE USER IF NOT EXISTS 'b2b_mall_user'@'127.0.0.1' IDENTIFIED BY 'STRONG_PASSWORD'; GRANT ALL PRIVILEGES ON b2b_mall.* TO 'b2b_mall_user'@'127.0.0.1'; FLUSH PRIVILEGES;"

# 4. 执行版本化数据库初始化与基础数据写入
php database/migrate.php
php database/migrate.php --status

# 5. 初始化超级管理员（可指定 INIT_ADMIN_PASSWORD，留空则自动生成强密码并打印一次）
INIT_ADMIN_USERNAME=superadmin php database/init_admin.php

# 6. 设置运行时目录权限
chown -R www-data:www-data runtime public
chmod -R 755 runtime
```

---

## 3. 三端前端独立构建与发布

### 3.1 PC 管理后台 (`admin-pc`)
```bash
cd /var/www/b2bmall/admin-pc
npm install
npm run build
# 产物目录：admin-pc/dist -> 部署至 /var/www/b2bmall/web-admin
```

### 3.2 总部配货 H5 (`h5-hq-picking`)
```bash
cd /var/www/b2bmall/h5-hq-picking
npm install --legacy-peer-deps
npm run type-check
npm run build:h5
# 产物目录：h5-hq-picking/dist/build/h5 -> 部署至 /var/www/b2bmall/web-h5
```

### 3.3 门店订货小程序 (`miniapp-store`)
```bash
cd /var/www/b2bmall/miniapp-store
npm install --legacy-peer-deps
npm run type-check
npm run build:mp-weixin
# 产物目录：miniapp-store/dist/build/mp-weixin
# 使用微信开发者工具导入该目录 -> 配置合法域名 -> 上传提审
```

---

## 4. Nginx 生产配置示例

```nginx
# 1. API 与 WebSocket 网关 (api.example.com)
server {
    listen 443 ssl http2;
    server_name api.example.com;
    root /var/www/b2bmall/backend/public;
    index index.php;

    ssl_certificate     /etc/nginx/ssl/api.example.com.pem;
    ssl_certificate_key /etc/nginx/ssl/api.example.com.key;
    client_max_body_size 50m;

    # WebSocket 实时购物车同步反代
    location /ws {
        proxy_pass http://127.0.0.1:2346;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_read_timeout 3600s;
    }

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        include fastcgi_params;
    }

    location ~ /\.(env|git) {
        deny all;
    }
}

# 2. PC 管理后台 (admin.example.com) & 总部 H5 (h5.example.com)
server {
    listen 443 ssl http2;
    server_name admin.example.com;
    root /var/www/b2bmall/web-admin;
    index index.html;

    location / {
        try_files $uri $uri/ /index.html;
    }
    location /api/ {
        proxy_pass https://api.example.com/api/;
        proxy_set_header Host api.example.com;
        proxy_set_header X-Real-IP $remote_addr;
    }
}
```

---

## 5. Supervisor 常驻进程配置（队列 + WebSocket）

新建 `/etc/supervisor/conf.d/b2bmall.conf`：

```ini
[program:b2bmall-ws]
command=php /var/www/b2bmall/backend/think ws:cart-sync start
directory=/var/www/b2bmall/backend
user=www-data
autostart=true
autorestart=true
stdout_logfile=/var/log/supervisor/b2bmall-ws.log
stderr_logfile=/var/log/supervisor/b2bmall-ws-err.log

[program:b2bmall-queue-jst-order]
command=php /var/www/b2bmall/backend/think queue:listen --queue jst_openapi_order_push --tries=3 --timeout=60
directory=/var/www/b2bmall/backend
user=www-data
numprocs=2
process_name=%(program_name)s_%(process_num)02d
autostart=true
autorestart=true
stdout_logfile=/var/log/supervisor/b2bmall-queue-jst-order.log

[program:b2bmall-queue-jst-aftersale]
command=php /var/www/b2bmall/backend/think queue:listen --queue jst_openapi_aftersale_push --tries=3 --timeout=60
directory=/var/www/b2bmall/backend
user=www-data
numprocs=1
autostart=true
autorestart=true
stdout_logfile=/var/log/supervisor/b2bmall-queue-jst-aftersale.log

[program:b2bmall-queue-jst-outbound]
command=php /var/www/b2bmall/backend/think queue:listen --queue jst_openapi_outbound --tries=3 --timeout=60
directory=/var/www/b2bmall/backend
user=www-data
numprocs=2
process_name=%(program_name)s_%(process_num)02d
autostart=true
autorestart=true
stdout_logfile=/var/log/supervisor/b2bmall-queue-jst-outbound.log

[program:b2bmall-queue-erp-legacy]
command=php /var/www/b2bmall/backend/think queue:listen --queue b2b_erp_push --tries=3 --timeout=60
directory=/var/www/b2bmall/backend
user=www-data
numprocs=1
autostart=true
autorestart=true
stdout_logfile=/var/log/supervisor/b2bmall-queue-erp.log

[program:b2bmall-queue-default]
command=php /var/www/b2bmall/backend/think queue:listen --queue b2b_stock_release,b2b_notify,default --tries=3
directory=/var/www/b2bmall/backend
user=www-data
autostart=true
autorestart=true
stdout_logfile=/var/log/supervisor/b2bmall-queue-default.log
```

加载并启动：
```bash
supervisorctl reread && supervisorctl update && supervisorctl status
```

---

## 6. 上线前健康检查清单
1. `php database/migrate.php --status` 全部迁移均为 `APPLIED`。
2. `composer test`（Unit + Integration）在目标 PHP 8.3 环境全部通过。
3. `redis-cli -a <PASS> PING` 返回 `PONG`，Supervisor 中 `b2bmall-ws` 与队列进程均为 `RUNNING`。
4. HTTPS 证书有效，微信支付与聚水潭回调地址可从公网访问。
