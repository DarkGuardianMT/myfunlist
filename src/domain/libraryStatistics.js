import { getStatusOptions, MEDIA_TYPES, PERSONAL_RATINGS } from './libraryMedia.js'

const statuses = new Map(
  MEDIA_TYPES.flatMap(type => getStatusOptions(type).map(option => [option.value, option.label])),
)

export function calculateLibraryStatistics(items) {
  const mediaCounts = Object.fromEntries(MEDIA_TYPES.map(type => [type, 0]))
  const statusCounts = new Map()
  let ratingSum = 0
  let ratedCount = 0

  for (const { media, userMedia } of items) {
    mediaCounts[media.mediaType]++
    statusCounts.set(userMedia.status, (statusCounts.get(userMedia.status) ?? 0) + 1)

    if (PERSONAL_RATINGS.includes(userMedia.rating)) {
      ratingSum += userMedia.rating
      ratedCount++
    }
  }

  return {
    total: items.length,
    mediaCounts,
    statusBreakdown: [...statuses]
      .filter(([status]) => statusCounts.has(status))
      .map(([status, label]) => ({ status, label, count: statusCounts.get(status) })),
    averageRating: ratedCount ? ratingSum / ratedCount : null,
    ratedCount,
  }
}
