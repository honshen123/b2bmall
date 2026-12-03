export type SemanticTone = 'success' | 'warning' | 'error' | 'info' | 'neutral'

export interface StatusSpec {
  label: string
  tone: SemanticTone
}

/** 订单全生命周期统一语义状态 */
export const ORDER_STATUS_SPEC: Record<string, StatusSpec> = {
  PENDING_CONFIRM:   { label: '待确认',   tone: 'warning' },
  PENDING_PAY:       { label: '待付款',   tone: 'warning' },
  PAID_PENDING_SHIP: { label: '待出库',   tone: 'info' },
  ERP_SYNCING:       { label: 'ERP同步中', tone: 'info' },
  PARTIAL_SHIPPED:   { label: '部分发货', tone: 'info' },
  SHIPPED:           { label: '已发货',   tone: 'success' },
  PARTIAL_RECEIVED:  { label: '部分签收', tone: 'success' },
  COMPLETED:         { label: '已完成',   tone: 'success' },
  CANCELLED:         { label: '已取消',   tone: 'neutral' },
  CLOSED:            { label: '已关闭',   tone: 'neutral' }
}

/** 配货清单 8 态统一语义状态 */
export const PICKING_STATUS_SPEC: Record<string, StatusSpec> = {
  DRAFT:          { label: '草稿',       tone: 'neutral' },
  SUBMITTED:      { label: '已发布',     tone: 'info' },
  PUBLISHED:      { label: '已发布',     tone: 'info' },
  WAIT_RECONFIRM: { label: '门店确认中', tone: 'warning' },
  CONFIRMED:      { label: '门店已确认', tone: 'success' },
  WAIT_PAY:       { label: '待付款',     tone: 'warning' },
  PAID:           { label: '已付款',     tone: 'success' },
  CONVERTED:      { label: '已转订单',   tone: 'success' },
  ABNORMAL:       { label: '配货异常',   tone: 'error' },
  CANCELLED:      { label: '已取消',     tone: 'neutral' }
}

/** 聚水潭 ERP 同步 5 态统一语义状态 */
export const ERP_STATUS_SPEC: Record<string, StatusSpec> = {
  SUCCESS:          { label: '成功',     tone: 'success' },
  RUNNING:          { label: '处理中',   tone: 'info' },
  PROCESSING:       { label: '处理中',   tone: 'info' },
  FAILED:           { label: '失败',     tone: 'error' },
  PENDING:          { label: '等待重试', tone: 'warning' },
  TIMEOUT_VERIFY:   { label: '等待重试', tone: 'warning' },
  MANUAL_INTERVENE: { label: '失败',     tone: 'error' },
  AUTH_ERROR:       { label: '授权异常', tone: 'error' }
}

export function resolveStatusSpec(status: string, group: 'order' | 'picking' | 'erp' = 'order'): StatusSpec {
  const dict = group === 'picking' ? PICKING_STATUS_SPEC : group === 'erp' ? ERP_STATUS_SPEC : ORDER_STATUS_SPEC
  return dict[status] || { label: status || '-', tone: 'neutral' }
}
