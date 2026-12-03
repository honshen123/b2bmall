import { defineStore } from 'pinia'
import { storeApi } from '@/api/store'
import type { StoreProfile } from '@/types/models'

export const useStoreInfoStore = defineStore('storeInfo', {
  state: () => ({
    profile: null as StoreProfile | null,
    loading: false
  }),
  getters: {
    isApproved: (state) => state.profile?.audit_status === 'APPROVED',
    storeName: (state) => state.profile?.store_name || '未认证门店'
  },
  actions: {
    async fetchProfile() {
      this.loading = true
      try {
        this.profile = await storeApi.getProfile()
        return this.profile
      } finally {
        this.loading = false
      }
    },
    clear() {
      this.profile = null
    }
  }
})
