import assert from 'node:assert/strict'
import test from 'node:test'
import { createDiscoverSearchBudget } from '../src/services/discoverSearchBudget.js'

test('one in-flight preview and rolling start limits are shared by Movies and TV', () => {
  let time = 0
  const budget = createDiscoverSearchBudget(() => time)
  assert.equal(budget.canPreview('movie'), true)
  assert.equal(budget.canPreview('game'), false)
  assert.equal(budget.canPreview('book'), false)
  budget.start('movie', true)
  time = 10_000
  assert.equal(budget.canPreview('tv'), false)
  budget.finishPreview()
  time = 9_999
  assert.equal(budget.canPreview('tv'), false)
  time = 10_000
  assert.equal(budget.canPreview('tv'), true)
  budget.start('tv', true)
  budget.finishPreview()
  time = 59_999
  assert.equal(budget.canPreview('movie'), false)
  time = 60_000
  assert.equal(budget.canPreview('movie'), true)
})

test('manual TMDB starts reserve guest burst and minute headroom without creating a manual cooldown', () => {
  let time = 0
  const budget = createDiscoverSearchBudget(() => time)
  for (const start of [0, 1000, 11_000, 12_000]) {
    time = start
    budget.start('movie', false)
  }
  time = 59_999
  assert.equal(budget.canPreview('tv'), false)
  assert.equal(budget.cooldown('tv'), undefined)
  time = 60_000
  assert.equal(budget.canPreview('tv'), true)
})

test('Retry-After keeps the longer provider deadline and Discover rate limits cover RAWG as well', () => {
  let time = 0
  const budget = createDiscoverSearchBudget(() => time)
  const capacity = { status: 503, code: 'provider_capacity', retryAfter: 75 }
  budget.failed('movie', capacity, true)
  time = 2000
  budget.failed('tv', { ...capacity, retryAfter: 2 }, false)
  assert.equal(budget.canPreview('tv'), false)
  assert.deepEqual(budget.cooldown('tv'), { error: capacity, seconds: 73 })
  assert.equal(budget.cooldown('game'), undefined)
  const rateLimit = { status: 429, code: 'rate_limited', retryAfter: 80 }
  budget.failed('game', rateLimit, false)
  time = 75_000
  assert.deepEqual(budget.cooldown('tv'), { error: rateLimit, seconds: 7 })
  assert.deepEqual(budget.cooldown('game'), { error: rateLimit, seconds: 7 })
  time = 82_000
  assert.equal(budget.canPreview('tv'), true)
  assert.equal(budget.cooldown('game'), undefined)
})

test('a preview failure without Retry-After pauses previews while leaving manual search available', () => {
  let time = 0
  const budget = createDiscoverSearchBudget(() => time)
  budget.start('movie', true)
  budget.failed('movie', { status: 502, code: 'provider_error' }, true)
  budget.finishPreview()
  time = 59_999
  assert.equal(budget.canPreview('tv'), false)
  assert.equal(budget.cooldown('movie'), undefined)
  time = 60_000
  assert.equal(budget.canPreview('tv'), true)
})
