set -euo pipefail

{
  echo "write_verifier() { cat <<'PHP_STAGE_COVER'; }"
  cat scripts/operations/staging-tier-cover-migration.php
  echo PHP_STAGE_COVER
  cat scripts/operations/staging-tier-cover-migration.sh
} | ssh -T -F "$RUNNER_TEMP/staging-preflight/config" staging bash -s -- "$1" "$GITHUB_RUN_ID"
