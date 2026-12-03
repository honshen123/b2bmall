# B2B 供应链门店订货商城 — 数据库备份与恢复手册 (MySQL 8)

## 1. 备份策略设计

| 备份类型 | 频率 | 保留周期 | 存储位置 |
| --- | --- | --- | --- |
| 逻辑全量备份 (`mysqldump --single-transaction`) | 每日 03:00 | 本地 7 天 + 对象存储 30 天 | `/data/backups/mysql/` + OSS/S3 |
| 二进制日志 (`binlog` ROW 格式) | 实时滚动 | 14 天 | `/var/lib/mysql/` + 异地归档 |
| 变更前手工快照 | 每次执行 `migrate.php` 前 | 30 天 | `/data/backups/mysql/pre_migrate/` |

### 开启 MySQL 8 Binlog（`/etc/mysql/mysql.conf.d/mysqld.cnf`）
```ini
[mysqld]
server-id = 1
log_bin = /var/log/mysql/mysql-bin.log
binlog_format = ROW
binlog_expire_logs_seconds = 1209600
gtid_mode = ON
enforce_gtid_consistency = ON
```

---

## 2. 自动化每日全量备份脚本

创建 `/usr/local/bin/b2bmall_db_backup.sh` 并 `chmod 700`：

```bash
#!/usr/bin/env bash
set -euo pipefail

BACKUP_DIR="/data/backups/mysql"
DB_NAME="b2b_mall"
DB_USER="b2b_backup_user"
DB_PASS="CHANGE_ME_BACKUP_PASS"
DATE_TAG=$(date +%Y%m%d_%H%M%S)
OUT_FILE="${BACKUP_DIR}/${DB_NAME}_${DATE_TAG}.sql.gz"

mkdir -p "${BACKUP_DIR}"

mysqldump \
  --single-transaction \
  --routines \
  --triggers \
  --events \
  --master-data=2 \
  --set-gtid-purged=OFF \
  --default-character-set=utf8mb4 \
  -u"${DB_USER}" -p"${DB_PASS}" "${DB_NAME}" | gzip -6 > "${OUT_FILE}"

sha256sum "${OUT_FILE}" > "${OUT_FILE}.sha256"

# 清理超过 7 天的本地全量备份
find "${BACKUP_DIR}" -name "${DB_NAME}_*.sql.gz*" -mtime +7 -delete
echo "[OK] Backup completed: ${OUT_FILE}"
```

配置定时任务 (`crontab -e`)：
```cron
0 3 * * * /usr/local/bin/b2bmall_db_backup.sh >> /var/log/b2bmall_backup.log 2>&1
```

---

## 3. 全量恢复流程

```bash
# 1. 校验备份包完整性
sha256sum -c /data/backups/mysql/b2b_mall_20261129_030000.sql.gz.sha256

# 2. 暂停队列与 WebSocket，防止恢复期间写入脏数据
supervisorctl stop b2bmall-queue-erp:* b2bmall-queue-default b2bmall-ws

# 3. 恢复至目标库（建议先恢复到临时库校验后再切库）
gunzip -c /data/backups/mysql/b2b_mall_20261129_030000.sql.gz | mysql -uroot -p b2b_mall

# 4. 校验迁移状态与核心表行数
cd /var/www/b2bmall/backend && php database/migrate.php --status

# 5. 恢复服务
supervisorctl start all
```

---

## 4. 时间点恢复 (PITR) 流程

若发生误删表/误更新，可结合「最近一次全量备份 + Binlog」精确回放到故障前一秒：

```bash
# 1. 从全量备份头部读取 MASTER_LOG_FILE 与 MASTER_LOG_POS
zcat b2b_mall_20261129_030000.sql.gz | head -n 40 | grep "CHANGE MASTER TO"

# 2. 先导入全量备份
zcat b2b_mall_20261129_030000.sql.gz | mysql -uroot -p b2b_mall

# 3. 回放故障时间点前的 binlog（示例回放至 2026-11-29 14:25:00）
mysqlbinlog \
  --start-position=154 \
  --stop-datetime="2026-11-29 14:25:00" \
  --database=b2b_mall \
  /var/log/mysql/mysql-bin.000012 | mysql -uroot -p b2b_mall
```

---

## 5. 灾备演练要求
- 每月至少在独立测试库执行一次完整恢复演练，验证 `schema_migrations`、`orders`、`payment_records`、`erp_sync_tasks` 数据一致性。
