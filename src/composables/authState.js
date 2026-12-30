import { ref } from 'vue'

export const currentUser = ref(null)
export const isAuthLoading = ref(true)
export const authError = ref('')
export const authTransitions = ref(0)
export const sessionEnded = ref(false)
