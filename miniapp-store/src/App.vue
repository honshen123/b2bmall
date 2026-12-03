<script setup lang="ts">
import { onLaunch, onShow } from '@dcloudio/uni-app'
import { useAuthStore } from '@/stores/auth'
import { useStoreInfoStore } from '@/stores/store'

onLaunch(() => {
  const auth = useAuthStore()
  auth.hydrateFromStorage()
  if (auth.isLoggedIn) {
    useStoreInfoStore().fetchProfile().catch(() => {})
  }
})

onShow(() => {
  // 应用切回前台时保持登录态检查
  const auth = useAuthStore()
  if (auth.isLoggedIn && !useStoreInfoStore().profile) {
    useStoreInfoStore().fetchProfile().catch(() => {})
  }
})
</script>

<style lang="scss">
@import '@/styles/theme.scss';
</style>
