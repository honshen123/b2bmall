<script setup lang="ts">
import { onLaunch } from '@dcloudio/uni-app'
import { useHqAuthStore } from '@/stores/auth'
import { useActiveStoreStore } from '@/stores/activeStore'

onLaunch(() => {
  useHqAuthStore().hydrate()
  useActiveStoreStore().hydrate()
})
</script>

<style lang="scss">
@import '@/styles/theme.scss';
</style>
