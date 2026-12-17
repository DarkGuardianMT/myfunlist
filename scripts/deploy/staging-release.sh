#!/usr/bin/env bash
set -euo pipefail
umask 077

say_error() { echo "$*" >&2; }

require_current() {
  git -C "$checkout" fetch --quiet origin refs/heads/main &&
    [[ "$(git -C "$checkout" rev-parse FETCH_HEAD)" == "$release" ]] ||
    { say_error 'Candidate is no longer origin/main or could not be verified.'; return 1; }
}

regular() { [[ -f "$1" && ! -L "$1" ]]; }

gate_is_live() {
  regular "$web/.htaccess" && cmp -s "$state/guard" "$web/.htaccess"
}

restore_access() {
  if ! cmp -s "$state/access.previous" "$web/.htaccess"; then
    gate_is_live || { say_error 'Staging access rules changed independently. Manual inspection required.'; return 1; }
    cp -p "$state/access.previous" "$state/access.swap" &&
      mv -fT "$state/access.swap" "$web/.htaccess" || return 1
  fi
  cmp -s "$state/access.previous" "$web/.htaccess"
}

http_status() {
  local output=$1 path=$2 scope=$3
  local args=()
  if [[ "$scope" == private ]]; then args=(--header "@$state/probe-header"); fi
  curl --disable --proto '=https' --silent --show-error --connect-timeout 8 --max-time 12 \
    --header 'Cache-Control: no-cache' "${args[@]}" --output "$output" --write-out '%{http_code}' "$origin$path"
}

wait_for_access() {
  local expected=$1 status attempt
  for attempt in {1..6}; do
    status=$(http_status /dev/null /api/v1/auth/me public) || status=000
    if [[ "$status" == "$expected" ]]; then return 0; fi
    sleep 3
  done
  say_error 'The expected staging access rules did not take effect over HTTPS.'
  return 1
}

verify_https() {
  local phase=$1 expected=$2 scope=$3 check_pilot=${4:-yes} attempt health page pilot
  for attempt in {1..4}; do
    health=$(http_status "$state/health.json" /api/v1/health "$scope") || health=000
    page=$(http_status "$state/index.html" / "$scope") || page=000
    if [[ "$health" == 200 && "$page" == 200 ]] &&
      php -d display_errors=0 -d log_errors=0 "$input/verify-https.php" "$phase" "$state" "$expected" "$mode"; then
      if [[ "$check_pilot" == no ]]; then return 0; fi
      # Raak de gedeelde pilotlimiet maar één keer per verificatiefase.
      pilot=$(http_status "$state/pilot.json" /api/v1/pilot/open-library/search "$scope") || pilot=000
      php -d display_errors=0 -d log_errors=0 "$input/verify-https.php" "$phase" "$state" "$expected" "$mode" "$pilot"
      return "$?"
    fi
    sleep 4
  done
  say_error 'Staging HTTPS verification did not pass within the retry window.'
  return 1
}

restore_files() {
  gate_is_live || { say_error 'Maintenance protection is unverified. Files were left for manual recovery.'; return 1; }
  git -C "$checkout" diff --quiet "$previous" "$release" -- backend/database/migrations ||
    { say_error 'Migration requirements changed. Review compatibility before restoring application files. The database was not changed.'; return 1; }
  git -C "$checkout" reset --quiet --hard "$previous" &&
    cp -a "$state/vendor.previous" "$state/vendor.restore" || return 1
  if [[ -d "$checkout/backend/vendor" ]]; then
    mv -T "$checkout/backend/vendor" "$state/vendor.failed" || return 1
  fi
  mv -T "$state/vendor.restore" "$checkout/backend/vendor" &&
    cp -p "$state/index.previous" "$state/index.swap" &&
    mv -fT "$state/index.swap" "$web/index.html" || return 1
  if regular "$state/release.previous"; then
    cp -p "$state/release.previous" "$state/release.swap" &&
      mv -fT "$state/release.swap" "$checkout/backend/.release" || return 1
  else
    rm -f -- "$checkout/backend/.release" || return 1
  fi
}

on_exit() {
  local status=$1 old_release= phase=baseline
  trap - EXIT INT TERM HUP
  if (( status == 0 )) || [[ "$owns_state" != yes ]]; then return "$status"; fi
  if [[ -f "$state/published" ]]; then
    say_error 'Activation passed behind maintenance. Inspect public access and the retained release state before retrying.'
    return "$status"
  fi
  if [[ -n "$migration_previous" && -f "$state/guard" ]]; then
    if [[ -e "$state/migration-$migration_number-started" || -e "$state/activating" ]] ||
      ! gate_is_live || ! probe_pending_migration || ! verify_https release "$previous" private no; then
      say_error 'Migration rollout stopped. Preserve the access gate and inspect the private rollout state, migration ledger and schema before retrying.'
      return "$status"
    fi
  fi
  if [[ -f "$state/activating" ]]; then
    if ! restore_files; then
      say_error 'Automatic application recovery stopped. Keep maintenance active and inspect the private previous release.'
      return "$status"
    fi
    if regular "$state/release.previous"; then
      old_release=$(<"$state/release.previous")
      phase=release
    fi
    if ! verify_https "$phase" "$old_release" private; then
      say_error 'Previous files were restored, but HTTPS recovery is unverified. Maintenance remains active.'
      return "$status"
    fi
    echo 'Previous application files were restored and verified. Database was untouched.'
  fi
  if restore_access && wait_for_access 401 &&
    { [[ -z "$migration_previous" ]] || verify_https release "$previous" public no; }; then
    mv -T "$state" "$input/recovered"
    echo 'Original access rules restored.'
  else
    say_error 'Access recovery is unverified. Inspect the active release state.'
  fi
  return "$status"
}

