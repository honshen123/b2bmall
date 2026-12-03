import { request } from '@/utils/request'
import type { UserInfo } from '@/types/models'

export interface LoginResult {
  token: string
  expires_in: number
  user: UserInfo
  need_bind_mobile?: boolean
  bind_ticket?: string
}

export const authApi = {
  sendSms(mobile: string) {
    return request<{ expires_in: number; debug_code?: string }>({
      url: '/api/v1/miniapp/auth/send-sms',
      method: 'POST',
      data: { mobile },
      skipAuth: true
    })
  },
  mobileLogin(mobile: string, code: string) {
    return request<LoginResult>({
      url: '/api/v1/miniapp/auth/mobile-login',
      method: 'POST',
      data: { mobile, code },
      skipAuth: true
    })
  },
  wxLogin(code: string) {
    return request<LoginResult>({
      url: '/api/v1/miniapp/auth/wx-login',
      method: 'POST',
      data: { code },
      skipAuth: true
    })
  },
  wxBindMobile(bindTicket: string, phoneCode: string) {
    return request<LoginResult>({
      url: '/api/v1/miniapp/auth/wx-bind-mobile',
      method: 'POST',
      data: { bind_ticket: bindTicket, phone_code: phoneCode },
      skipAuth: true
    })
  },
  logout() {
    return request<null>({
      url: '/api/v1/miniapp/auth/logout',
      method: 'POST'
    })
  }
}
