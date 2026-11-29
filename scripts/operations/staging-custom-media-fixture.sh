set -euo pipefail

mode=${1:-}
[[ "$mode" == prepare || "$mode" == cleanup ]]
[[ "$RELEASE_SHA" == 015902e3fd7e94017ace5ff3ec710b14f52d4f32 ]]
program=$(base64 -w0 scripts/operations/staging-custom-media-fixture.php)
remote="cd /home/u403470553/myfunlist-stage && test \"\$(git rev-parse HEAD)\" = '$RELEASE_SHA' && cd backend &&
  php -d display_errors=0 -d log_errors=0 -r \"eval(substr(base64_decode('$program'), 5));\" -- '$mode'"
ssh -F "$RUNNER_TEMP/staging-preflight/config" staging "$remote" < "$RUNNER_TEMP/custom-media-fixture.json"
