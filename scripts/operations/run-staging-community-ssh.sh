set -euo pipefail

mode=$1
case "$mode" in
  gate|apply|abort) [[ "$2" =~ ^[0-9]+$ ]] ;;
  finish) [[ "$2" =~ ^[0-9a-f]{40}$ ]] ;;
  *) exit 2 ;;
esac
{
  printf '%s\n' 'write_verifier() {' "cat <<'COMMUNITY_RELEASE_PHP'"
  cat scripts/operations/staging-community-verify.php
  printf '%s\n' COMMUNITY_RELEASE_PHP '}'
  cat scripts/operations/staging-community-release.sh
} | ssh -T -F "$RUNNER_TEMP/staging-preflight/config" staging bash -s -- "$mode" "$2"
