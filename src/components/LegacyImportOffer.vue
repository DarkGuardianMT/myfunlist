<script setup>
import { useLegacyImport } from '../composables/useLegacyImport.js'

const { offerVisible, isImporting, canStartImport, importSummary, importError, importWait, dismissImport, startImport, pauseImport } = useLegacyImport()
</script>

<template>
  <section v-if="offerVisible || importSummary" class="import-offer" aria-label="Import saved browser items">
    <template v-if="offerVisible">
      <p>We found items saved in this browser. Import them into your account?</p>
      <div class="import-offer__actions">
        <button type="button" :disabled="!canStartImport" @click="startImport">
          {{ isImporting ? 'Importing…' : importSummary ? 'Resume import' : 'Import' }}
        </button>
        <button v-if="isImporting" type="button" class="text-button" @click="pauseImport">Pause import</button>
        <button v-else type="button" class="text-button" @click="dismissImport">Not now</button>
      </div>
    </template>
    <p v-if="importSummary" role="status">
      {{ importSummary.imported }} imported, {{ importSummary.existing + importSummary.duplicate }}
      already present or repeated, {{ importSummary.failed }} failed.
      <template v-if="importSummary.pending">{{ importSummary.pending }} still pending.</template>
    </p>
    <p v-if="importWait" role="status">
      {{ importWait.shared ? 'The provider is busy.' : 'Import is waiting for its next request.' }}
      Retrying automatically at {{ importWait.time }}.
    </p>
    <p v-if="importError" role="alert">{{ importError }}</p>
  </section>
</template>
