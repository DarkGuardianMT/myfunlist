# Dit bestand wordt alleen vanuit de handmatig goedgekeurde staging-uitrol geladen.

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
  local -a dump_options=(--single-transaction --quick --skip-lock-tables --hex-blob --default-character-set=utf8mb4)
  "$dump" --no-defaults --help > "$migration_private/dump-help" 2>/dev/null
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

restore_migration_014_backup() (
  export APP_ENV=testing DB_DATABASE=myfunlist_test DB_HOST=localhost
  local installer server client restore_pid='' ready=no attempts
  local -a basedir=()
  if [[ -d "$home/myfunlist-mariadb-restore/bin" ]]; then
    installer="$home/myfunlist-mariadb-restore/bin/mariadb-install-db"
    server="$home/myfunlist-mariadb-restore/bin/mariadbd"
    client="$home/myfunlist-mariadb-restore/bin/mariadb"
    basedir=(--basedir="$home/myfunlist-mariadb-restore")
  else
    installer=$(command -v mariadb-install-db)
    server=$(command -v mariadbd)
    client=$(command -v mariadb)
  fi
  [[ -x "$installer" && -x "$server" && -x "$client" ]]
  local restore
  restore=$(mktemp -d "$home/.myfunlist-014-restore.XXXXXX")
  trap '
    if [[ -n "$restore_pid" ]]; then
      kill "$restore_pid" 2>/dev/null || true
      wait "$restore_pid" 2>/dev/null || true
    fi
    rm -rf -- "$restore"
  ' EXIT
  trap 'exit 143' TERM HUP
  trap 'exit 130' INT

  "$installer" --no-defaults "${basedir[@]}" --datadir="$restore/data" --skip-test-db \
    --auth-root-authentication-method=normal > "$restore/install.log" 2>&1
  "$server" --no-defaults "${basedir[@]}" --datadir="$restore/data" --tmpdir="$restore" \
    --socket="$restore/server.sock" --pid-file="$restore/server.pid" --skip-networking --skip-log-bin \
    --secure-file-priv="$restore" \
    --innodb-buffer-pool-size=64M --max-allowed-packet=128M --log-error="$restore/server.log" >/dev/null 2>&1 &
  restore_pid=$!
  local -a isolated=("$client" --no-defaults --protocol=SOCKET --socket="$restore/server.sock"
    --user=root --skip-password --batch --skip-column-names)
  for attempts in {1..30}; do
    kill -0 "$restore_pid" 2>/dev/null || break
    if "${isolated[@]}" --execute='SELECT @@datadir, @@socket, @@skip_networking' > "$restore/server.identity" 2>/dev/null; then
      ready=yes
      break
    fi
    sleep 1
  done
  [[ "$ready" == yes ]] || { say_error 'The isolated MariaDB instance did not start.'; exit 1; }
  printf '%s\t%s\t1\n' "$restore/data/" "$restore/server.sock" | cmp -s - "$restore/server.identity"
  "${isolated[@]}" --execute='CREATE DATABASE myfunlist_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci' >/dev/null 2>&1
  (cd "$migration_backup"; sha256sum --status -c database.sql.gz.sha256)
  gzip -dc "$migration_backup/database.sql.gz" 2>/dev/null |
    "${isolated[@]}" --binary-mode myfunlist_test >/dev/null 2>&1
  migration_014_php restore "$restore"
  echo 'Disposable socket-only MariaDB restore verified for original schema, ledger and data coverage.'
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
  take_migration_014_backup
  restore_migration_014_backup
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
