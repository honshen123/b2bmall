import { defineStore } from 'pinia'
import { authApi, type LoginResult } from '@/api/auth'
import type { UserInfo } from '@/types/models'

export const useAuthStore = defineStore('auth', {
  state: () => ({
    token: '' as string,
    user: null as UserInfo | null
  }),
  getters: {
    isLoggedIn: (state) => Boolean(state.token && state.user)
  },
  actions: {
    hydrateFromStorage() {
      const token = uni.getStorageSync('b2b_access_token') as string
      const user = uni.getStorageSync('b2b_user_info') as UserInfo | null
      if (token) this.token = token
      if (user) this.user = user
    },
    applyLoginResult(res: LoginResult) {
      this.token = res.token
      this.user = res.user
      uni.setStorageSync('b2b_access_token', res.token)
      uni.setStorageSync('b2b_user_info', res.user)
    },
    async logout() {
      try {
        await authApi.logout()
      } finally {
        this.token = ''
        this.user = null
        uni.removeStorageSync('b2b_access_token')
        uni.removeStorageSync('b2b_user_info')
      }
    }
  }
})
