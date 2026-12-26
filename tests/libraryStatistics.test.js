import test from 'node:test'
import assert from 'node:assert/strict'
import { calculateLibraryStatistics } from '../src/domain/libraryStatistics.js'

function entry(mediaType, status, rating = null) {
  return { media: { mediaType }, userMedia: { status, rating } }
}

test('counts each entry by type and exact Library status and averages personal ratings', () => {
  const statistics = calculateLibraryStatistics([
    entry('book', 'finished', 0.5),
    entry('movie', 'watched', 10),
    entry('movie', 'want-to-watch'),
    entry('tv', 'want-to-watch'),
    entry('tv', 'completed', 7.5),
    entry('game', 'completed'),
    entry('game', 'dropped'),
  ])
  assert.equal(statistics.total, 7)
  assert.deepEqual(statistics.mediaCounts, { book: 1, movie: 2, tv: 2, game: 2 })
  assert.deepEqual(statistics.statusBreakdown, [
    { status: 'finished', label: 'Finished', count: 1 },
    { status: 'want-to-watch', label: 'Want to watch', count: 2 },
    { status: 'watched', label: 'Watched', count: 1 },
    { status: 'completed', label: 'Completed', count: 2 },
    { status: 'dropped', label: 'Dropped', count: 1 },
  ])
  assert.equal(statistics.ratedCount, 3)
  assert.equal(statistics.averageRating, 6)
})

test('an empty or entirely unrated collection has no average rating', () => {
  assert.deepEqual(calculateLibraryStatistics([]), {
    total: 0,
    mediaCounts: { book: 0, movie: 0, tv: 0, game: 0 },
    statusBreakdown: [],
    averageRating: null,
    ratedCount: 0,
  })
  const unrated = calculateLibraryStatistics([entry('game', 'want-to-play')])
  assert.equal(unrated.total, 1)
  assert.equal(unrated.ratedCount, 0)
  assert.equal(unrated.averageRating, null)
})
