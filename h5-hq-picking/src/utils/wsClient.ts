type Listener = (data: Record<string, unknown>) => void

function resolveWsUrl(): string {
  const configured = ((import.meta.env.VITE_WS_URL as string) || '').trim()
  if (configured && !/your-b2b-mall\.com|example\.com/i.test(configured)) {
    return configured
  }
  if (typeof window !== 'undefined' && window.location?.host) {
    const proto = window.location.protocol === 'https:' ? 'wss:' : 'ws:'
    return `${proto}//${window.location.host}/ws`
  }
  return ''
}

const WS_URL = resolveWsUrl()

class HqWsClient {
  private task: UniApp.SocketTask | null = null
  private connected = false
  private currentStoreId = 0
  private listeners: Map<string, Set<Listener>> = new Map()
  private timer: ReturnType<typeof setInterval> | null = null

  connect(storeId: number) {
    this.currentStoreId = storeId
    const token = uni.getStorageSync('hq_h5_token') as string
    if (!token || !WS_URL) return

    if (this.connected && this.task) {
      this.sendSwitchStore(storeId)
      return
    }

    this.task = uni.connectSocket({
      url: `${WS_URL}?token=${encodeURIComponent(token)}&store_id=${storeId}`,
      complete: () => {}
    })
    this.task.onOpen(() => {
      this.connected = true
      this.sendSwitchStore(this.currentStoreId)
      this.timer = setInterval(() => {
        this.task?.send({ data: JSON.stringify({ type: 'ping', event: 'ping', ts: Date.now() }) })
      }, 30000)
    })
    this.task.onMessage((res) => {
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
        this.listeners.get(normalized)?.forEach((fn) => fn(payload))
        if (rawEvt !== normalized) {
          this.listeners.get(rawEvt)?.forEach((fn) => fn(payload))
        }
      } catch {
        // ignore non-JSON frame
      }
    })
    this.task.onClose(() => {
      this.connected = false
      if (this.timer) clearInterval(this.timer)
    })
  }

  sendSwitchStore(storeId: number) {
    this.currentStoreId = storeId
    if (this.connected && storeId > 0) {
      this.task?.send({
        data: JSON.stringify({ type: 'switch_store', event: 'switch_store', store_id: storeId })
      })
    }
  }

  on(event: string, fn: Listener): () => void {
    const key = event.replace(/\./g, '_')
    if (!this.listeners.has(key)) this.listeners.set(key, new Set())
    this.listeners.get(key)!.add(fn)
    return () => this.listeners.get(key)?.delete(fn)
  }
}

export const hqWsClient = new HqWsClient()
