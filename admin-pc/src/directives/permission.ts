import type { Directive } from 'vue'
import { useAdminAuthStore } from '@/stores/auth'

function applyPerm(el: HTMLElement, value?: string | string[]) {
  if (!value) return
  const auth = useAdminAuthStore()
  if (!auth.hasPerm(value)) {
    el.style.display = 'none'
    el.setAttribute('data-perm-denied', '1')
  } else if (el.getAttribute('data-perm-denied') === '1') {
    el.style.display = ''
    el.removeAttribute('data-perm-denied')
  }
}

export const permDirective: Directive<HTMLElement, string | string[]> = {
  mounted(el, binding) {
    applyPerm(el, binding.value)
  },
  updated(el, binding) {
    applyPerm(el, binding.value)
  }
}
