set -euo pipefail
umask 077

home=/home/u403470553
checkout=$home/myfunlist-stage
web=$home/domains/lightcyan-snake-955164.hostingersite.com/public_html
state=$home/myfunlist-release-26
baseline=e6fec9ec6ba31168cf46dd5455fc266c35ac4d02
review=11d4197f51cd15dcba63d9d55f7b9712f4836286
migration=010_add_community_discovery.php
mode=$1
release=${2:-}
cd "$checkout"
git diff --quiet && git diff --cached --quiet || exit 1

if [[ "$mode" == finish ]]; then
  [[ "$release" =~ ^[a-f0-9]{40}$ ]]
  test "$(git rev-parse HEAD)" = "$release"
  test "$(git rev-parse HEAD^)" = "$baseline"
  test "$(git rev-parse HEAD^{tree})" = "$(git rev-parse "$review^{tree}")"
  git fetch --quiet origin refs/heads/main
  test "$(git rev-parse FETCH_HEAD)" = "$release"
else
  [[ "$release" =~ ^[0-9]+$ ]]
  test "$(git rev-parse HEAD)" = "$baseline"
fi

guard_live() {
  test -f "$web/.htaccess" && test ! -L "$web/.htaccess" &&
    test "$(sha256sum < "$web/.htaccess")" = "$(cat "$state/guard.sha")"
}

restore() {
  if guard_live; then
    cp -p "$state/htaccess.original" "$state/htaccess.restore"
    mv -fT -- "$state/htaccess.restore" "$web/.htaccess"
  fi
  cmp -s "$state/htaccess.original" "$web/.htaccess"
  test "$(stat -c '%u:%a' "$state/htaccess.original")" = "$(stat -c '%u:%a' "$web/.htaccess")"
  rm -f -- "$state/guard.sha" "$state/htaccess.original" "$state/htaccess.guarded" "$state/verified" "$state/ddl-started" "$state/run"
  rmdir -- "$state"
  echo 'Original staging access rules restored and verified.'
}

if [[ "$mode" == abort ]]; then
  if [[ ! -d "$state" ]]; then exit 0; fi
  test ! -L "$state"
  test -f "$state/run" && test "$(cat "$state/run")" = "$release"
  if [[ -f "$state/ddl-started" ]]; then
    echo 'Staging write protection remains active. Inspect migration state before proceeding.'
    exit 0
  fi
  if [[ -f "$state/htaccess.original" && -f "$state/guard.sha" ]]; then
    restore
  elif [[ ! -f "$state/guard.sha" ]]; then
    rm -f -- "$state/htaccess.original" "$state/htaccess.guarded" "$state/run"
    rmdir -- "$state"
  fi
  exit 0
fi

scratch=$(mktemp -d "$home/myfunlist-migration-010.XXXXXX")
trap 'rm -rf -- "$scratch"' EXIT
export RELEASE_SCRATCH="$scratch" RELEASE_STATE="$state"
write_verifier > "$scratch/verify.php"
php -l "$scratch/verify.php"

if [[ "$mode" == finish ]]; then
  test -d "$state" && test ! -L "$state" && guard_live
  test -f "$state/verified"
  cd backend
  php -d display_errors=0 -d log_errors=0 "$scratch/verify.php" finish
  restore
  exit 0
fi

