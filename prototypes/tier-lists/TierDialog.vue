<script setup>
import { onBeforeUnmount, onMounted, ref, useId } from 'vue'

const props = defineProps({ title: { type: String, required: true }, wide: Boolean, busy: Boolean, describe: Boolean })
const emit = defineEmits(['close'])
const dialog = ref(null)
const id = useId()

onMounted(() => dialog.value.showModal())
onBeforeUnmount(() => dialog.value?.close())

function close() {
  if (!props.busy) emit('close')
}

function restoreBusyDialog(event) {
  // Oudere browsers kunnen een sluitverzoek na meerdere Escape-toetsen afdwingen.
  const element = event.currentTarget
  if (props.busy && element.isConnected && !element.open) element.showModal()
}
</script>

<template>
  <dialog ref="dialog" class="tier-dialog" :class="{ 'tier-dialog-wide': wide }"
    :aria-labelledby="`${id}-title`" :aria-describedby="describe ? `${id}-body` : undefined"
    :aria-busy="busy || undefined" :closedby="busy ? 'none' : undefined"
    @cancel.prevent="close" @close="restoreBusyDialog">
    <header class="tier-dialog-header">
      <h2 :id="`${id}-title`">{{ title }}</h2>
      <button type="button" class="tl-button tl-icon-button" aria-label="Close dialog" autofocus :disabled="busy" @click="close">×</button>
    </header>
    <div :id="`${id}-body`" class="tier-dialog-body">
      <slot />
    </div>
    <footer v-if="$slots.footer" class="tier-dialog-footer">
      <slot name="footer" />
    </footer>
  </dialog>
</template>

<style src="./tier-dialog.css"></style>
