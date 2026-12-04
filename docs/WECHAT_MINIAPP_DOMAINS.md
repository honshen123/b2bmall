# 微信小程序生产域名配置说明

正式发布微信小程序前，必须在 **微信公众平台 -> 开发管理 -> 开发设置 -> 服务器域名** 中配置以下已备案 HTTPS/WSS 域名（禁止使用 `localhost`、`127.0.0.1`、IP 地址或 `example.com` 占位域名）：

| 微信后台配置项 | 用途 | 对应前端环境变量 | 协议要求 |
| :--- | :--- | :--- | :--- |
| **request 合法域名** | 商品目录、共享购物车、下单、微信支付/代付、订单与售后查询 | `VITE_API_BASE_URL` | `https://`（TLS 1.2+，不可带端口） |
| **uploadFile 合法域名** | 门店入驻资质图片、售后凭证、运费补偿凭证上传 | `VITE_API_BASE_URL` | `https://` |
| **socket 合法域名** | 总部配货与门店共享购物车实时同步 WebSocket | `VITE_WS_URL` | `wss://` |

### 构建前强校验
在 `miniapp-store/` 目录复制 `.env.production.example` 为 `.env.production` 并填入上述域名后，依次执行：
```bash
npm ci
npm run check:env
npm run type-check
npm run build:mp-weixin
```
