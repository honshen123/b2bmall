# B2B Supply Chain PC Admin — Design System (MASTER v3.0)

## 1. Visual Direction
- **Identity**: Premium Enterprise ERP / Supply Chain BI Console (unified with WeChat Mini-Program v3.2 & HQ H5 v3.0).
- **Layout Architecture**: Deep Navy Collapsible Sidebar (`#0F1E3A`) + Clean White Topbar & Multi-Tab Strip + Cool Gray Canvas (`#F4F6F9`) + Crisp Hairline White Business Cards (`#FFFFFF`).

## 2. Color Tokens (`src/styles/tokens.scss`)
- Brand Primary: `#2457A7` | Dark: `#173B70` | Accent: `#4F83C8` | Soft/Tint: `#EEF4FB`
- Sidebar: `#0F1E3A` (Submenu `#0B162B`, Active `#2457A7`)
- Surfaces: Page `#F4F6F9` | Card `#FFFFFF` | Subtle `#F7F9FC` | Border `#E7EBF2`
- Typography: Primary `#172033` | Secondary `#667085` | Muted `#98A2B3` | Tabular numerals `.b2b-num`
- Semantic: Success `#16A36A` | Warning `#E9A23B` | Danger `#DC4C4C`

## 3. Shared Component Contract (`src/components/`)
- `DsPageHeader.vue`, `DsKpiCard.vue` (with optional trend pill), `DsDataTable.vue` (responsive scroll), `DsFilterBar.vue` (with optional collapsible `#more` slot), `DsStatusTag.vue`, `DsDetailDrawer.vue`.

## 4. Responsive & Accessibility Floor
- Verified layout grids across `1920×1080`, `1600×900`, `1440×900`, `1366×768`, and `1280×800`.
- All Element Plus overrides and ECharts series use unified Deep Sea Blue `#2457A7` palette; respects `prefers-reduced-motion: reduce`.
