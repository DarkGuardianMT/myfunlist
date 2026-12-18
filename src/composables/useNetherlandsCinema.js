import { ref, shallowRef, watch } from 'vue'
import { loadNetherlandsCinema } from '../services/netherlandsCinema.js'

export function useNetherlandsCinema(eligible = () => true) {
  const collection = shallowRef(null)
  const loading = ref(false)
  watch(eligible, async (visible, _previous, onCleanup) => {
    collection.value = null
    loading.value = visible
    if (!visible) return
    let active = true
    onCleanup(() => { active = false })
    const result = await loadNetherlandsCinema()
    if (!active) return
    if (result?.items.length) collection.value = result
    loading.value = false
  }, { immediate: true })
  return { collection, loading }
}
