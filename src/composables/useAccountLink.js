import { ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'

export function useAccountLink() {
  const route = useRoute()
  const router = useRouter()
  const token = ref('')
  watch(() => route.hash, hash => {
    if (!hash) return
    // Het geheim blijft alleen in het geheugen van deze pagina.
    token.value = /^#token=([a-f0-9]{64})$/.exec(hash)?.[1] || ''
    void router.replace({ path: route.path })
  }, { immediate: true })
  return token
}
