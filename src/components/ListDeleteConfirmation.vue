<script setup>
import TierDialog from '../../prototypes/tier-lists/TierDialog.vue'

defineProps({ title: { type: String, required: true }, tier: Boolean, busy: Boolean, blockedMessage: String })
defineEmits(['cancel', 'confirm'])
</script>

<template>
  <TierDialog :title="tier ? 'Delete this tier list?' : 'Delete this list?'" :busy="busy" describe @close="$emit('cancel')">
    <p>“{{ title }}” and its {{ tier ? 'rankings' : 'list memberships' }} will be permanently deleted. Your Library items will stay in your Library.</p>
    <p v-if="blockedMessage && !busy" role="status">{{ blockedMessage }}</p>
    <template #footer>
      <button type="button" class="tl-button" :disabled="busy" @click="$emit('cancel')">Cancel</button>
      <button type="button" class="tl-button tl-danger" :disabled="busy || !!blockedMessage" @click="$emit('confirm')">
        {{ busy ? 'Deleting…' : tier ? 'Delete tier list' : 'Delete list' }}
      </button>
    </template>
  </TierDialog>
</template>
