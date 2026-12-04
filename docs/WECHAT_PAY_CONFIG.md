# 微信支付 API V3 配置与联调文档

## 1. 核心安全实现审查结论

| 安全校验项 | 实现位置 | 验证结论 |
| --- | --- | --- |
| API V3 RSA-SHA256 请求签名 | `backend/app/integration/wechat/WechatPayV3Client.php` | 已实现（`WECHATPAY2-SHA256-RSA2048`） |
| 支付回调验签与 AES-256-GCM 解密 | `WechatPayV3Client::verifyAndDecryptCallback()` | 已实现（校验时间戳、Nonce、平台证书验签与密文解密） |
| 退款回调验签与状态闭环 | `PaymentService::handleRefundCallback()` | 已实现（独立事务更新退款单与订单售后状态） |
| 支付金额分严格校验 | `PaymentService::handlePayCallback()` | 已实现（比对 `expected_fen` 与回调 `amount.total`，不一致直接拒绝并记录异常） |
| 重复回调幂等处理 | `payment_records` 唯一约束 + 行级悲观锁 (`lock(true)`) | 已实现（已支付状态直接返回 `SUCCESS` 避免重复入账与重复推单） |
| 代付授权与链路 | `backend/app/service/payment/ProxyPayService.php` | 已实现（独立代付单号、授权过期控制与代付人记录） |

---

## 2. 商户证书与配置步骤

1. 登录 [微信支付商户平台](https://pay.weixin.qq.com/) 获取：
   - 商户号 (`MCHID`)
   - 商户 API 证书序列号 (`SERIAL_NO`) 与私钥文件 `apiclient_key.pem`
   - 32 位 API v3 密钥 (`API_V3_KEY`)
   - 微信支付平台证书 `wechatpay_platform_cert.pem`（或微信支付公钥）
2. 将证书上传至服务器安全目录（**禁止放入 Git 仓库或 `public/` 目录**）：
   ```bash
   mkdir -p /etc/b2bmall/certs
   chmod 700 /etc/b2bmall/certs
   chmod 600 /etc/b2bmall/certs/*.pem
   chown -R www-data:www-data /etc/b2bmall/certs
   ```
3. 在 `.env` 中配置路径与回调地址（也可在 PC 后台系统配置中加密托管）：
   ```ini
   [WECHAT]
   MINIAPP_APPID = wxXXXXXXXXXXXXXXXX
   MINIAPP_SECRET = <小程序 AppSecret>

   [WECHAT_PAY]
   MCHID = 16XXXXXXXX
   SERIAL_NO = <商户证书序列号>
   API_V3_KEY = <32位APIv3密钥>
   PRIVATE_KEY_PATH = /etc/b2bmall/certs/apiclient_key.pem
   PLATFORM_CERT_PATH = /etc/b2bmall/certs/wechatpay_platform_cert.pem
   PAY_NOTIFY_URL = https://api.example.com/api/v1/callback/wechat/pay-notify
   REFUND_NOTIFY_URL = https://api.example.com/api/v1/callback/wechat/refund-notify
   ```
4. 在微信公众平台配置小程序合法请求域名与微信支付商户号绑定关系。

---

## 3. 真实商户凭据联调验收清单（⚠️ 当前状态：待联调）

> **诚实声明**：当前交付环境无真实微信支付商户号与 API v3 证书，以下 6 项必须在部署公网 HTTPS 并填入真实商户证书后实测：

| 序号 | 联调项 | 预期结果 | 状态 |
| --- | --- | --- | --- |
| 1 | 小程序 JSAPI 统一下单 (`transactions/jsapi`) | 成功返回 `prepay_id` 与拉起支付签名参数 | **待联调** |
| 2 | 真实 0.01 元支付回调验签与解密 | 验签通过、订单转为 `PAID`、自动入队推送聚水潭 | **待联调** |
| 3 | 支付回调重放幂等测试 | 同一通知重发不重复扣减库存、不重复推 ERP | **待联调** |
| 4 | 金额篡改拦截测试 | 回调金额与订单应付分不一致时拒绝处理并告警 | **待联调** |
| 5 | 门店代付链接授权与支付闭环 | 代付人完成支付后原门店订单同步转为已支付 | **待联调** |
| 6 | 售后原路退款与退款回调验签 | 发起 `refund/domestic/refunds` 并收到成功回调闭环 | **待联调** |
