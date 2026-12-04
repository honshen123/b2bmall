export interface StatusMeta {
  label: string
  color: string
  bg: string
}

export const ORDER_STATUS_MAP: Record<string, StatusMeta> = {
  PENDING_PAY: { label: '待支付', color: '#D97706', bg: '#FEF3C7' },
  PAID_PENDING_SHIP: { label: '待发货', color: '#1D4ED8', bg: '#DBEAFE' },
  PARTIAL_SHIPPED: { label: '部分发货', color: '#0369A1', bg: '#E0F2FE' },
  SHIPPED: { label: '已发货', color: '#0F766E', bg: '#CCFBF1' },
  PARTIAL_RECEIVED: { label: '部分签收', color: '#047857', bg: '#D1FAE5' },
  COMPLETED: { label: '已完成', color: '#059669', bg: '#ECFDF5' },
  CANCELLED: { label: '已取消', color: '#64748B', bg: '#F1F5F9' },
  CLOSED: { label: '已关闭', color: '#64748B', bg: '#F1F5F9' }
}

export const AFTERSALE_STATUS_MAP: Record<string, StatusMeta> = {
  PENDING_AUDIT: { label: '待总部审核', color: '#D97706', bg: '#FEF3C7' },
  WAIT_RETURN_SHIP: { label: '待寄回退货', color: '#1D4ED8', bg: '#DBEAFE' },
  RETURN_SHIPPED: { label: '退货在途', color: '#0369A1', bg: '#E0F2FE' },
  REFUNDING: { label: '退款处理中', color: '#7C3AED', bg: '#EDE9FE' },
  COMPLETED: { label: '售后完成', color: '#059669', bg: '#ECFDF5' },
  REJECTED: { label: '审核驳回', color: '#DC2626', bg: '#FEE2E2' }
}

export function getOrderStatusMeta(status: string): StatusMeta {
  return ORDER_STATUS_MAP[status] || { label: status || '未知状态', color: '#475569', bg: '#F1F5F9' }
}
