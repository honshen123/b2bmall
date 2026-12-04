import { request } from '@/utils/request'
import type { OrderRecord, PaginatedData } from '@/types/models'

export const orderApi = {
  preview(payload: { source_type: 'CART' | 'PICKING_LIST'; cart_item_ids?: number[]; picking_list_id?: number; address_id?: number }) {
    return request<{
      goods_amount: string
      discount_amount: string
      freight_amount: string
      payable_amount: string
      dispatch_batch_date: string
      is_after_cutoff: number
      cutoff_time: string
      items: Array<Record<string, unknown>>
    }>({
      url: '/api/v1/miniapp/orders/preview',
      method: 'POST',
      data: {
        ...payload,
        order_source: payload.source_type === 'CART' ? 'STORE_CART' : payload.source_type
      }
    })
  },
  create(payload: {
    source_type: 'CART' | 'PICKING_LIST'
    cart_item_ids?: number[]
    picking_list_id?: number
    picking_list_version?: number
    address_id: number
    buyer_remark?: string
  }) {
    return request<OrderRecord>({
      url: '/api/v1/miniapp/orders',
      method: 'POST',
      data: {
        ...payload,
        order_source: payload.source_type === 'CART' ? 'STORE_CART' : payload.source_type,
        picking_version: payload.picking_list_version,
        store_remark: payload.buyer_remark
      },
      idempotent: true
    })
  },
  list(params: { status?: string; page?: number; page_size?: number }) {
    return request<PaginatedData<OrderRecord>>({ url: '/api/v1/miniapp/orders', data: params as Record<string, unknown> })
  },
  detail(id: number) {
    return request<OrderRecord>({ url: `/api/v1/miniapp/orders/${id}` })
  },
  cancel(id: number, reason: string) {
    return request<null>({ url: `/api/v1/miniapp/orders/${id}/cancel`, method: 'POST', data: { reason }, idempotent: true })
  },
  initiateWxPay(orderId: number, wxCode: string) {
    return request<{
      out_trade_no: string
      pay_params: { timeStamp: string; nonceStr: string; package: string; signType: 'RSA'; paySign: string }
    }>({
      url: '/api/v1/miniapp/payments/wx-miniapp',
      method: 'POST',
      data: { order_id: orderId, wx_code: wxCode },
      idempotent: true
    })
  },
  queryPaymentStatus(outTradeNo: string) {
    return request<{ out_trade_no: string; pay_status: string; order_status: string; paid_at?: string }>({
      url: `/api/v1/miniapp/payments/${outTradeNo}/status`
    })
  },
  listPayments(params: { page?: number; page_size?: number }) {
    return request<PaginatedData<Record<string, unknown>>>({
      url: '/api/v1/miniapp/payments',
      data: params as Record<string, unknown>
    })
  },
  createProxyPay(orderId: number) {
    return request<{ token: string; share_path: string; expire_at: string; payable_amount: string }>({
      url: '/api/v1/miniapp/proxy-pay/create',
      method: 'POST',
      data: { order_id: orderId },
      idempotent: true
    })
  },
  inspectProxyPay(token: string) {
    return request<Record<string, unknown>>({
      url: `/api/v1/miniapp/proxy-pay/${token}`,
      skipAuth: true
    })
  },
  executeProxyPay(token: string, wxCode: string, payerNickname?: string) {
    return request<{
      out_trade_no: string
      pay_params: { timeStamp: string; nonceStr: string; package: string; signType: 'RSA'; paySign: string }
    }>({
      url: `/api/v1/miniapp/proxy-pay/${token}/pay`,
      method: 'POST',
      data: { wx_code: wxCode, payer_nickname: payerNickname || '' },
      skipAuth: true,
      idempotent: true
    })
  }
}
