set -euo pipefail
umask 077

home=/home/u403470553
checkout=$home/myfunlist-stage
web=$home/domains/lightcyan-snake-955164.hostingersite.com/public_html
state=$home/myfunlist-release-28
baseline=131ee6bfe993a85e138b8abaf11c5472425f52f8
review=ec0109f52c3bb42c93da62f1d748fefb8b41d684
migration=011_add_tier_list_covers.php
mode=$1
run=$2
[[ "$run" =~ ^[0-9]+$ ]]
cd "$checkout"
test "$(git rev-parse HEAD)" = "$baseline"
git diff --quiet && git diff --cached --quiet || exit 1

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
  rm -f -- "$state/guard.sha" "$state/htaccess.original" "$state/htaccess.guarded" "$state/ddl-started" "$state/run"
  rmdir -- "$state"
  echo 'Original staging access rules restored and verified.'
}

if [[ "$mode" == abort ]]; then
  test -d "$state" || exit 0
  test ! -L "$state" && test "$(cat "$state/run")" = "$run"
  if [[ -f "$state/ddl-started" ]]; then
    echo 'Staging write protection remains active. Inspect migration state before proceeding.'
  elif [[ -f "$state/guard.sha" ]]; then
    restore
  else
    rm -f -- "$state/htaccess.original" "$state/htaccess.guarded" "$state/run"
    rmdir -- "$state"
  fi
  exit 0
fi

git fetch --quiet origin refs/heads/main
test "$(git rev-parse FETCH_HEAD)" = "$baseline"
git fetch --quiet origin refs/heads/review/tier-list-auto-covers
test "$(git rev-parse FETCH_HEAD)" = "$review"
test "$(git diff --name-only "$baseline" "$review" -- backend/database/migrations)" = "backend/database/migrations/$migration"
scratch=$(mktemp -d "$home/myfunlist-migration-011.XXXXXX")
trap 'rm -rf -- "$scratch"' EXIT
export RELEASE_SCRATCH="$scratch" RELEASE_STATE="$state"
mkdir -m 700 "$scratch/migrations"
cp backend/database/migrations/*.php "$scratch/migrations/"
git show "$review:backend/database/migrations/$migration" > "$scratch/migrations/$migration"
write_verifier > "$scratch/verify.php"
cd backend
php -l "$scratch/migrations/$migration"
php -d display_errors=0 -d log_errors=0 "$scratch/verify.php" prepare

matched_target=false
for prior in "$home"/myfunlist-backup-before-010.*/database.identity; do
  if [[ -f "$prior" ]] && cmp -s "$prior" "$scratch/target"; then matched_target=true; fi
done
if [[ "$matched_target" != true ]]; then
  echo 'Configured database did not match the previous verified staging backup identity.' >&2
  exit 1
fi

available_kib=$(df -Pk "$home" | awk 'END { print $4 }')
required_kib=$(cat "$scratch/storage-kib")
[[ "$available_kib" =~ ^[0-9]+$ && "$required_kib" =~ ^[0-9]+$ && "$available_kib" -ge "$required_kib" ]]
echo 'Previous staging database identity and private filesystem space verified.'

if [[ "$mode" == gate ]]; then
  test -f "$web/.htaccess" && test ! -L "$web/.htaccess"
  test "$(stat -c %u "$web/.htaccess")" = "$(id -u)"
  test "$(stat -c %d "$home")" = "$(stat -c %d "$web")"
  mkdir -m 700 "$state"
  printf '%s\n' "$run" > "$state/run"
  cp -p "$web/.htaccess" "$state/htaccess.original"
  cat > "$state/htaccess.guarded" <<'APACHE'
# MyFunList staging release 28 temporary write protection
RewriteEngine On
RewriteCond %{REQUEST_METHOD} !^(GET|HEAD|OPTIONS)$
RewriteRule ^/*api(/|$) - [R=503,L,NC]
# End staging release 28 write protection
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
test "$(cat "$state/run")" = "$run"
test ! -e "$state/ddl-started"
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
  echo 'Native client staging identity did not match PDO.' >&2
  exit 1
fi
backup=$(mktemp -d "$home/myfunlist-backup-before-011.XXXXXX")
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
printf 'Private native backup %s verified at %s. Identity, gzip, SHA-256, completion and table coverage passed.\n' \
  "${backup##*/}" "$(date -u +%FT%TZ)"
export RELEASE_BACKUP="$backup"
guard_live
php -d display_errors=0 -d log_errors=0 "$scratch/verify.php" apply
restore
