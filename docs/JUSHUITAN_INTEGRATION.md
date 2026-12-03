# 聚水潭 ERP OpenAPI 对接与联调文档

## 1. 架构与核心实现位置

本系统默认采用 **聚水潭官方 OpenAPI 直连驱动 (`DRIVER=openapi`)**，同时保留奇门 (`qimen`) 兼容层：

| 模块 | 后端源码路径 | 关键机制 |
| --- | --- | --- |
| 签名器 | `backend/app/integration/jushuitan/JushuitanSigner.php` | 按字段 ASCII 升序拼接 + `app_secret` 头部拼接后 MD5 32位小写 |
| Token 管理 | `backend/app/integration/jushuitan/JushuitanTokenManager.php` | Redis 分布式锁防并发刷新，提前刷新 `access_token` |
| 限流保护 | `backend/app/integration/jushuitan/JushuitanRateLimiter.php` | Redis 滑动窗口限流，避免触发聚水潭 QPS 封禁 |
| 订单推送 | `backend/app/service/erp/JushuitanOrderService.php` | 支付成功后入队推送，幂等键防重推，`erp_sync_tasks` 状态追踪 |
| 库存同步 | `backend/app/service/erp/JushuitanInventoryService.php` | 拉取聚水潭实际可用库存，支持扣除配货锁定数 (`DEDUCT_PICK_LOCK`) |
| 出库/物流回传 | `backend/app/service/erp/JushuitanOutboundService.php` | 接收/轮询出库单与快递单号，更新订单与物流轨迹 |
| 售后同步 | `backend/app/service/erp/JushuitanAfterSaleService.php` | 售后退款单同步至聚水潭售后接口 |
| 回调验签 | `backend/app/integration/jushuitan/JushuitanMessagePushVerifier.php` | 校验签名及可选 `JUSHUITAN.WEBHOOK_IPS` 白名单 |
| 异常告警 | `backend/app/service/erp/ErpAlertService.php` | 失败重试超限后写入 `erp_alert_records` 并在 PC 后台告警中心展示 |

---

## 2. 配置步骤（沙箱 → 生产）

1. 在 `.env` 中确认基础驱动与安全项：
   ```ini
   [JST_QIMEN]
   DRIVER = openapi
   ENV = sandbox
   GATEWAY_URL = https://dev-api.jushuitan.com
   APP_KEY = <你的聚水潭 AppKey>
   APP_SECRET = <你的聚水潭 AppSecret>
   SHOP_ID = <聚水潭店铺编号>
   ```
2. 生产环境推荐在 **PC 管理后台 → 系统配置 → ERP 对接配置** 中录入正式 `app_key`、`app_secret`、`access_token`、`refresh_token` 与 `shop_id`（落库时自动使用 `CRYPTO.APP_KEY` 进行 AES-256-GCM 加密）。
3. 在聚水潭开放平台配置消息回传 URL：`https://api.example.com/api/v1/callback/jushuitan/message-push`。
4. 确保 Supervisor 中 `b2bmall-queue-erp` 进程处于 `RUNNING` 状态。

---

## 3. 失败重试与超时查单机制
- 推单/同步任务统一记录在 `erp_sync_tasks` 表中，携带唯一 `idempotency_key`。
- 遇到网络超时或聚水潭限流错误时，按指数退避策略自动重试；达到最大重试次数后自动标记 `FAILED` 并生成 `erp_alert_records` 告警，支持管理员在 PC 后台一键手工重试。

---

## 4. 真实凭据联调验收清单（⚠️ 当前状态：待联调）

> **诚实声明**：当前交付环境无真实聚水潭开放平台商户凭据与沙箱账号，以下 6 项必须在配置真实凭据后于测试/预发环境完成实测：

| 序号 | 联调项 | 预期结果 | 状态 |
| --- | --- | --- | --- |
| 1 | `getInitToken` / `refreshToken` | 获取有效 `access_token` 并缓存至 Redis | **待联调** |
| 2 | 正式订单推送 (`orders.single.upload`) | 返回 `o_id`，订单状态流转至 `PUSHED_ERP` | **待联调** |
| 3 | 重复推送幂等验证 | 同 `so_id` 再次推送不产生重复 ERP 订单 | **待联调** |
| 4 | 库存同步 (`inventory.query`) | 准确回写 `sku_warehouse_stocks` 且正确扣除锁库量 | **待联调** |
| 5 | 仓库出库物流回传 Webhook | 验签通过并更新订单物流单号与发货状态 | **待联调** |
| 6 | 售后单同步 (`aftersale.upload`) | 售后申请同步至聚水潭并记录回执 | **待联调** |
