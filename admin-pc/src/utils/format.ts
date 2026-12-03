export function formatCurrency(val: unknown): string {
  const n = Number(val ?? 0)
  if (Number.isNaN(n)) return '¥0.00'
  return `¥${n.toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
}

export function formatQty(val: unknown, unit = ''): string {
  const n = Number(val ?? 0)
  const numStr = Number.isNaN(n) ? '0' : n.toLocaleString('zh-CN')
  return unit ? `${numStr} ${unit}` : numStr
}

export function formatDateTime(val: unknown): string {
  if (!val) return '-'
  return String(val).replace('T', ' ').slice(0, 19)
}
