export interface ApiEnvelope<T = unknown> {
  code: number
  message: string
  data: T
}

export interface Paginated<T> {
  list: T[]
  total: number
  page: number
  page_size: number
}

export interface HqStaff {
  id: number
  username: string
  real_name: string
  department?: string
}

export interface StoreSummary {
  id: number
  store_code: string
  store_name: string
  contact_name: string
  contact_mobile: string
  city?: string
  level_name?: string
  warehouse_name?: string
}

export interface CategoryItem {
  id: number
  name: string
}

export interface ProductSku {
  id: number
  sku_code: string
  sku_name: string
  spec_text: string
  final_price: string
  retail_price: string
  price_source: 'AGREEMENT' | 'WHOLESALE'
  available_qty: number
  min_order_qty: number
  case_pack_qty: number
  is_whole_case_only: number
  unit: string
}

export interface ProductItem {
  id: number
  name: string
  cover_image: string
  final_price: string
  retail_price: string
  price_source: 'AGREEMENT' | 'WHOLESALE'
  total_available_qty: number
  min_order_qty: number
  case_pack_qty: number
  is_whole_case_only: number
  unit: string
  skus?: ProductSku[]
}

export interface SharedCartItem {
  id: number
  sku_id: number
  product_id: number
  product_name: string
  sku_name: string
  spec_text: string
  cover_image: string
  qty: number
  unit_price: string
  available_qty: number
  min_order_qty: number
  case_pack_qty: number
  is_whole_case_only: number
  is_out_of_stock: boolean
}

export interface SharedCartSnapshot {
  cart_id: number
  store_id: number
  version: number
  items: SharedCartItem[]
  total_qty: number
  total_amount: string
  has_out_of_stock: boolean
}

export interface PickingListRecord {
  id: number
  list_no: string
  store_id: number
  version: number
  status: string
  need_reconfirm: boolean
  total_amount: string
  remark?: string
  created_at: string
  items: Array<{
    id: number
    sku_id: number
    product_name: string
    sku_name: string
    qty: number
    unit_price: string
    available_qty: number
    is_out_of_stock: boolean
    is_replaced: number
  }>
}
