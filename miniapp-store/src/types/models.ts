export interface ApiEnvelope<T = unknown> {
  code: number
  message: string
  data: T
  request_id?: string
}

export interface PaginatedData<T> {
  list: T[]
  total: number
  page: number
  page_size: number
}

export interface UserInfo {
  id: number
  mobile: string
  nickname: string
  avatar_url?: string
  store_id: number
  role: string
}

export interface StoreProfile {
  id: number
  store_code: string
  store_name: string
  contact_name: string
  contact_mobile: string
  province: string
  city: string
  district: string
  address: string
  business_license_url?: string
  audit_status: 'PENDING' | 'APPROVED' | 'REJECTED' | 'NOT_APPLIED'
  audit_remark?: string
  level_name?: string
  default_warehouse_id: number
  warehouse_name?: string
}

export interface CategoryItem {
  id: number
  parent_id: number
  name: string
  icon_url?: string
  children?: CategoryItem[]
}

export interface ProductSku {
  id: number
  product_id: number
  sku_code: string
  sku_name: string
  spec_text: string
  image_url?: string
  retail_price: string
  wholesale_price: string
  final_price: string
  price_source: 'AGREEMENT' | 'WHOLESALE'
  available_qty: number
  min_order_qty: number
  case_pack_qty: number
  is_whole_case_only: number
  unit: string
  status: number
}

export interface ProductItem {
  id: number
  category_id: number
  spu_code: string
  name: string
  subtitle?: string
  cover_image: string
  images?: string[]
  description?: string
  retail_price: string
  wholesale_price: string
  final_price: string
  price_source: 'AGREEMENT' | 'WHOLESALE'
  total_available_qty: number
  min_order_qty: number
  case_pack_qty: number
  is_whole_case_only: number
  unit: string
  skus?: ProductSku[]
}

export interface CartItem {
  id: number
  cart_id: number
  sku_id: number
  product_id: number
  product_name: string
  sku_name: string
  spec_text: string
  cover_image: string
  qty: number
  unit_price: string
  retail_price: string
  price_source: 'AGREEMENT' | 'WHOLESALE'
  available_qty: number
  min_order_qty: number
  case_pack_qty: number
  is_whole_case_only: number
  is_out_of_stock: boolean
  price_changed?: boolean
  checked?: boolean
}

export interface PickingListItem {
  id: number
  picking_list_id: number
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
  is_replaced: number
  replaced_from_sku_name?: string
  is_out_of_stock: boolean
}

export interface PickingList {
  id: number
  list_no: string
  store_id: number
  version: number
  status: 'DRAFT' | 'SUBMITTED' | 'WAIT_RECONFIRM' | 'CONFIRMED' | 'CONVERTED'
  need_reconfirm: boolean
  created_by_name?: string
  remark?: string
  total_amount: string
  items: PickingListItem[]
  updated_at: string
}

export interface StoreAddress {
  id: number
  receiver_name: string
  receiver_mobile: string
  province: string
  city: string
  district: string
  address: string
  is_default: number
}

export interface OrderItem {
  id: number
  order_id: number
  sku_id: number
  product_name: string
  sku_name: string
  spec_text: string
  product_image: string
  qty: number
  unit_price: string
  retail_price?: string
  subtotal_amount: string
}

export interface OrderRecord {
  id: number
  order_no: string
  store_id: number
  order_status: string
  pay_status: number
  pay_mode?: string
  goods_amount: string
  discount_amount: string
  freight_amount: string
  payable_amount: string
  dispatch_batch_date?: string
  is_after_cutoff?: number
  pay_expire_at?: string
  paid_at?: string
  created_at: string
  receiver_name: string
  receiver_mobile: string
  receiver_province: string
  receiver_city: string
  receiver_district: string
  receiver_address: string
  buyer_remark?: string
  erp_order_id?: string
  items: OrderItem[]
}

export interface LogisticsTrace {
  id: number
  trace_time: string
  trace_status: string
  trace_desc: string
}

export interface OrderPackage {
  id: number
  order_id: number
  order_no?: string
  logistics_code: string
  logistics_company: string
  tracking_no: string
  package_status: 'IN_TRANSIT' | 'RECEIVED'
  shipped_at: string
  received_at?: string
  traces?: LogisticsTrace[]
}

export interface AfterSaleRecord {
  id: number
  after_sale_no: string
  order_id: number
  order_no: string
  after_sale_type: 'REFUND_ONLY' | 'RETURN_REFUND' | 'EXCHANGE' | 'RESEND'
  after_sale_status: string
  audit_status: string
  apply_refund_amount: string
  approved_refund_amount: string
  reason_type: string
  reason_detail: string
  return_logistics_company?: string
  return_tracking_no?: string
  created_at: string
}

export interface FreightCompRecord {
  id: number
  comp_no: string
  after_sale_id: number
  order_no: string
  amount: string
  payout_status: string
  payout_channel?: string
  payout_tx_no?: string
  voucher_url?: string
  reason: string
  created_at: string
}
