import { defineStore } from 'pinia'
import { orderApi } from '@/api/order'
import type { OrderRecord } from '@/types/models'

export const useOrderStore = defineStore('order', {
  state: () => ({
    currentOrder: null as OrderRecord | null,
    activeTabStatus: '' as string
  }),
  actions: {
    async fetchOrderDetail(id: number) {
      this.currentOrder = await orderApi.detail(id)
      return this.currentOrder
    },
    setActiveTab(status: string) {
      this.activeTabStatus = status
    }
  }
})
