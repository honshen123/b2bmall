# HQ Picking H5 Workbench — Design System (MASTER v3.0)

## 1. Product Positioning
- **Identity**: Enterprise Supply Chain Workbench / B2B Allocation Management (aligned with WeChat Mini-Program & PC Admin).
- **Efficiency First**: Designed for HQ allocation operators, not retail shoppers. Compact scannable product rows, direct numeric quantity input, immediate stock/MOQ guards, and explicit sync status pills.

## 2. Color Tokens (`src/styles/tokens.scss`)
- Brand Primary: `#2457A7` (`#183C78` dark, `#EEF4FB` soft)
- Page Canvas: `#F4F6F9` | Card Surface: `#FFFFFF` | Hairline Divider: `#E9EDF3`
- Text Primary: `#172033` | Text Secondary: `#556275` (WCAG AA `>= 6.1:1`) | Text Muted: `#8490A3`
- Semantic: Success `#16A36A`, Warning `#E9A23B`, Error `#DC4C4C`

## 3. Core Reusable Components
- `DsIcon.vue`: 1.75px linear SVG vector icons (zero structural emojis).
- `DsSyncStatus.vue`: Real-time HQ-to-MiniApp sync pill (`syncing` / `synced` + timestamp / `failed` + retry / `offline`).
- `DsQtyStepper.vue`: `66×66rpx` touch buttons + direct numeric input with MOQ/whole-case auto-alignment.
- `DsStateBlock.vue`, `DsBottomBar.vue`, `DsConfirmSheet.vue`, `DsKpiCard.vue`, `DsPageHeader.vue`, `DsAlertBanner.vue`, `ActiveStoreBanner.vue`.

## 4. Non-Negotiable Business & Security Guardrails
- Strict `X-Store-Id` + `switchEpoch` anti-cross-store isolation preserved.
- Explicit visual separation between **总部配货编辑 (HQ Draft/Synced)**, **门店确认订货 (Store Confirmed)**, and **门店支付正式订单 (Paid Order -> Jushuitan ERP)**.
- Safe-area bottom padding (`env(safe-area-inset-bottom)`) on all fixed docks and scroll containers.
