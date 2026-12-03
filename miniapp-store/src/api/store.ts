import { request } from '@/utils/request'
import type { StoreAddress, StoreProfile } from '@/types/models'

export const storeApi = {
  getProfile() {
    return request<StoreProfile>({ url: '/api/v1/miniapp/store/profile' })
  },
  applyStore(payload: {
    store_name: string
    contact_name: string
    contact_mobile: string
    province: string
    city: string
    district: string
    address: string
    business_license_url: string
  }) {
    return request<StoreProfile>({
      url: '/api/v1/miniapp/store/apply',
      method: 'POST',
      data: payload,
      idempotent: true
    })
  },
  listAddresses() {
    return request<StoreAddress[]>({ url: '/api/v1/miniapp/addresses' })
  },
  createAddress(payload: Omit<StoreAddress, 'id'>) {
    return request<StoreAddress>({ url: '/api/v1/miniapp/addresses', method: 'POST', data: payload })
  },
  updateAddress(id: number, payload: Partial<StoreAddress>) {
    return request<StoreAddress>({ url: `/api/v1/miniapp/addresses/${id}`, method: 'PUT', data: payload })
  },
  deleteAddress(id: number) {
    return request<null>({ url: `/api/v1/miniapp/addresses/${id}`, method: 'DELETE' })
  }
}
