import { defineStore } from 'pinia'
import { cartApi, type CartSnapshot } from '@/api/cart'

function syncCartTabBadge(qty: number) {
  try {
    if (qty > 0) {
      uni.setTabBarBadge({ index: 2, text: qty > 99 ? '99+' : String(qty) })
    } else {
      uni.removeTabBarBadge({ index: 2 })
    }
  } catch {
    // 非 TabBar 页面或未挂载时静默忽略
  }
}

export const useCartStore = defineStore('cart', {
  state: () => ({
    snapshot: null as CartSnapshot | null,
    loading: false
  }),
  getters: {
    totalQty: (state) => state.snapshot?.total_qty || 0,
    totalAmount: (state) => state.snapshot?.total_amount || '0.00',
    items: (state) => state.snapshot?.items || [],
    version: (state) => state.snapshot?.version || 0
  },
  actions: {
    syncBadge() {
      syncCartTabBadge(this.totalQty)
    },
    async fetchCart() {
      this.loading = true
      try {
        this.snapshot = await cartApi.getCart()
        syncCartTabBadge(this.totalQty)
        return this.snapshot
      } finally {
        this.loading = false
      }
    },
    async quickAdd(skuId: number, qty: number) {
      this.snapshot = await cartApi.batchAdd([{ sku_id: skuId, qty }])
      syncCartTabBadge(this.totalQty)
      uni.showToast({ title: '已加入采购购物车', icon: 'success' })
    }
  }
})
