import { request } from './apiClient.js'

export const emailSignupEnabled = import.meta.env?.VITE_EMAIL_SIGNUP_ENABLED === 'true'

const signup = '/api/v1/auth/register'

export const requestSignup = email => request(signup + '/request', {
  method: 'POST', body: { email }, timeoutMs: 11000,
})

export const completeSignup = (token, password) => request(signup + '/complete', {
  method: 'POST', body: { token, password }, timeoutMs: 11000,
})