git fetch --quiet origin refs/heads/main
test "$(git rev-parse FETCH_HEAD)" = "$baseline"
git fetch --quiet origin refs/heads/review/community-discovery
test "$(git rev-parse FETCH_HEAD)" = "$review"
test "$(git diff --name-only "$baseline" "$review" -- backend/database/migrations)" = "backend/database/migrations/$migration"
mkdir -m 700 "$scratch/migrations"
cp backend/database/migrations/*.php "$scratch/migrations/"
git show "$review:backend/database/migrations/$migration" > "$scratch/migrations/$migration"
php -l "$scratch/migrations/$migration"
cd backend
php -d display_errors=0 -d log_errors=0 "$scratch/verify.php" prepare

if [[ "$mode" == gate ]]; then
  test -f "$web/.htaccess" && test ! -L "$web/.htaccess"
  test "$(stat -c %u "$web/.htaccess")" = "$(id -u)"
  test "$(stat -c %d "$home")" = "$(stat -c %d "$web")"
  mkdir -m 700 "$state"
  printf '%s\n' "$release" > "$state/run"
  cp -p "$web/.htaccess" "$state/htaccess.original"
  cat > "$state/htaccess.guarded" <<'APACHE'
# MyFunList staging release 26 temporary write protection
RewriteEngine On
RewriteCond %{REQUEST_METHOD} !^(GET|HEAD|OPTIONS)$
RewriteRule ^/*api(/|$) - [R=503,L,NC]
# End staging release 26 write protection
APACHE
  cat "$state/htaccess.original" >> "$state/htaccess.guarded"
  chmod --reference="$state/htaccess.original" "$state/htaccess.guarded"
  sha256sum < "$state/htaccess.guarded" > "$state/guard.sha"
  cmp -s "$state/htaccess.original" "$web/.htaccess"
  mv -fT -- "$state/htaccess.guarded" "$web/.htaccess"
  guard_live
  echo 'Temporary staging API write protection installed.'
  exit 0
fi

test "$mode" = apply && test -d "$state" && test ! -L "$state" && guard_live
test "$(cat "$state/run")" = "$release"
test ! -e "$state/ddl-started" && test ! -e "$state/verified"
unset MYSQL_PWD
dump_program=$(command -v mariadb-dump || command -v mysqldump)
mysql_program=$(command -v mariadb || command -v mysql)
dump_options=(--single-transaction --quick --skip-lock-tables --default-character-set=utf8mb4)
"$dump_program" --no-defaults --help > "$scratch/dump-help" 2>/dev/null
if grep -q -- '--no-tablespaces' "$scratch/dump-help"; then dump_options+=(--no-tablespaces); fi
IFS= read -r database < "$scratch/database"
if ! "$mysql_program" --defaults-file="$scratch/client.cnf" --batch --skip-column-names "$database" \
    < "$scratch/target-query" > "$scratch/native-target" 2>"$scratch/client-error" \
    || ! cmp -s "$scratch/target" "$scratch/native-target"; then
  echo 'The native client did not verify the same staging identity as PDO.' >&2
  exit 1
fi
backup=$(mktemp -d "$home/myfunlist-backup-before-010.XXXXXX")
test "$(stat -c %a "$backup")" = 700
if ! LC_ALL=C "$dump_program" --defaults-file="$scratch/client.cnf" "${dump_options[@]}" "$database" \
    2>"$scratch/dump-error" | gzip -c > "$backup/database.sql.gz"; then
  rm -f -- "$backup/database.sql.gz"
  rmdir -- "$backup"
  echo 'Native staging backup failed before migration.' >&2
  exit 1
fi
rm -f -- "$scratch/client.cnf"
gzip -t "$backup/database.sql.gz"
gzip -dc "$backup/database.sql.gz" \
  | awk '/^CREATE TABLE / { print $3 } /^-- Dump completed on / { complete = 1 } END { if (!complete) exit 1 }' > "$scratch/dump-tables"
while IFS= read -r table; do
  grep -Fxq -- "\`$table\`" "$scratch/dump-tables"
done < "$scratch/tables"
cp "$scratch/target" "$backup/database.identity"
(cd "$backup"; sha256sum database.sql.gz > database.sql.gz.sha256; sha256sum --status -c database.sql.gz.sha256)
for file in database.sql.gz database.sql.gz.sha256 database.identity; do
  test "$(stat -c %a "$backup/$file")" = 600
done
echo 'Private native backup retained outside Git and the web root. Identity, gzip, SHA-256, completion marker and table coverage verified.'
export RELEASE_BACKUP="$backup"
guard_live
php -d display_errors=0 -d log_errors=0 "$scratch/verify.php" apply
