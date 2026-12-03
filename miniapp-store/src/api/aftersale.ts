import { request } from '@/utils/request'
import type { AfterSaleRecord, FreightCompRecord, PaginatedData } from '@/types/models'

export const aftersaleApi = {
  list(params: { page?: number; page_size?: number }) {
    return request<PaginatedData<AfterSaleRecord>>({ url: '/api/v1/miniapp/after-sales', data: params as Record<string, unknown> })
  },
  detail(id: number) {
    return request<AfterSaleRecord & { items: Array<Record<string, unknown>>; logs: Array<Record<string, unknown>> }>({
      url: `/api/v1/miniapp/after-sales/${id}`
    })
  },
  apply(payload: {
    order_id: number
    after_sale_type: 'REFUND_ONLY' | 'RETURN_REFUND' | 'EXCHANGE' | 'RESEND'
    reason_type: string
    reason_detail: string
    evidence_urls: string[]
    items: Array<{ order_item_id: number; qty: number }>
  }) {
    return request<AfterSaleRecord>({
      url: '/api/v1/miniapp/after-sales',
      method: 'POST',
      data: payload,
      idempotent: true
    })
  },
  submitReturnExpress(id: number, logisticsCompany: string, trackingNo: string) {
    return request<null>({
      url: `/api/v1/miniapp/after-sales/${id}/return-express`,
      method: 'POST',
      data: { logistics_company: logisticsCompany, tracking_no: trackingNo }
    })
  },
  listFreightComps(params: { page?: number; page_size?: number }) {
    return request<PaginatedData<FreightCompRecord>>({
      url: '/api/v1/miniapp/freight-compensations',
      data: params as Record<string, unknown>
    })
  },
  applyFreightComp(payload: { after_sale_id: number; amount: string; reason: string; voucher_urls: string[] }) {
    return request<FreightCompRecord>({
      url: '/api/v1/miniapp/freight-compensations',
      method: 'POST',
      data: payload,
      idempotent: true
    })
  }
}
