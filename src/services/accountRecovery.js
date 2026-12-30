import { request } from './apiClient.js'

export const accountRecoveryEnabled = import.meta.env?.VITE_ACCOUNT_RECOVERY_ENABLED === 'true'

const recovery = '/api/v1/auth/recovery'
const verification = '/api/v1/account/email-verification'

function verificationRequest(path, accountId, body) {
  return request(path, {
    method: body === undefined ? 'GET' : 'POST',
    body,
    accountId,
    timeoutMs: 11000,
  })
}

export const requestPasswordReset = email => request(recovery + '/request', {
  method: 'POST', body: { email }, handleUnauthorized: false, timeoutMs: 11000,
})

export const resetPassword = (token, newPassword, confirmPassword) => request(recovery + '/reset', {
  method: 'POST', body: { token, newPassword, confirmPassword }, handleUnauthorized: false, timeoutMs: 11000,
})

export const emailVerificationStatus = accountId => verificationRequest(verification, accountId)
export const requestEmailVerification = (accountId, currentPassword) =>
  verificationRequest(verification + '/request', accountId, { currentPassword })
export const confirmEmailVerification = (accountId, token) =>
  verificationRequest(verification + '/confirm', accountId, { token })
