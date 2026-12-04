import type { ApiEnvelope } from '@/types/models'

const BASE_URL = ((import.meta.env.VITE_API_BASE_URL as string) || '').trim().replace(/\/+$/, '')
if (import.meta.env.PROD && (!BASE_URL || /(your-b2b-mall\.com|example\.com|localhost|127\.0\.0\.1)/i.test(BASE_URL))) {
  throw new Error('[miniapp-store] 生产环境缺少合法 VITE_API_BASE_URL，请在 .env.production 配置真实 HTTPS 域名')
}

export interface RequestOptions {
  url: string
  method?: 'GET' | 'POST' | 'PUT' | 'DELETE'
  data?: Record<string, unknown>
  idempotent?: boolean
  skipAuth?: boolean
  silentError?: boolean
}

function generateUuid(): string {
  return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
    const r = (Math.random() * 16) | 0
    const v = c === 'x' ? r : (r & 0x3) | 0x8
    return v.toString(16)
  })
}

export function request<T = unknown>(options: RequestOptions): Promise<T> {
  const token = uni.getStorageSync('b2b_access_token') as string
  const header: Record<string, string> = {
    'Content-Type': 'application/json',
    'X-Request-Id': generateUuid()
  }

  if (!options.skipAuth && token) {
    header.Authorization = `Bearer ${token}`
  }
  if (options.idempotent) {
    header['X-Idempotency-Key'] = generateUuid()
  }

  return new Promise<T>((resolve, reject) => {
    uni.request({
      url: `${BASE_URL}${options.url}`,
      method: options.method || 'GET',
      data: options.data,
      header,
      timeout: 15000,
      success: (res) => {
        const statusCode = res.statusCode || 0
        const body = res.data as ApiEnvelope<T>

        if (statusCode === 401 || body?.code === 40100) {
          uni.removeStorageSync('b2b_access_token')
          uni.removeStorageSync('b2b_user_info')
          if (!options.skipAuth) {
            uni.showToast({ title: '登录已过期，请重新登录', icon: 'none' })
            setTimeout(() => {
              uni.reLaunch({ url: '/pages/auth/login' })
            }, 600)
          }
          reject(new Error(body?.message || '未授权访问'))
          return
        }

        if (statusCode >= 200 && statusCode < 300 && body && body.code === 0) {
          resolve(body.data)
          return
        }

        const errMsg = body?.message || `服务响应异常 (${statusCode})`
        if (!options.silentError) {
          uni.showToast({ title: errMsg, icon: 'none', duration: 2500 })
        }
        reject(new Error(errMsg))
      },
      fail: (err) => {
        const msg = err.errMsg?.includes('timeout') ? '网络请求超时，请检查网络' : '网络连接失败，请稍后重试'
        if (!options.silentError) {
          uni.showToast({ title: msg, icon: 'none' })
        }
        reject(new Error(msg))
      }
    })
  })
}

export function uploadFile(filePath: string, bizDir = 'common', mediaType: 'IMAGE' | 'VIDEO' = 'IMAGE'): Promise<{ url: string }> {
  const token = uni.getStorageSync('b2b_access_token') as string
  return new Promise((resolve, reject) => {
    uni.uploadFile({
      url: `${BASE_URL}/api/v1/miniapp/upload`,
      filePath,
      name: 'file',
      formData: { biz_dir: bizDir, media_type: mediaType },
      header: token ? { Authorization: `Bearer ${token}` } : {},
      success: (res) => {
        try {
          const body = JSON.parse(res.data) as ApiEnvelope<{ url: string }>
          if (body.code === 0 && body.data?.url) {
            resolve(body.data)
            return
          }
          reject(new Error(body.message || '上传失败'))
        } catch {
          reject(new Error('上传响应解析失败'))
        }
      },
      fail: () => reject(new Error('文件上传网络失败'))
    })
  })
}
