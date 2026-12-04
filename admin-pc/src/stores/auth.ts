import { defineStore } from 'pinia'
import { adminApi } from '@/api/admin'

export interface AdminProfile {
  id: number
  username: string
  real_name: string
  is_super: number
  permissions: string[]
}

const PERM_ALIASES: Record<string, string[]> = {
  'store:update': ['store:edit'],
  'store:edit': ['store:update'],
  'store:toggle': ['store:edit', 'store:update'],
  'store:view': ['store:list'],
  'product:create': ['product:write'],
  'product:update': ['product:write'],
  'product:publish': ['product:write'],
  'product:write': ['product:create', 'product:update', 'product:publish'],
  'inventory:list': ['stock:list'],
  'inventory:adjust': ['stock:reconcile'],
  'inventory:logs': ['stock:logs'],
  'aftersale:receive': ['aftersale:warehouse_receive'],
  'aftersale:reject': ['aftersale:audit'],
  'aftersale:view': ['aftersale:list'],
  'product:view': ['product:list'],
  'order:view': ['order:list'],
  'order:erp_retry': ['erp:orders'],
  'erp:orders': ['order:erp_retry'],
  // 单向历史兼容（与后端 RbacPermissionMiddleware 严格一致，禁止反向越权）
  'erp:config': ['system:configs'],
  'inventory:sync': ['stock:reconcile']
}

export const useAdminAuthStore = defineStore('adminAuth', {
  state: () => ({
    token: localStorage.getItem('admin_access_token') || '',
    profile: null as AdminProfile | null
  }),
  getters: {
    isLoggedIn: (s) => Boolean(s.token),
    hasPerm: (s) => (code: string | string[]) => {
      if (!code || (Array.isArray(code) && code.length === 0)) return true
      if (s.profile?.is_super === 1) return true
      const owned = s.profile?.permissions || []
      const targets = Array.isArray(code) ? code : [code]
      return targets.some((t) => {
        if (owned.includes(t)) return true
        return (PERM_ALIASES[t] || []).some((alias) => owned.includes(alias))
      })
    }
  },
  actions: {
    async login(username: string, password: string) {
      const res = await adminApi.login(username, password)
      this.token = res.token
      localStorage.setItem('admin_access_token', res.token)
      await this.fetchProfile()
    },
    async fetchProfile() {
      this.profile = await adminApi.profile()
    },
    async logout() {
      try { await adminApi.logout() } finally {
        this.token = ''
        this.profile = null
        localStorage.removeItem('admin_access_token')
      }
    }
  }
})
