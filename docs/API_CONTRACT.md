# B2B 供应链门店订货商城 — 统一前后端 API 契约规范 (v1)

> 适用范围：`backend/route/v1.php`、`admin-pc/src/api`、`h5-hq-picking/src/api`、`miniapp-store/src/api`  
> 基础路径：`/api/v1`  
> 认证方式：`Authorization: Bearer <JWT_TOKEN>`  
> 路由对齐核查：三端共 **111** 个前端调用端点（PC 后台 59、门店小程序 38、总部 H5 14），与后端 `route/v1.php` **100% 匹配（缺失路由 0 个）**。

---

## 1. 统一响应体与业务状态码

```json
{
  "code": 0,
  "message": "ok",
  "data": {},
  "trace_id": "req_..."
}
```

| HTTP 状态码 | 业务 `code` | 含义 | 前端处理 |
| --- | --- | --- | --- |
| 200 | `0` | 成功 | 解包 `data` |
| 401 | `40100` / `40101` | Token 缺失或过期 | 清理本地 Token 并跳转登录页 |
| 403 | `40301` | 无 RBAC 权限或门店未审核通过 | 拦截操作并提示审核/权限状态 |
| 409 | `40901` | 共享购物车版本冲突 (`CART_VERSION_CONFLICT`) | 提示并拉取最新购物车快照 |
| 422 | `42200` | 参数校验失败 / 库存不足 / 未达起订量 | 展示 `message` 精确提示 |

---

## 2. 三端登录与 Token 结构（已统一修复）

所有三端登录接口均统一返回扁平 `token` 字符串（兼容 `access_token`）、`token_type` 与 `expires_in`：

### 2.1 PC 管理后台 & 总部 H5 配货端
- `POST /api/v1/admin/auth/login`
- `POST /api/v1/h5/auth/login`

```json
{
  "token": "eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9...",
  "access_token": "eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9...",
  "token_type": "Bearer",
  "expires_in": 28800,
  "admin": { "id": 1, "username": "superadmin", "real_name": "超级管理员", "is_super": 1 },
  "user": { "id": 1, "username": "superadmin", "real_name": "超级管理员", "is_super": 1 }
}
```

### 2.2 门店小程序登录与微信手机号绑定 (`bind_ticket`)
1. `POST /api/v1/miniapp/auth/wx-login`（入参：`{ "code": "<wx.login code>" }`）
   - 已绑定手机号：直接返回 `{ token, access_token, token_type, expires_in, need_bind_mobile: false, user }`。
   - 未绑定手机号：返回 `{ need_bind_mobile: true, bind_ticket: "<ticket>" }`。
2. `POST /api/v1/miniapp/auth/wx-bind-mobile`
   - 入参：`{ "bind_ticket": "<ticket>", "phone_code": "<button open-type=getPhoneNumber code>" }`
   - 返回：与已绑定登录结构一致。

---

## 3. 双端共享购物车契约（小程序 ↔ 总部 H5 实时同步）

涉及接口：
- 门店小程序：`GET /miniapp/cart`、`POST /miniapp/cart/items`、`PUT /miniapp/cart/items/:skuId`、`DELETE /miniapp/cart/items/:skuId`、`POST /miniapp/cart/sync`
- 总部 H5：`GET /h5/stores/:storeId/cart`、`POST /h5/stores/:storeId/cart/items`、`PUT /h5/stores/:storeId/cart/items/:skuId`、`DELETE /h5/stores/:storeId/cart/items/:skuId`、`POST /h5/stores/:storeId/cart/sync`

### 3.1 乐观锁请求参数
- 写操作（增/改/删/发布）必须携带：`expected_version`（后端同时兼容旧参数 `version`）。
- 增量同步（`/sync`）必须携带：`client_version`（后端同时兼容 `version`）。
- 门店操作由 JWT 中 `store_id` 强制隔离；总部 H5 通过路由 `:storeId` 并校验操作员所属门店权限，防止跨店串货。

### 3.2 购物车响应结构（核心字段）
```json
{
  "cart_id": 102,
  "store_id": 18,
  "version": 14,
  "cart_version": 14,
  "total_qty": 36,
  "checked_qty": 36,
  "total_amount": "1840.00",
  "checked_amount": "1840.00",
  "has_out_of_stock": false,
  "items": [
    {
      "sku_id": 501,
      "product_id": 88,
      "product_name": "精品意式拼配咖啡豆",
      "sku_name": "500g/袋 · 中深烘",
      "spec_name": "500g/袋 · 中深烘",
      "spec_text": "500g/袋 · 中深烘",
      "cover_image": "https://cdn.example.com/sku501.jpg",
      "image": "https://cdn.example.com/sku501.jpg",
      "qty": 12,
      "checked": true,
      "unit_price": "24.50",
      "current_unit_price": "24.50",
      "retail_price": "38.00",
      "line_amount": "294.00",
      "available_qty": 150,
      "min_order_qty": 1,
      "case_pack_qty": 12,
      "is_whole_case_only": 0
    }
  ]
}
```

---

## 4. 商品目录与 SKU 价格隔离契约

涉及接口：`GET /miniapp/products`、`GET /miniapp/products/:id`、`GET /h5/products`

- 图片字段：同时输出 `main_image` 与 `cover_image`。
- SKU 规格字段：同时输出 `sku_name`、`spec_name`、`spec_text`。
- 价格与权限隔离规则（严格后端执行）：
  - **已审核门店 (`audit_status = APPROVED`)**：返回 `retail_price`、`wholesale_price`、`final_price`（按门店等级协议价或批发价计算）。
  - **未审核/访客门店**：强制 `wholesale_price = null`，`final_price = retail_price`，禁止下发任何底价/批发价字段。
- 库存与包装字段：`total_available_qty`、`min_order_qty`、`case_pack_qty`、`is_whole_case_only`。

---

## 5. 订单结算与创建契约

涉及接口：`POST /miniapp/orders/preview`、`POST /miniapp/orders`

请求字段（后端 `OrderController::normalizeOrderPayload` 自动兼容映射）：
- `order_source`：枚举 `STORE_CART` | `HQ_PICKING` | `DIRECT_BUY`（兼容前端 `source_type: "CART"` 自动映射为 `STORE_CART`）。
- `picking_version`：总部配货单/购物车版本号（兼容 `picking_list_version`）。
- `store_remark`：门店留言（兼容 `buyer_remark`）。
- `address_id`：收货地址 ID。
- `items`：下单明细 `[{ "sku_id": 501, "qty": 12 }]`。
- `idempotency_key`：防重提交幂等键（建议请求头 `X-Idempotency-Key` 或 Body 字段传入）。

---

## 6. 回调与实时通信契约

- 微信支付回调：`POST /api/v1/webhooks/wechat/pay`（校验 `Wechatpay-Timestamp`、`Wechatpay-Nonce`、`Wechatpay-Signature`、`Wechatpay-Serial` 并 AES-256-GCM 解密）
- 微信退款回调：`POST /api/v1/webhooks/wechat/refund`
- 聚水潭消息回传：`POST /api/v1/webhooks/jushuitan/message`（MD5 签名 + IP 白名单可选校验）
- WebSocket 实时同步：`wss://<domain>/ws?token=<JWT>`（监听 Redis Pub/Sub `b2b_mall:ws:broadcast` 实现 H5 与小程序购物车秒级同步）
