import { request } from '@/utils/request'
import type { CartItem, PickingList } from '@/types/models'

export interface CartSnapshot {
  cart_id: number
  version: number
  items: CartItem[]
  total_qty: number
  total_amount: string
  has_out_of_stock: boolean
}

export const cartApi = {
  getCart() {
    return request<CartSnapshot>({ url: '/api/v1/shared/cart' })
  },
  syncCheck(clientVersion: number) {
    return request<{ changed: boolean; version: number; cart?: CartSnapshot }>({
      url: '/api/v1/shared/cart/sync',
      data: { client_version: clientVersion, version: clientVersion },
      silentError: true
    })
  },
  batchAdd(items: Array<{ sku_id: number; qty: number }>) {
    return request<CartSnapshot>({
      url: '/api/v1/shared/cart/batch-add',
      method: 'POST',
      data: { items },
      idempotent: true
    })
  },
  updateItem(itemId: number, qty: number, version: number) {
    return request<CartSnapshot>({
      url: `/api/v1/shared/cart/items/${itemId}`,
      method: 'PUT',
      data: { qty, expected_version: version, version }
    })
  },
  removeItem(itemId: number, version: number) {
    return request<CartSnapshot>({
      url: `/api/v1/shared/cart/items/${itemId}`,
      method: 'DELETE',
      data: { expected_version: version, version }
    })
  },
  listPickingLists() {
    return request<PickingList[]>({ url: '/api/v1/miniapp/picking-lists' })
  },
  getPickingDetail(id: number) {
    return request<PickingList>({ url: `/api/v1/miniapp/picking-lists/${id}` })
  },
  adjustPickingItem(listId: number, itemId: number, qty: number, version: number) {
    return request<PickingList>({
      url: `/api/v1/miniapp/picking-lists/${listId}/items/${itemId}`,
      method: 'PUT',
      data: { qty, expected_version: version, version }
    })
  },
  removePickingItem(listId: number, itemId: number, version: number) {
    return request<PickingList>({
      url: `/api/v1/miniapp/picking-lists/${listId}/items/${itemId}`,
      method: 'DELETE',
      data: { expected_version: version, version }
    })
  },
  confirmPickingReplacement(listId: number, version: number) {
    return request<PickingList>({
      url: `/api/v1/miniapp/picking-lists/${listId}/confirm-replacement`,
      method: 'POST',
      data: { expected_version: version, version },
      idempotent: true
    })
  }
}
