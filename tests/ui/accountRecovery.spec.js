import { checkLayout, expect, test } from './fixtures.js'
import { fullApp } from './fullAppFixture.js'

const recovery = '/api/v1/auth/recovery'
const verification = '/api/v1/account/email-verification'
const token = 'a4'.repeat(32)
const replacement = 'synthetic-new-password'
const genericMessage = 'If this address can receive a reset link, we’ll email you instructions.'
const main = page => page.getByRole('main')
const authPage = (page, name) => main(page).getByRole('region', { name, exact: true })

test.skip(process.env.MYFUNLIST_UI_TEST_ACCOUNT_RECOVERY !== 'true', 'Uses the default-off recovery UI flag.')

test('Forgot Password accepts an address and shows the generic response', async ({ page, sandbox }) => {
  fullApp(sandbox, false)
  sandbox.apiResponses['POST ' + recovery + '/request'] = request => {
    expect(request.postDataJSON()).toEqual({ email: 'reader@example.test' })
    expect(request.headers()['x-csrf-token']).toBeTruthy()
    return { status: 202, json: { data: { message: genericMessage } } }
  }

  await page.goto('/login')
  await main(page).getByRole('link', { name: 'Forgot password?' }).click()
  await expect(page.getByRole('heading', { name: 'Forgot password' })).toBeFocused()
  await page.getByLabel('Email', { exact: true }).fill('reader@example.test')
  await checkLayout(page)
  await page.getByRole('button', { name: 'Request reset link' }).click()
  await expect(authPage(page, 'Forgot password').getByRole('status')).toHaveText(genericMessage)
  await page.getByRole('link', { name: 'Back to login' }).click()
  await expect(page).toHaveURL('/login')
})

test('A reset link stays in memory and a completed reset returns to login', async ({ page, sandbox }) => {
  const { state } = fullApp(sandbox)
  sandbox.apiResponses['POST ' + recovery + '/reset'] = request => {
    expect(request.url()).not.toContain(token)
    expect(request.postDataJSON()).toEqual({ token, newPassword: replacement, confirmPassword: replacement })
    state.authenticated = false
    return { status: 204, body: '' }
  }

  await page.goto('/reset-password#token=' + token)
  await expect(page).toHaveURL('/reset-password')
  expect(sandbox.apiCalls).not.toContain('POST ' + recovery + '/reset')
  await page.getByLabel('New password', { exact: true }).fill(replacement)
  await page.getByLabel('Confirm new password').fill('synthetic-other-password')
  await page.getByRole('button', { name: 'Reset password' }).click()
  await expect(authPage(page, 'Reset password').getByRole('alert')).toHaveText('New passwords do not match.')
  expect(sandbox.apiCalls).not.toContain('POST ' + recovery + '/reset')
  await page.getByLabel('Confirm new password').fill(replacement)
  await page.getByRole('button', { name: 'Reset password' }).click()
  await expect(page).toHaveURL('/login?passwordReset=1')
  await expect(authPage(page, 'Login').getByRole('status')).toHaveText(/Log in with your new password/)
  await expect(page.getByRole('button', { name: 'Login', exact: true })).toBeVisible()
  expect(sandbox.apiCalls).not.toContain('POST /api/v1/auth/login')
})

test('A delayed reset refreshes the session without taking over navigation', async ({ page, sandbox }) => {
  const { state } = fullApp(sandbox)
  const pending = Promise.withResolvers()
  sandbox.apiResponses['POST ' + recovery + '/reset'] = () => pending.promise

  await page.goto('/reset-password#token=' + token)
  await page.getByLabel('New password', { exact: true }).fill(replacement)
  await page.getByLabel('Confirm new password').fill(replacement)
  await page.getByRole('button', { name: 'Reset password' }).click()
  await expect.poll(() => sandbox.apiCalls.includes('POST ' + recovery + '/reset')).toBe(true)
  await page.getByRole('link', { name: 'MyFunList home' }).click()
  await expect(page).toHaveURL('/')

  const checkedSession = page.waitForResponse(response => response.url().endsWith('/api/v1/auth/me') && response.status() === 401)
  state.authenticated = false
  pending.resolve({ status: 204, body: '' })
  await checkedSession
  await expect(page.locator('.account-menu')).toHaveClass(/guest-account-menu/)
  await expect(page).toHaveURL('/')
})

test('An expired reset link offers a fresh request', async ({ page, sandbox }) => {
  fullApp(sandbox, false)
  sandbox.apiResponses['POST ' + recovery + '/reset'] = {
    status: 422, json: { error: { code: 'invalid_account_link', message: 'This link is invalid or has expired.' } },
  }
  await page.goto('/reset-password#token=' + token)
  await page.getByLabel('New password', { exact: true }).fill(replacement)
  await page.getByLabel('Confirm new password').fill(replacement)
  await page.getByRole('button', { name: 'Reset password' }).click()
  await expect(authPage(page, 'Reset password').getByRole('alert')).toHaveText('This link is invalid or has expired.')
  await expect(page.getByLabel('New password', { exact: true })).toHaveCount(0)
  await page.getByRole('link', { name: 'Request a reset link' }).click()
  await expect(page).toHaveURL('/forgot-password')
})

test('Profile requests verification and the owner explicitly confirms the link', async ({ page, sandbox }) => {
  const { state } = fullApp(sandbox)
  let verified = false
  sandbox.apiResponses['GET ' + verification] = () => ({ json: { data: { verified } } })
  sandbox.apiResponses['POST ' + verification + '/request'] = request => {
    expect(request.headers()['x-account-id']).toBe(state.user.id)
    expect(request.postDataJSON()).toEqual({ currentPassword: 'synthetic-current-password' })
    return { status: 202, json: { data: { message: 'If a new verification link is available, we’ll email it to you.' } } }
  }
  sandbox.apiResponses['POST ' + verification + '/confirm'] = request => {
    expect(request.headers()['x-account-id']).toBe(state.user.id)
    expect(request.postDataJSON()).toEqual({ token })
    verified = true
    return { status: 204, body: '' }
  }

  await page.goto('/profile')
  await page.getByLabel('Current password for email verification').fill('synthetic-current-password')
  await page.getByRole('button', { name: 'Send verification link' }).click()
  await expect(main(page).getByRole('status').filter({ hasText: 'verification link' })).toBeVisible()
  await expect(page.getByLabel('Current password for email verification')).toHaveValue('')
  await page.goto('/verify-email#token=' + token)
  await expect(page).toHaveURL('/verify-email')
  expect(sandbox.apiCalls).not.toContain('POST ' + verification + '/confirm')
  await expect(main(page).getByText('Signed in as ' + state.user.email)).toBeVisible()
  await page.getByRole('button', { name: 'Verify email', exact: true }).click()
  await expect(authPage(page, 'Verify email').getByRole('status')).toHaveText(/Email verified/)
  await page.getByRole('link', { name: 'Back to Profile' }).click()
  await expect(main(page).getByText('Email verified.', { exact: true })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Change password' })).toBeVisible()
})

test('A verification link opened while signed out asks for ordinary login', async ({ page, sandbox }) => {
  fullApp(sandbox, false)
  await page.goto('/verify-email#token=' + token)
  await expect(page).toHaveURL('/verify-email')
  await expect(main(page).getByText(/Sign in to the account that requested verification/)).toBeVisible()
  await expect(page.getByRole('button', { name: 'Verify email', exact: true })).toHaveCount(0)
  await main(page).getByRole('link', { name: 'Login', exact: true }).click()
  await expect(page).toHaveURL('/login')
})
