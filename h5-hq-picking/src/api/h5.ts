import { h5Request } from '@/utils/request'
import type { CategoryItem, HqStaff, Paginated, PickingListRecord, ProductItem, SharedCartSnapshot, StoreSummary } from '@/types/models'

export const h5Api = {
  login(username: string, password: string) {
    return h5Request<{ token: string; user: HqStaff }>({
      url: '/api/v1/h5/auth/login',
      method: 'POST',
      data: { username, password },
      skipAuth: true
    })
  },
  logout() {
    return h5Request<null>({ url: '/api/v1/h5/auth/logout', method: 'POST' })
  },
  listStores(keyword = '') {
    return h5Request<Paginated<StoreSummary>>({
      url: '/api/v1/h5/stores',
      data: { keyword, page: 1, page_size: 50 }
    })
  },
  listCategories() {
    return h5Request<CategoryItem[]>({ url: '/api/v1/h5/categories' })
  },
  listStoreProducts(storeId: number, params: { category_id?: number; keyword?: string; page?: number; page_size?: number }) {
    return h5Request<Paginated<ProductItem>>({
      url: `/api/v1/h5/stores/${storeId}/products`,
      data: params as Record<string, unknown>
    })
  },
  // 共享购物车 API（强制携带 X-Store-Id，与小程序端完全共享同一份服务端数据）
  getSharedCart(storeId: number) {
    return h5Request<SharedCartSnapshot>({ url: '/api/v1/shared/cart', storeId })
  },
  batchAddCart(storeId: number, items: Array<{ sku_id: number; qty: number }>) {
    return h5Request<SharedCartSnapshot>({
      url: '/api/v1/shared/cart/batch-add',
      method: 'POST',
      data: { items },
      storeId,
      idempotent: true
    })
  },
  updateCartItem(storeId: number, itemId: number, qty: number, version: number) {
    return h5Request<SharedCartSnapshot>({
      url: `/api/v1/shared/cart/items/${itemId}`,
      method: 'PUT',
      data: { qty, expected_version: version, version },
      storeId
    })
  },
  removeCartItem(storeId: number, itemId: number, version: number) {
    return h5Request<SharedCartSnapshot>({
      url: `/api/v1/shared/cart/items/${itemId}`,
      method: 'DELETE',
      data: { expected_version: version, version },
      storeId
    })
  },
  listCartLogs(storeId: number) {
    return h5Request<Array<Record<string, unknown>>>({ url: '/api/v1/shared/cart/logs', storeId })
  },
  // 总部配货清单
  listPickingLists(storeId: number) {
    return h5Request<PickingListRecord[]>({ url: `/api/v1/h5/stores/${storeId}/picking-lists` })
  },
  submitPickingList(storeId: number, remark: string) {
    return h5Request<PickingListRecord>({
      url: `/api/v1/h5/stores/${storeId}/picking-lists`,
      method: 'POST',
      data: { remark },
      idempotent: true
    })
  },
  replacePickingItem(storeId: number, listId: number, itemId: number, newSkuId: number, newQty: number) {
    return h5Request<PickingListRecord>({
      url: `/api/v1/h5/stores/${storeId}/picking-lists/${listId}/items/${itemId}/replace`,
      method: 'POST',
      data: { new_sku_id: newSkuId, new_qty: newQty },
      idempotent: true
    })
  },
  // 门店历史订单、售后与采购统计
  listStoreOrders(storeId: number, page = 1) {
    return h5Request<Paginated<Record<string, unknown>>>({
      url: `/api/v1/h5/stores/${storeId}/orders`,
      data: { page, page_size: 20 }
    })
  },
  listStoreAfterSales(storeId: number, page = 1) {
    return h5Request<Paginated<Record<string, unknown>>>({
      url: `/api/v1/h5/stores/${storeId}/after-sales`,
      data: { page, page_size: 20 }
    })
  },
  getStoreStats(storeId: number) {
    return h5Request<Record<string, unknown>>({ url: `/api/v1/h5/stores/${storeId}/stats` })
  },
  withdrawPickingList(storeId: number, listId: number, version: number, reason = '总部撤回重新配货') {
    return h5Request<any>({
      url: `/api/v1/h5/stores/${storeId}/picking-lists/${listId}/withdraw`,
      method: 'POST',
      data: { version, reason }
    })
  },
  listPickingLogs(storeId: number, listId: number) {
    return h5Request<Array<Record<string, unknown>>>({
      url: `/api/v1/h5/stores/${storeId}/picking-lists/${listId}/logs`,
      method: 'GET'
    })
  }
}
