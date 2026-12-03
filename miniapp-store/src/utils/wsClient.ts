type EventCallback = (payload: Record<string, unknown>) => void

function resolveWsUrl(): string {
  const configured = ((import.meta.env.VITE_WS_URL as string) || '').trim()
  const invalid = !configured || !configured.startsWith('wss://') || /(your-b2b-mall\.com|example\.com|localhost|127\.0\.0\.1)/i.test(configured)
  if (invalid) {
    if (import.meta.env.PROD) {
      throw new Error('[miniapp-store] 生产环境缺少合法 WSS 地址 VITE_WS_URL，请在 .env.production 配置')
    }
    return ''
  }
  return configured
}

const WS_URL = resolveWsUrl()

/**
 * 共享购物车与总部配货清单实时 WebSocket 客户端（含心跳保活与断线重连）
 */
class StoreWsClient {
  private socketTask: UniApp.SocketTask | null = null
  private heartbeatTimer: ReturnType<typeof setInterval> | null = null
  private reconnectTimer: ReturnType<typeof setTimeout> | null = null
  private listeners: Map<string, Set<EventCallback>> = new Map()
  private connected = false

  connect(): void {
    const token = uni.getStorageSync('b2b_access_token') as string
    if (!token || this.connected || !WS_URL) return

    this.socketTask = uni.connectSocket({
      url: `${WS_URL}?token=${encodeURIComponent(token)}`,
      complete: () => {}
    })

    this.socketTask.onOpen(() => {
      this.connected = true
      this.startHeartbeat()
      this.emit('ws:connected', {})
    })

    this.socketTask.onMessage((res) => {
      try {
        const msg = JSON.parse(String(res.data)) as {
          type?: string
          event?: string
          data?: Record<string, unknown>
          payload?: Record<string, unknown>
        }
        const rawEvt = msg.event || msg.type || ''
        if (!rawEvt) return
        const payload = msg.data ?? msg.payload ?? {}
        const normalized = rawEvt.replace(/\./g, '_')
        this.emit(normalized, payload)
        if (rawEvt !== normalized) {
          this.emit(rawEvt, payload)
        }
      } catch {
        // 忽略非 JSON 心跳帧
      }
    })

    this.socketTask.onClose(() => {
      this.connected = false
      this.stopHeartbeat()
      this.scheduleReconnect()
    })

    this.socketTask.onError(() => {
      this.connected = false
      this.stopHeartbeat()
      this.scheduleReconnect()
    })
  }

  on(event: string, cb: EventCallback): () => void {
    const key = event.replace(/\./g, '_')
    if (!this.listeners.has(key)) {
      this.listeners.set(key, new Set())
    }
    this.listeners.get(key)!.add(cb)
    return () => this.listeners.get(key)?.delete(cb)
  }

  close(): void {
    this.stopHeartbeat()
    if (this.reconnectTimer) {
      clearTimeout(this.reconnectTimer)
      this.reconnectTimer = null
    }
    this.socketTask?.close({})
    this.socketTask = null
    this.connected = false
  }

  private emit(event: string, data: Record<string, unknown>): void {
    this.listeners.get(event)?.forEach((fn) => fn(data))
  }

  private startHeartbeat(): void {
    this.stopHeartbeat()
    this.heartbeatTimer = setInterval(() => {
      if (this.connected) {
        this.socketTask?.send({ data: JSON.stringify({ type: 'ping', event: 'ping', ts: Date.now() }) })
      }
    }, 30000)
  }

  private stopHeartbeat(): void {
    if (this.heartbeatTimer) {
      clearInterval(this.heartbeatTimer)
      this.heartbeatTimer = null
    }
  }

  private scheduleReconnect(): void {
    if (this.reconnectTimer) return
    this.reconnectTimer = setTimeout(() => {
      this.reconnectTimer = null
      this.connect()
    }, 5000)
  }
}

export const storeWsClient = new StoreWsClient()
