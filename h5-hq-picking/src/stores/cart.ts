import { defineStore } from 'pinia'
import { h5Api } from '@/api/h5'
import type { SharedCartSnapshot } from '@/types/models'
import type { SyncState } from '@/components/DsSyncStatus.vue'
import { useActiveStoreStore } from './activeStore'

function formatNowTime() {
  const d = new Date()
  const hh = String(d.getHours()).padStart(2, '0')
  const mm = String(d.getMinutes()).padStart(2, '0')
  const ss = String(d.getSeconds()).padStart(2, '0')
  return `${hh}:${mm}:${ss}`
}

/** 整数分精确求和，杜绝浮点误差与明细/底部总额不一致 */
export function calcCartTotalCents(items: Array<{ unit_price: string | number; qty: number }>): number {
  return items.reduce((sum, item) => {
    const unitCents = Math.round(Number(item.unit_price || 0) * 100)
    const qty = Math.max(0, Math.floor(Number(item.qty || 0)))
    return sum + unitCents * qty
  }, 0)
}

export function formatCentsToYuan(cents: number): string {
  return (cents / 100).toFixed(2)
}

/**
 * 总部配货共享购物车 Store（带 switchEpoch 竞态防串店校验 + 精确金额重算 + 真实同步状态追踪）
 */
export const useHqCartStore = defineStore('hqCart', {
  state: () => ({
    snapshot: null as SharedCartSnapshot | null,
    loading: false,
    syncStatus: 'idle' as SyncState,
    lastSyncAt: ''
  }),
  getters: {
    items: (s) => s.snapshot?.items || [],
    version: (s) => s.snapshot?.version || 0,
    totalQty: (s) => {
      const list = s.snapshot?.items || []
      if (list.length > 0) {
        return list.reduce((acc, i) => acc + Math.max(0, Number(i.qty || 0)), 0)
      }
      return s.snapshot?.total_qty || 0
    },
    totalAmount: (s) => {
      const list = s.snapshot?.items || []
      if (list.length > 0) {
        return formatCentsToYuan(calcCartTotalCents(list))
      }
      return s.snapshot?.total_amount || '0.00'
    }
  },
  actions: {
    reset() {
      this.snapshot = null
      this.syncStatus = 'idle'
      this.lastSyncAt = ''
    },
    markSyncing() {
      this.syncStatus = 'syncing'
    },
    markSynced(snap?: SharedCartSnapshot) {
      if (snap) this.snapshot = snap
      this.syncStatus = 'synced'
      this.lastSyncAt = formatNowTime()
    },
    markFailed(isNetwork = false) {
      this.syncStatus = isNetwork ? 'offline' : 'failed'
    },
    async fetchCart() {
      const active = useActiveStoreStore()
      if (!active.storeId) return null
      const epoch = active.switchEpoch
      const reqStoreId = active.storeId
      this.loading = true
      this.syncStatus = 'syncing'
      try {
        const res = await h5Api.getSharedCart(reqStoreId)
        if (active.switchEpoch !== epoch || active.storeId !== reqStoreId) return null
        this.snapshot = res
        this.syncStatus = 'synced'
        this.lastSyncAt = formatNowTime()
        return res
      } catch (e: unknown) {
        const msg = (e as Error)?.message || ''
        this.syncStatus = /网络|timeout|fail/i.test(msg) ? 'offline' : 'failed'
        throw e
      } finally {
        this.loading = false
      }
    }
  }
})
