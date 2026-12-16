#!/usr/bin/env bash
set -euo pipefail

composer --working-dir=backend validate --strict
composer --working-dir=backend install --no-interaction --prefer-dist --no-progress
find backend/src backend/config backend/public backend/bin backend/tests backend/database scripts/deploy scripts/diagnostics \
  -type f -name '*.php' -print0 | xargs -0 -n 1 php -l >/dev/null

if [[ "${1:-}" == database ]]; then
  php backend/tests/database_standard.php
  composer --working-dir=backend test
else
  php backend/tests/database_safety.php
  composer --working-dir=backend run test:providers
  composer --working-dir=backend run test:api
fi
