import { checkLayout, expect, test } from './fixtures.js'
import { fullApp } from './fullAppFixture.js'

const request = 'POST /api/v1/auth/register/request'
const complete = 'POST /api/v1/auth/register/complete'
const enabled = process.env.MYFUNLIST_UI_TEST_EMAIL_SIGNUP === 'true'
const token = 'c3'.repeat(32)
const password = 'synthetic-signup-password'
const acknowledgment = 'If this address can sign up, we’ll email you a link to create your account.'
const form = page => page.getByRole('region', { name: 'Create your account', exact: true })

test('Registration is paused by default and existing login remains available', async ({ page, sandbox }) => {
  test.skip(enabled, 'Checks the default-off build.')
  fullApp(sandbox, false)
  await page.goto('/register')
  await expect(page.getByText('Registration is currently unavailable.')).toBeVisible()
  await expect(page.getByLabel('Email', { exact: true })).toHaveCount(0)
  await page.getByRole('main').getByRole('link', { name: 'Login', exact: true }).click()
  await expect(page.getByLabel('Password', { exact: true })).toBeVisible()
  expect(sandbox.apiCalls).not.toContain(request)
})

test('Signup requests an email link before accepting a password', async ({ page, sandbox }) => {
  test.skip(!enabled, 'Uses the default-off signup flag.')
  const { state } = fullApp(sandbox, false)
  sandbox.apiResponses[request] = call => {
    expect(call.postDataJSON()).toEqual({ email: 'reader@example.test' })
    expect(call.headers()['x-csrf-token']).toBeTruthy()
    return { status: 202, json: { data: { message: acknowledgment } } }
  }
  sandbox.apiResponses[complete] = call => {
    expect(call.url()).not.toContain(token)
    expect(call.postDataJSON()).toEqual({ token, password })
    return { status: 201, json: { data: { message: 'Account created.' } } }
  }
  await page.goto('/register')
  await page.getByLabel('Email', { exact: true }).fill('reader@example.test')
  await expect(page.getByLabel('Password', { exact: true })).toHaveCount(0)
  await page.getByRole('button', { name: 'Email me a signup link' }).click()
  await expect(page.getByRole('status').filter({ hasText: acknowledgment })).toBeVisible()
  expect(state.authenticated).toBe(false)

  await page.goto('/complete-signup#token=' + token)
  await expect(page).toHaveURL('/complete-signup')
  expect(sandbox.apiCalls).not.toContain(complete)
  await form(page).getByLabel('Password', { exact: true }).fill(password)
  await form(page).getByLabel('Confirm password').fill('synthetic-mismatch')
  await checkLayout(page)
  await form(page).getByRole('button', { name: 'Create account' }).click()
  await expect(form(page).getByRole('alert')).toHaveText('Passwords do not match.')
  expect(sandbox.apiCalls).not.toContain(complete)
  await form(page).getByLabel('Confirm password').fill(password)
  await form(page).getByRole('button', { name: 'Create account' }).click()
  await expect(form(page).getByRole('status')).toHaveText('Account created. You can now log in.')
  await form(page).getByRole('link', { name: 'Login' }).click()
  await expect(page).toHaveURL('/login')
  await expect(page.getByLabel('Password', { exact: true })).toBeVisible()
  expect(sandbox.apiCalls).not.toContain('POST /api/v1/auth/login')
})

test('An expired signup link offers a fresh request', async ({ page, sandbox }) => {
  test.skip(!enabled, 'Uses the default-off signup flag.')
  fullApp(sandbox, false)
  sandbox.apiResponses[complete] = {
    status: 422, json: { error: { code: 'invalid_account_link', message: 'This link is invalid or has expired.' } },
  }
  await page.goto('/complete-signup#token=' + token)
  await form(page).getByLabel('Password', { exact: true }).fill(password)
  await form(page).getByLabel('Confirm password').fill(password)
  await form(page).getByRole('button', { name: 'Create account' }).click()
  await expect(form(page).getByRole('alert')).toHaveText('This link is invalid or has expired.')
  await expect(form(page).getByLabel('Password', { exact: true })).toHaveCount(0)
  await form(page).getByRole('link', { name: 'Request a signup link' }).click()
  await expect(page).toHaveURL('/register')
})
