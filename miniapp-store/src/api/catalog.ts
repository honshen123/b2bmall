import { request } from '@/utils/request'
import type { CategoryItem, PaginatedData, ProductItem } from '@/types/models'

export const catalogApi = {
  listCategories() {
    return request<CategoryItem[]>({ url: '/api/v1/miniapp/categories' })
  },
  listProducts(params: {
    category_id?: number
    keyword?: string
    sort?: string
    page?: number
    page_size?: number
  }) {
    return request<PaginatedData<ProductItem>>({
      url: '/api/v1/miniapp/products',
      method: 'GET',
      data: params as Record<string, unknown>
    })
  },
  getProductDetail(id: number) {
    return request<ProductItem>({ url: `/api/v1/miniapp/products/${id}` })
  }
}
