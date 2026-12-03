import { request } from '@/utils/request'
import type { LogisticsTrace, OrderPackage } from '@/types/models'

export const logisticsApi = {
  /** 扫码/手输运单号查询：后端强制校验 JWT 门店隔离，仅返回本店待收货包裹 */
  scanTrackingNo(trackingNo: string) {
    return request<{ matched: boolean; packages: OrderPackage[]; message?: string }>({
      url: '/api/v1/miniapp/logistics/scan',
      data: { tracking_no: trackingNo }
    })
  },
  getOrderShipments(orderId: number) {
    return request<{ batches: Array<Record<string, unknown>>; packages: OrderPackage[] }>({
      url: `/api/v1/miniapp/orders/${orderId}/shipments`
    })
  },
  getPackageTraces(packageId: number) {
    return request<{ package: OrderPackage; traces: LogisticsTrace[] }>({
      url: `/api/v1/miniapp/packages/${packageId}/traces`
    })
  },
  confirmPackageReceive(packageId: number) {
    return request<null>({
      url: `/api/v1/miniapp/packages/${packageId}/confirm-receive`,
      method: 'POST',
      idempotent: true
    })
  }
}
