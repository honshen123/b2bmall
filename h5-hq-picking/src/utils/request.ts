import type { ApiEnvelope } from '@/types/models'

const BASE_URL = (import.meta.env.VITE_API_BASE_URL as string) || ''

function uuid(): string {
  return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
    const r = (Math.random() * 16) | 0
    return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16)
  })
}

export function h5Request<T = unknown>(options: {
  url: string
  method?: 'GET' | 'POST' | 'PUT' | 'DELETE'
  data?: Record<string, unknown>
  storeId?: number
  idempotent?: boolean
  skipAuth?: boolean
}): Promise<T> {
  const token = uni.getStorageSync('hq_h5_token') as string
  const activeStore = uni.getStorageSync('hq_active_store') as { id?: number } | null
  const resolvedStoreId = options.storeId || activeStore?.id

  const header: Record<string, string> = {
    'Content-Type': 'application/json',
    'X-Request-Id': uuid()
  }
  if (!options.skipAuth && token) {
    header.Authorization = `Bearer ${token}`
  }
  // 共享购物车接口强绑定当前选中门店 ID，杜绝串店
  if (resolvedStoreId && options.url.startsWith('/api/v1/shared/')) {
    header['X-Store-Id'] = String(resolvedStoreId)
  }
  if (options.idempotent) {
    header['X-Idempotency-Key'] = uuid()
  }

  return new Promise<T>((resolve, reject) => {
    uni.request({
      url: `${BASE_URL}${options.url}`,
      method: options.method || 'GET',
      data: options.data,
      header,
      timeout: 15000,
      success: (res) => {
        const body = res.data as ApiEnvelope<T>
        if (res.statusCode === 401 || body?.code === 40100) {
          uni.removeStorageSync('hq_h5_token')
          uni.reLaunch({ url: '/pages/auth/login' })
          reject(new Error('登录态失效，请重新登录'))
          return
        }
        if (res.statusCode >= 200 && res.statusCode < 300 && body && body.code === 0) {
          resolve(body.data)
          return
        }
        const msg = body?.message || `请求失败 (${res.statusCode})`
        uni.showToast({ title: msg, icon: 'none' })
        reject(new Error(msg))
      },
      fail: () => {
        uni.showToast({ title: '网络连接异常', icon: 'none' })
        reject(new Error('网络连接异常'))
      }
    })
  })
}
