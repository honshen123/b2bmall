import { defineStore } from 'pinia'
import type { StoreSummary } from '@/types/models'
import { hqWsClient } from '@/utils/wsClient'

/**
 * 总部当前操作门店上下文（严格防串店核心）
 * 切换门店时递增 switchEpoch 并通知 WebSocket 切换房间
 */
export const useActiveStoreStore = defineStore('activeStore', {
  state: () => ({
    current: null as StoreSummary | null,
    switchEpoch: 0
  }),
  getters: {
    storeId: (s) => s.current?.id || 0,
    hasStore: (s) => Boolean(s.current?.id)
  },
  actions: {
    hydrate() {
      const saved = uni.getStorageSync('hq_active_store') as StoreSummary | null
      if (saved?.id) {
        this.current = saved
        hqWsClient.connect(saved.id)
      }
    },
    selectStore(store: StoreSummary) {
      this.switchEpoch += 1
      this.current = store
      uni.setStorageSync('hq_active_store', store)
      hqWsClient.connect(store.id)
    }
  }
})
