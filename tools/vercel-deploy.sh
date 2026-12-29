#!/usr/bin/env bash
# Puts one commit of the default branch live on Vercel and waits until it is ready. Run by .github/workflows/preview.yml after
# the checks. Vercel's own "deploy on merge" stopped when the repository moved to another GitHub account.
# Needs VERCEL_TOKEN (secret), VERCEL_TEAM_ID, VERCEL_PROJECT_ID, VERCEL_PROJECT_NAME, LIVE_DOMAIN, REPO_ID, REF, SHA. The token is never printed.
set -euo pipefail
api="${VERCEL_API:-https://api.vercel.com}"
wait="${POLL_SECONDS:-5}"

call() { # method, path and query, [json body]: prints the answer; on an error, Vercel's own message and stop
  local out code
  out=$(printf 'header = "Authorization: Bearer %s"\n' "$VERCEL_TOKEN" | curl -sS --max-time 60 -K - -X "$1" -w '\n%{http_code}' \
    -H 'Content-Type: application/json' ${3:+--data "$3"} "$api$2")
  code="${out##*$'\n'}"
  out="${out%$'\n'*}"
  if [ "$code" -ge 300 ] || [ "$code" -lt 200 ]; then
    echo "::error::Vercel answered $code: $(jq -r '.error.message // "no message"' <<<"$out" 2>/dev/null || echo 'no message')" >&2
    return 1
  fi
  printf '%s' "$out"
}

# Already deployed (Vercel's Git connection works again, or this job was run twice): use that one
found=$(call GET "/v7/deployments?teamId=$VERCEL_TEAM_ID&projectId=$VERCEL_PROJECT_ID&target=production&sha=$SHA&limit=20")
id=$(jq -r '[.deployments[] | select((.state // .readyState) | IN("READY","BUILDING","QUEUED","INITIALIZING"))][0] | .uid // .id // empty' <<<"$found")
if [ -n "$id" ]; then
  echo "Vercel already has this commit: $id"
else
  body=$(jq -n --arg n "$VERCEL_PROJECT_NAME" --arg p "$VERCEL_PROJECT_ID" --argjson r "$REPO_ID" --arg ref "$REF" --arg sha "$SHA" \
    '{name: $n, project: $p, target: "production", gitSource: {type: "github", repoId: $r, ref: $ref, sha: $sha}}')
  made=$(call POST "/v13/deployments?teamId=$VERCEL_TEAM_ID" "$body")
  id=$(jq -r '.id' <<<"$made")
  echo "Deploying $SHA: $id"
fi

ready=
for _ in $(seq 1 60); do
  now=$(call GET "/v13/deployments/$id?teamId=$VERCEL_TEAM_ID")
  state=$(jq -r '.readyState' <<<"$now")
  case "$state" in
    READY) ready=1; break ;;
    ERROR | CANCELED | BLOCKED) echo "::error::Vercel deployment $id ended as $state"; exit 1 ;;
  esac
  sleep "$wait"
done
if [ -z "$ready" ]; then
  echo "::error::Vercel deployment $id was not ready in time"
  exit 1
fi

# Built is not yet live: visitors get it only once the website's address points to it (after a rollback in Vercel it may not)
for _ in $(seq 1 12); do
  now=$(call GET "/v4/aliases/$LIVE_DOMAIN?teamId=$VERCEL_TEAM_ID&projectId=$VERCEL_PROJECT_ID")
  if [ "$(jq -r '.deploymentId // empty' <<<"$now")" = "$id" ]; then
    echo "Live on https://$LIVE_DOMAIN."
    exit 0
  fi
  sleep "$wait"
done
echo "::error::Vercel built $id, but https://$LIVE_DOMAIN still shows another version. If the site was rolled back, open this deployment in Vercel and press Promote"
exit 1
