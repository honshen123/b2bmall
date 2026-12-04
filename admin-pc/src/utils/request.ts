import axios, { type AxiosRequestConfig } from 'axios'
import { ElMessage } from 'element-plus'
import router from '@/router'

export interface ApiEnvelope<T = unknown> {
  code: number
  message: string
  data: T
}

const http = axios.create({
  baseURL: import.meta.env.VITE_API_BASE_URL || '',
  timeout: 20000
})

http.interceptors.request.use((config) => {
  const token = localStorage.getItem('admin_access_token')
  if (token) {
    config.headers.Authorization = `Bearer ${token}`
  }
  config.headers['X-Request-Id'] = crypto.randomUUID ? crypto.randomUUID() : String(Date.now())
  return config
})

http.interceptors.response.use(
  (resp) => {
    if (resp.config.responseType === 'blob') return resp
    const body = resp.data as ApiEnvelope
    if (body && body.code === 0) return body.data as never
    if (body && body.code === 40100) {
      localStorage.removeItem('admin_access_token')
      router.replace('/login')
    }
    ElMessage.error(body?.message || '接口业务异常')
    return Promise.reject(new Error(body?.message || '接口业务异常'))
  },
  (err) => {
    const status = err?.response?.status
    if (status === 401) {
      localStorage.removeItem('admin_access_token')
      router.replace('/login')
    }
    const msg = err?.response?.data?.message || err?.message || '网络请求失败'
    ElMessage.error(msg)
    return Promise.reject(err)
  }
)

export function request<T = unknown>(config: AxiosRequestConfig): Promise<T> {
  return http.request(config) as unknown as Promise<T>
}
