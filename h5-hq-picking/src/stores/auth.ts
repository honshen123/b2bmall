import { defineStore } from 'pinia'
import { h5Api } from '@/api/h5'
import type { HqStaff } from '@/types/models'

export const useHqAuthStore = defineStore('hqAuth', {
  state: () => ({
    token: '' as string,
    staff: null as (HqStaff & { is_super?: number; permissions?: string[]; role_codes?: string[] }) | null
  }),
  getters: {
    isLoggedIn: (s) => Boolean(s.token && s.staff),
    hasPerm: (s) => (code: string) => {
      if (!code) return true
      if (!s.staff) return false
      if (Number(s.staff.is_super) === 1) return true
      const perms = s.staff.permissions
      // 若登录态返回细粒度权限数组则严格按数组校验；兼容老版本未返回数组时放行基础配货项
      if (Array.isArray(perms) && perms.length > 0) {
        return perms.includes(code)
      }
      return ['h5:store:view', 'h5:product:view', 'h5:cart:edit', 'h5:picking:publish', 'h5:picking:history'].includes(code)
    }
  },
  actions: {
    hydrate() {
      this.token = (uni.getStorageSync('hq_h5_token') as string) || ''
      this.staff = (uni.getStorageSync('hq_h5_staff') as (HqStaff & { is_super?: number; permissions?: string[] }) | null) || null
    },
    async login(username: string, password: string) {
      const res = await h5Api.login(username, password)
      this.token = res.token
      this.staff = res.user
      uni.setStorageSync('hq_h5_token', res.token)
      uni.setStorageSync('hq_h5_staff', res.user)
    },
    async logout() {
      try { await h5Api.logout() } finally {
        this.token = ''
        this.staff = null
        uni.removeStorageSync('hq_h5_token')
        uni.removeStorageSync('hq_h5_staff')
        uni.removeStorageSync('hq_active_store')
      }
    }
  }
})
