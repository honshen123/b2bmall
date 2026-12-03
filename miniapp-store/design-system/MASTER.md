# B2B Store Ordering Mini-Program — Design System (MASTER v3.2)

## 1. Visual Direction & Restraint Principles
- **Positioning**: Enterprise-grade Mobile B2B Wholesale Ordering Mall (Deep Sea Blue Minimalist).
- **Focal Point Discipline**: One dominant visual anchor per screen (Deep Sea Blue `#2457A7` HQ Picking Reminder on Home, tabular price hero on Detail/Cashier); surrounding surfaces stay calm (`#FFFFFF` cards on `#F5F7FA` canvas with `1rpx` `#EDF0F4` hairlines).
- **No Generic Decoration**: Zero marketing gradients, zero neon accents, zero emoji structural icons, zero layout-shifting press animations.

## 2. Color Tokens (`src/styles/tokens.scss`)
| Role | Token | Hex | Contrast / Usage |
| :--- | :--- | :--- | :--- |
| Brand Primary | `--ds-primary` | `#2457A7` | Primary CTA, active tab, HQ picking card (`>= 7.1:1` with `#FFFFFF`) |
| Brand Dark | `--ds-primary-dark` | `#183C78` | Active/pressed state |
| Brand Soft | `--ds-primary-soft` | `#EEF4FB` | Agreement/HQ badges, subtle highlight surface |
| Page Canvas | `--ds-bg-page` | `#F5F7FA` | Main scroll surface |
| Card Surface | `--ds-bg-card` | `#FFFFFF` | Product cards, order cards, fixed docks |
| Text Primary | `--ds-text-primary` | `#172033` | Titles, tabular prices (`>= 15.8:1` on `#FFFFFF`) |
| Text Secondary | `--ds-text-secondary` | `#556275` | Body specs, helper copy (`>= 6.1:1` on `#FFFFFF`, WCAG AA) |
| Text Muted | `--ds-text-muted` | `#8490A3` | Captions, placeholders, struck-through retail prices |
| Hairline Divider | `--ds-border` | `#EDF0F4` | Subtle structural separation |
| Semantic Success | `--ds-success` | `#16A36A` | Paid / in-stock / approved states |
| Semantic Warning | `--ds-warning` | `#D98218` | Pending audit / low stock / HQ replacement reconfirm |
| Semantic Error | `--ds-error` | `#DC3E42` | Out-of-stock / rejected / network error |

## 3. Typography & Layout Rhythm
- **Font Family**: System native (`-apple-system, BlinkMacSystemFont, 'PingFang SC', 'Microsoft YaHei', sans-serif`) with `font-variant-numeric: tabular-nums` (`.b2b-num`) on all prices, SKU counts, and order numbers.
- **Spacing Rhythm**: 4/8dp grid (`16px` / `32rpx` page horizontal gutter, `28rpx` card radius, `20rpx` vertical card gap).
- **Touch Targets & Safe Areas**: Primary CTAs `88rpx` (`44pt`), secondary buttons `84rpx`, stepper hit targets `68×68rpx`, fixed bottom docks padded with `env(safe-area-inset-bottom)`.

## 4. Unified Linear Vector Icon System (`src/components/DsIcon.vue`)
- Consistent `1.75px` stroke width, round caps/joins, token-sized (`sm: 32rpx`, `md: 40rpx`, `lg: 56rpx`), rendered natively in WeChat Mini-Program via SVG Data URI `<image>`.
- Replaces all structural emojis in `PageState.vue` and shared UI chrome.

## 5. Non-Negotiable B2B Guardrails
- **Unapproved Store Price Lock**: `!storeStore.isApproved` strictly renders `retail_price` only across `PriceDisplay.vue`, `ProductCard.vue`, `home/index.vue`, `category/index.vue`, `product/detail.vue`, and `mine/index.vue`.
- **5-Tab Navigation**: `首页 / 商品分类 / 配货清单 / 订单 / 我的` (`switchTab` / `navigateTo` strictly aligned across all 22 pages).
- **Reduced Motion**: `@media (prefers-reduced-motion: reduce)` disables skeleton pulse and modal scale animations.
