# B2B 供应链商城构建与依赖清单（v12）

## 1. 交付环境工具链版本
- **Node.js**：`v18.20.4`
- **npm**：`9.2.0`
- **PHP / Composer（目标生产要求）**：`PHP 8.3` + `Composer 2.x`（本交付沙盒未安装 PHP/Composer，故 `backend/composer.lock` 需在目标 PHP 8.3 构建机执行 `composer update --no-interaction` 后提交锁定）

## 2. 前端依赖锁文件清单（已随 v12 工程包交付，支持 `npm ci` 可复现构建）

| 锁文件路径 | 文件大小 | SHA-256 校验值 |
| :--- | :--- | :--- |
| `admin-pc/package-lock.json` | `79224 B` | `2cbe8d9d6ed79ab84e044a11fc07bb98df77807f2cc0bab6179279a96b6fc7d3` |
| `h5-hq-picking/package-lock.json` | `224277 B` | `6416b14a189823b64bc525521af0bfe3bd9d4860525267f5ae94ce4de49b42cc` |
| `miniapp-store/package-lock.json` | `269054 B` | `11f2b7cbfa372f17e2f1045b5209b7836d3ccfc2edfd597bae371cef34bfab3d` |

## 3. 已验证构建记录（当前交付沙盒）
- `admin-pc`：`vue-tsc --noEmit && vite build` — 通过（0 errors）
- `h5-hq-picking`：`vue-tsc --noEmit && uni build` — 通过（0 errors）
- `miniapp-store`：`vue-tsc --noEmit && uni build -p mp-weixin` — 通过（0 errors）

## 4. 视觉截图与目标环境独立复测说明
- 15 张页面截图已随本包内置于 `docs/screenshots_v10/`（01–15）。
- **如实标注**：因当前沙盒容器 Chromium 策略限制环回地址访问且无微信开发者工具，`docs/screenshots_v10/` 截图系通过 Chromium Headless CDP 同步最新页面模板与实拍商品图生成；正式上线前需在目标测试环境完成：
  1. 目标机 `composer update && composer test:unit`（含 `RbacAndAuditSecurityTest` 与 `P1ReleaseContractTest`）及 `php database/migrate.php` 空库/重复/漂移实测；
  2. 目标机三端 `npm ci` 独立构建复测；
  3. 真实浏览器与微信开发者工具/真机对 15 个核心页面做最终视觉与联调验收（含 WebSocket 双端实时刷新、微信支付 0.01 元回调、聚水潭沙箱推单与回传）。
