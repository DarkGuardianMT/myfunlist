# De goedgekeurde staging-uitrol en herstelcontrole delen dezelfde herstelprocedure.

migration_014_php() {
  local phase=$1
  shift
  php -d display_errors=0 -d log_errors=0 "$input/staging-migration-014.php" "$phase" \
    "$input/candidate/backend" "$checkout/backend" "$home/myfunlist-staging-database.identity" \
    "$migration_private" "$migration_backup" "$@" 2>/dev/null
}

migration_014_status() (
  local file
  local -a versions=()
  for file in "$input/candidate/backend/database/migrations/"*.php; do
    file=${file##*/}
    versions+=("${file%.php}")
  done
  cd "$checkout/backend"
  php -d display_errors=0 -d log_errors=0 "$migration_private/preflight.php" \
    "$home/myfunlist-staging-database.identity" "${versions[@]}" 2>/dev/null
)

probe_pending_migration_014() {
  local report
  report=$(migration_014_status)
  [[ "$report" == 'yes yes no no no no no' ]] ||
    { say_error 'The pinned database, ledger or migration 014 objects drifted. Stop for inspection.'; return 1; }
}

take_migration_014_backup() (
  local dump client database
  trap 'rm -f -- "$migration_private/client.cnf"' EXIT
  migration_014_php backup
  dump=$(command -v mariadb-dump || command -v mysqldump)
  client=$(command -v mariadb || command -v mysql)
  IFS= read -r database < "$migration_private/database"
  "$client" --defaults-file="$migration_private/client.cnf" --batch --skip-column-names "$database" \
    < "$migration_private/identity.sql" > "$migration_private/native.identity" 2>/dev/null
  [[ "$(<"$migration_private/native.identity")" == "$(<"$home/myfunlist-staging-database.identity")" ]]

  local available required
  read -r required < "$migration_private/required-kib"
  available=$(df -Pk "$home" | awk 'END { print $4 }')
  [[ "$available" =~ ^[0-9]+$ && "$required" =~ ^[0-9]+$ && "$available" -ge "$required" ]] ||
    { say_error 'Private staging disk headroom for backup and restore could not be verified.'; exit 1; }

  mkdir -m 700 -- "$migration_backup"
  local -a dump_options=(--single-transaction --quick --skip-lock-tables --hex-blob --default-character-set=utf8mb4
    --skip-add-drop-table --skip-add-locks --skip-disable-keys --skip-triggers --skip-extended-insert)
  "$dump" --no-defaults --help > "$migration_private/dump-help" 2>/dev/null
  # MariaDB zet anders SET en COMMIT rond de rijen, buiten het toegestane dumpformaat.
  if grep -Eq '^[[:space:]]*--no-autocommit([[:space:]]|$)' "$migration_private/dump-help"; then
    dump_options+=(--skip-no-autocommit)
  fi
  if grep -q -- '--no-tablespaces' "$migration_private/dump-help"; then dump_options+=(--no-tablespaces); fi
  LC_ALL=C "$dump" --defaults-file="$migration_private/client.cnf" "${dump_options[@]}" "$database" 2>/dev/null |
    gzip -c > "$migration_backup/database.sql.gz"
  gzip -t "$migration_backup/database.sql.gz"
  gzip -dc "$migration_backup/database.sql.gz" 2>/dev/null |
    awk '/^CREATE TABLE / { gsub(/`/, "", $3); print $3 } /^-- Dump completed on / { complete = 1 }
         END { if (!complete) exit 1 }' |
    LC_ALL=C sort > "$migration_private/dump-tables"
  cmp -s "$migration_private/tables" "$migration_private/dump-tables"
  cp -- "$migration_private/native.identity" "$migration_backup/database.identity"
  cd "$migration_backup"
  sha256sum database.sql.gz > database.sql.gz.sha256
  sha256sum --status -c database.sql.gz.sha256
  echo 'Private staging backup verified for target, archive integrity, dump completion and table coverage.'
)

prepare_migration_014() {
  local migration_diff
  migration_private="$input/migration-014"
  migration_backup="$home/myfunlist-backup-before-014.$run"
  migration_diff=$(git -C "$checkout" diff --name-status "$previous" "$release" -- backend/database/migrations)
  [[ "$migration_diff" == $'A\tbackend/database/migrations/014_add_account_recovery.php' ]] ||
    { say_error 'The approved release must add migration 014 only.'; return 1; }
  mkdir -m 700 -- "$migration_private"
  git -C "$checkout" show "$release:scripts/diagnostics/staging-migration-014.php" > "$migration_private/preflight.php"
  probe_pending_migration_014
  migration_014_php managed-target || return 1
  take_migration_014_backup
  (cd "$migration_backup" && sha256sum --status -c database.sql.gz.sha256) || return 1
  migration_014_php managed-restore
}

migrate_014_under_gate() {
  gate_is_live
  wait_for_access 503
  [[ "$(http_status /dev/null / public)" == 503 ]]
  probe_pending_migration_014
  (cd "$migration_backup"; sha256sum --status -c database.sql.gz.sha256)
  [[ "$(<"$migration_backup/database.identity")" == "$(<"$home/myfunlist-staging-database.identity")" ]]
  migration_014_php baseline "$state"
  require_current
  gate_is_live
  probe_pending_migration_014
  if migration_014_php migrate "$state"; then return 0; fi

  local report exact pending partial email reset tokens queue
  report=$(migration_014_status) || report=''
  if [[ "$report" =~ ^(yes|no)(\ (yes|no)){6}$ ]]; then
    read -r exact pending partial email reset tokens queue <<< "$report"
    printf '%s\n' "Failure inspection, exact 001–013 ledger: $exact. Sole pending 014: $pending. Partial 014: $partial." \
      "Objects present, email verification timestamp: $email. Password reset timestamp: $reset. Tokens: $tokens. Queue: $queue."
  else
    say_error 'Failure inspection could not verify the migration ledger and object presence.'
  fi
  return 1
}