validate_bundle() {
  regular "$input/dist/index.html" && [[ -d "$input/dist/assets" && ! -L "$input/dist/assets" ]] &&
    regular "$input/verify-https.php" || return 1
  # Vite levert hier een index en vlakke, inhoudsgehashte bundels. Nieuwe publieke bestanden vragen een expliciete uitrolkeuze.
  local -a entries assets
  shopt -s nullglob dotglob
  entries=("$input/dist/"*)
  assets=("$input/dist/assets/"*)
  [[ "${#entries[@]}" == 2 && "${#assets[@]}" -gt 0 ]] || return 1
  local asset
  for asset in "${assets[@]}"; do
    regular "$asset" && [[ "${asset##*/}" =~ ^[A-Za-z0-9][A-Za-z0-9._-]*-[A-Za-z0-9_-]{8}\.[A-Za-z0-9]+$ ]] || return 1
    if [[ -e "$web/assets/${asset##*/}" || -L "$web/assets/${asset##*/}" ]]; then
      regular "$web/assets/${asset##*/}" && cmp -s "$asset" "$web/assets/${asset##*/}" ||
        { say_error 'An existing immutable frontend asset differs from the candidate.'; return 1; }
    fi
  done
  grep -Fq "<meta name=\"myfunlist-release\" content=\"$release\">" "$input/dist/index.html"
}

activate_files() {
  printf '%s\n' "$release" > "$state/activating"
  git -C "$checkout" reset --quiet --hard "$release"
  mv -T "$checkout/backend/vendor" "$input/vendor.replaced"
  mv -T "$input/candidate/backend/vendor" "$checkout/backend/vendor"
  printf '%s\n' "$release" > "$state/release.next"
  mv -fT "$state/release.next" "$checkout/backend/.release"
  install -m 644 "$input/dist/index.html" "$state/index.next"
  mv -fT "$state/index.next" "$web/index.html"
}

verify_candidate_schema() {
  php -d display_errors=0 -d log_errors=0 "$input/candidate/backend/bin/verify-schema.php" \
    "$home/myfunlist-staging-database.identity" "$checkout/backend"
  echo 'Candidate dependencies, platform and database schema verified before activation.'
}

