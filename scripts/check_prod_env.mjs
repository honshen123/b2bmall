import fs from 'node:fs'
import path from 'node:path'

const cwd = process.cwd()
const envFile = path.join(cwd, '.env.production')
const envVars = { ...process.env }

if (fs.existsSync(envFile)) {
  for (const line of fs.readFileSync(envFile, 'utf8').split(/\r?\n/)) {
    const trimmed = line.trim()
    if (!trimmed || trimmed.startsWith('#') || !trimmed.includes('=')) continue
    const idx = trimmed.indexOf('=')
    const k = trimmed.slice(0, idx).trim()
    const v = trimmed.slice(idx + 1).trim().replace(/^["']|["']$/g, '')
    if (!envVars[k]) envVars[k] = v
  }
}

const requireWs = fs.existsSync(path.join(cwd, 'src/utils/wsClient.ts'))
const requiredKeys = requireWs ? ['VITE_API_BASE_URL', 'VITE_WS_URL'] : ['VITE_API_BASE_URL']
const forbidden = /(your-b2b-mall\.com|example\.com|localhost|127\.0\.0\.1)/i

let failed = false
for (const key of requiredKeys) {
  const val = (envVars[key] || '').trim()
  if (!val) {
    console.error(`[check:env] 缺少生产环境变量 ${key}，请配置 .env.production 后再构建`)
    failed = true
  } else if (forbidden.test(val)) {
    console.error(`[check:env] ${key}=${val} 包含禁止的占位域名或本地地址`)
    failed = true
  } else if (key === 'VITE_API_BASE_URL' && !val.startsWith('https://')) {
    console.error(`[check:env] ${key}=${val} 生产环境必须使用 https://`)
    failed = true
  } else if (key === 'VITE_WS_URL' && !val.startsWith('wss://')) {
    console.error(`[check:env] ${key}=${val} 生产环境必须使用 wss://`)
    failed = true
  }
}
if (failed) process.exit(1)
console.log('[check:env] 生产环境变量校验通过')
