<script setup>
import { computed, ref, watch } from 'vue'
import { isTierListCoverId, TIER_LIST_COVER } from '../domain/tierLists.js'
import { isShareToken } from '../services/listSharing.js'
import { ownerTierListCoverUrl } from '../services/tierListRepository.js'

const props = defineProps({
  coverId: { type: String, default: null },
  boardId: { type: String, default: null },
  shareToken: { type: String, default: null },
})
const frame = ref(null)
const image = ref(null)
const failed = ref(false)
const hasCover = computed(() => isTierListCoverId(props.coverId) && !failed.value
  && (Boolean(props.boardId) || isShareToken(props.shareToken)))

watch(() => [frame.value, props.coverId, props.boardId, props.shareToken], ([element, coverId, boardId, token], _, cleanup) => {
  image.value = null
  failed.value = false
  if (!element || !isTierListCoverId(coverId)) return
  if (boardId) {
    image.value = ownerTierListCoverUrl(boardId, coverId)
    return
  }
  if (!isShareToken(token)) return

  const controller = new AbortController()
  let url
  let timeout
  async function load() {
    timeout = setTimeout(() => {
      failed.value = true
      controller.abort()
    }, 12000)
    try {
      const response = await fetch(`/api/v1/shared/tier-lists/cover/${coverId}`, {
        headers: { 'X-List-Share-Token': token }, credentials: 'omit', redirect: 'error',
        cache: 'no-store', referrerPolicy: 'no-referrer', signal: controller.signal,
      })
      if (!response.ok || response.headers.get('Content-Type') !== 'image/png') {
        if (!controller.signal.aborted) failed.value = true
        return
      }
      const blob = await response.blob()
      if (!controller.signal.aborted) {
        url = URL.createObjectURL(blob)
        image.value = url
      }
    } catch {
      if (!controller.signal.aborted) failed.value = true
    } finally {
      clearTimeout(timeout)
    }
  }

  const observer = new IntersectionObserver(entries => {
    if (!entries.some(entry => entry.isIntersecting)) return
    observer.disconnect()
    void load()
  }, { rootMargin: '200px' })
  observer.observe(element)
  cleanup(() => {
    observer.disconnect()
    controller.abort()
    clearTimeout(timeout)
    if (url) URL.revokeObjectURL(url)
  })
}, { flush: 'post', immediate: true })
</script>

<template>
  <div ref="frame" :class="{ 'tier-cover-frame': hasCover }" aria-hidden="true">
    <img v-if="image && hasCover" :key="image" class="tier-list-cover" :src="image"
      :width="TIER_LIST_COVER.width" :height="TIER_LIST_COVER.height" alt="" loading="lazy" decoding="async"
      referrerpolicy="no-referrer" @error="failed = true" />
    <slot v-else-if="!hasCover" />
  </div>
</template>

<style scoped>
.tier-cover-frame { aspect-ratio: 16 / 9; background: #191d24; }
.tier-list-cover { display: block; width: 100%; height: auto; }
</style>
