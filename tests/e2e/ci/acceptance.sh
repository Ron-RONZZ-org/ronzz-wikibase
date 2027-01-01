#!/bin/bash
# E2E acceptance (3 embed surfaces, 5 citation styles) — CI suite script.
# Runs against the booted dev/CI stack (env from the workflow: API_URL,
# BASE_URL, SPARQL_URL, COMPOSE, GITHUB_EVENT_NAME).
#
# The updater-sync SPARQL check is skipped on PRs: it is flaky on a fresh
# stack (WDQS 0.3.156 backoff quirk) and used to burn a 300 s wait for a
# warning that could never fail the job. PRs gate the deterministic
# SPARQL/prefix contract via the Query GUI E2E; manual dispatch still runs
# the long updater-sync check.
set -u
if [ "${GITHUB_EVENT_NAME:-}" = "workflow_dispatch" ]; then
  SPARQL_ARGS=(--sparql-wait 300 --allow-sparql-fail)
else
  SPARQL_ARGS=(--skip-sparql)
fi
E2E_RC=0
python3 tests/e2e/run_e2e.py check \
  --api-url "$API_URL" --base-url "$BASE_URL" --sparql-url "$SPARQL_URL" \
  --quote "$(jq -r .dogfood.quotation seed/generated/ids.json)" \
  --code "$(jq -r .dogfood.code seed/generated/ids.json)" \
  --math "$(jq -r .dogfood.math seed/generated/ids.json)" \
  --instance-of "$(jq -r '."properties"."instance of"' seed/generated/ids.json)" \
  --quotation-class "$(jq -r '."classes"."quotation content"' seed/generated/ids.json)" \
  "${SPARQL_ARGS[@]}" || E2E_RC=$?
if [ "$E2E_RC" -ne 0 ]; then
  echo "--- E2E failed; diagnostics ---"
  curl -sG "$SPARQL_URL" --data-urlencode 'query=SELECT ?p ?o WHERE { wd:Q87 ?p ?o } LIMIT 10' --data-urlencode 'format=json' | head -c 400; echo
  $COMPOSE logs --tail 30 wdqs-updater 2>&1 | tail -20 || true
  $COMPOSE logs --tail 80 wikibase 2>&1 | tail -80 || true
fi
exit "$E2E_RC"