deploy() {
  release=$1
  mode=$2
  run=$3
  migration_previous=${4:-}
  migration_version=${5:-}
  migration_number=${migration_version:0:3}
  [[ $# -eq 3 || ($# -eq 5 && "$migration_previous" =~ ^[a-f0-9]{40}$ && "$migration_version" =~ ^[0-9]{3}_[a-z0-9_]+$) ]]
  [[ "$release" =~ ^[a-f0-9]{40}$ && "$run" =~ ^[0-9]+-[0-9]+$ && "$mode" =~ ^(public|tester-only|disabled)$ ]]
  input="$home/myfunlist-incoming-$run"
  state="$home/myfunlist-deployment-active"
  retained="$home/myfunlist-previous-release"
  owns_state=no

  [[ ! -L "$home/.myfunlist-deploy.lock" ]]
  exec 9>"$home/.myfunlist-deploy.lock"
  flock -n 9 || { say_error 'Another staging deployment holds the server lock.'; return 1; }
  [[ ! -e "$state" && ! -L "$state" ]] ||
    { say_error 'An interrupted staging deployment needs operator review before another activation.'; return 1; }
  [[ -d "$input" && ! -L "$input" && -d "$checkout/backend/vendor" && ! -L "$checkout/backend/vendor" &&
    -d "$web/assets" && ! -L "$web/assets" && -d "$web/api" && ! -L "$web/api" ]]
  for path in "$input" "$checkout" "$web" "$web/assets"; do
    [[ "$(stat -c '%u:%d' "$path")" == "$(id -u):$(stat -c %d "$home")" ]]
  done
  regular "$checkout/backend/.env" && regular "$web/.htaccess" && regular "$web/index.html"
  regular "$home/myfunlist-staging-database.identity" &&
    [[ "$(stat -c '%u:%a' "$home/myfunlist-staging-database.identity")" == "$(id -u):600" ]] ||
    { say_error 'Install the independently verified staging database identity file with mode 600.'; return 1; }
  [[ ! -L "$checkout/backend/.release" && ! -L "$retained" ]]
  git -C "$checkout" diff --quiet && git -C "$checkout" diff --cached --quiet ||
    { say_error 'The live staging checkout has tracked modifications.'; return 1; }
  previous=$(git -C "$checkout" rev-parse HEAD)
  require_current
  git -C "$checkout" merge-base --is-ancestor "$previous" "$release"
  if git -C "$checkout" ls-tree -r --name-only "$release" | grep -E '^backend/(\.env$|\.release$|vendor/|var/)' >/dev/null; then
    say_error 'A candidate path overlaps private staging configuration or runtime files.'
    return 1
  fi
  validate_bundle || { say_error 'The candidate frontend bundle is invalid.'; return 1; }

  mkdir "$input/candidate"
  git -C "$checkout" archive "$release" backend | tar -xf - -C "$input/candidate"
  composer --working-dir="$input/candidate/backend" install --no-dev --no-interaction --prefer-dist --no-progress --optimize-autoloader
  composer --working-dir="$input/candidate/backend" check-platform-reqs --no-dev
  if [[ -n "$migration_previous" ]]; then
    [[ "$migration_previous" =~ ^[a-f0-9]{40}$ && "$previous" == "$migration_previous" ]] ||
      { say_error 'The current staging checkout differs from the approved migration baseline.'; return 1; }
    regular "$input/staging-additive-migration.sh" && regular "$input/staging-additive-migration.php" || return 1
    source "$input/staging-additive-migration.sh"
    # Voor de publieke nulmeting bestaat de onderhoudsmap nog niet.
    ( state=$input; verify_https release "$previous" public )
    prepare_migration
  else
    verify_candidate_schema
  fi

  mkdir "$state"
  owns_state=yes
  trap 'on_exit "$?"' EXIT
  trap 'exit 130' INT
  trap 'exit 143' TERM HUP
  printf '%s\n' "$previous" > "$state/previous"
  printf '%s\n' "$release" > "$state/candidate"
  printf '%s\n' "$run" > "$state/run"
  cp -p "$web/.htaccess" "$state/access.previous"
  cp -p "$web/index.html" "$state/index.previous"
  cp -a "$checkout/backend/vendor" "$state/vendor.previous"
  if regular "$checkout/backend/.release"; then cp -p "$checkout/backend/.release" "$state/release.previous"; fi
  local asset token
  for asset in "$input/dist/assets/"*; do
    if [[ ! -e "$web/assets/${asset##*/}" ]]; then
      install -m 644 "$asset" "$state/asset.next"
      mv -T "$state/asset.next" "$web/assets/${asset##*/}"
    fi
  done

  token=$(openssl rand -hex 32)
  printf 'X-MyFunList-Deploy: %s\n' "$token" > "$state/probe-header"
  {
    printf '# MyFunList staged activation\nErrorDocument 503 "MyFunList staging maintenance"\nRewriteEngine On\n'
    printf 'RewriteCond %%{HTTP:X-MyFunList-Deploy} !^%s$\nRewriteRule ^ - [R=503,L]\n' "$token"
    cat "$state/access.previous"
  } > "$state/guard"
  chmod --reference="$state/access.previous" "$state/guard"
  cp -p "$state/guard" "$state/access.swap"
  cmp -s "$state/access.previous" "$web/.htaccess"
  mv -fT "$state/access.swap" "$web/.htaccess"
  gate_is_live
  wait_for_access 503
  [[ "$(http_status /dev/null / public)" == 503 ]]
  if [[ -n "$migration_previous" ]]; then
    # De pilotprobe kan limiettellers wijzigen nadat de back-up is genomen.
    verify_https release "$previous" private no
  else
    verify_https baseline "$previous" private
  fi
  sleep 30
  require_current
  gate_is_live

  if [[ -n "$migration_previous" ]]; then
    migrate_under_gate
    verify_candidate_schema
    require_current
    gate_is_live
  fi
  activate_files
  verify_https release "$release" private
  if [[ -n "$migration_previous" ]]; then
    [[ "$(http_status /dev/null /api/v1/account/email-verification private)" == 404 &&
      "$(http_status /dev/null /api/v1/auth/register/request private)" == 404 &&
      "$(http_status /dev/null /api/v1/auth/register/complete private)" == 404 &&
      "$(http_status /dev/null /api/v1/auth/register private)" == 404 ]] ||
      { say_error 'The candidate account email routes are not confirmed disabled. Keep staging gated.'; return 1; }
  fi
  # Na vrijgave kunnen nieuwe schrijfacties starten. Een fout na dit punt vraagt handmatige beoordeling.
  touch "$state/published"
  restore_access
  wait_for_access 401
  verify_https release "$release" public
  rm -f -- "$state/guard" "$state/probe-header" "$state/health.json" "$state/index.html" "$state/pilot.json"
  if [[ -d "$retained" ]]; then mv -T "$retained" "$input/older-release"; fi
  mv -T "$state" "$retained"
  rm -rf -- "$input"
  echo 'Staging release, frontend and backend identity, HTTPS health and Open Library verified. Previous application retained.'
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
  home=/home/u403470553
  checkout=$home/myfunlist-stage
  web=$home/domains/lightcyan-snake-955164.hostingersite.com/public_html
  origin=https://lightcyan-snake-955164.hostingersite.com
  deploy "$@"
fi
