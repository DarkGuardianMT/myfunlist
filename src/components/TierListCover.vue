<script setup>
import { computed, ref, watch } from 'vue'
import { isTierListCoverId, TIER_LIST_COVER } from '../domain/tierLists.js'
import { request } from '../services/apiClient.js'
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
  const path = boardId ? ownerTierListCoverUrl(boardId, coverId)
    : isShareToken(token) ? `/api/v1/shared/tier-lists/cover/${coverId}` : null
  if (!path) return

  const controller = new AbortController()
  let url
  async function load() {
    try {
      const blob = await request(path, {
        responseType: 'png', timeoutMs: 12000, redirect: 'error', cache: 'no-store',
        referrerPolicy: 'no-referrer', signal: controller.signal,
        headers: { Accept: 'image/png', ...(!boardId && { 'X-List-Share-Token': token }) },
        ...(!boardId && { credentials: 'omit', handleUnauthorized: false }),
      })
      if (controller.signal.aborted) return
      if (blob) {
        url = URL.createObjectURL(blob)
        image.value = url
      } else failed.value = true
    } catch {
      if (!controller.signal.aborted) failed.value = true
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
