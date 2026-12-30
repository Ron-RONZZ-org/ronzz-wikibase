#!/usr/bin/env bash
# CI helper: bring up the WBS stack quickly by restoring the cached
# first-boot state (MediaWiki/Wikibase installed by the previous cold run),
# falling back to a cold install if the cached state is missing or fails
# validation, and snapshotting a successful cold boot for the next run.
#
# Only the CI workflow calls this (dev/ci-stack-state.sh bring-up).
#
# Environment (set by the workflow):
#   COMPOSE          docker compose -f dev/docker-compose.ci.yml
#   API_URL          http://127.0.0.1:8082/api.php
#   MW_ADMIN_NAME    admin created by the WBS first-boot install
#   STACK_STATE_DIR  /tmp/ci-state (restored/saved by actions/cache)
#   STACK_STATE_HIT  "true" when actions/cache restored STACK_STATE_DIR
#
# Cached state layout:
#   $STACK_STATE_DIR/db.sql               mysqldump of the pre-seed my_wiki DB
#   $STACK_STATE_DIR/config/*.php         generated dev/config files
#   $STACK_STATE_DIR/config/wikibase-php.ini
#
# Snapshot happens immediately after the first-boot API is healthy, BEFORE
# the workflow's post-boot steps (ALTER, sites row, D1/D2 seed, schemas),
# so those continue to run on every job exactly as on a fresh boot.
set -euo pipefail

STATE_DIR=${STACK_STATE_DIR:-/tmp/ci-state}
STATE_HIT=${STACK_STATE_HIT:-false}
DB_USER=wikiuser
DB_PASS=sqlpass
DB_NAME=my_wiki
GENERATED_CONFIG=(
  InstanceSettings.php
  LocalSettings.php
  wikibase-php.ini
)

mysql_query() {
  $COMPOSE exec -T mysql mysql -N -B -u "$DB_USER" -p"$DB_PASS" "$DB_NAME" -e "$1" 2>/dev/null
}

dump_diagnostics() {
  echo "wiki did not come up — container status:"
  $COMPOSE ps
  echo "--- wikibase logs ---"
  $COMPOSE logs --tail 120 wikibase
  echo "--- mysql logs ---"
  $COMPOSE logs --tail 60 mysql
  echo "--- API response body ---"
  curl -s "$API_URL" | head -120 || true
}

# Poll the wiki API. `attempts` outer rounds allow the WBS fresh-install
# bootstrap's known CAS race to be retried by restarting the container; each
# round polls `polls` times at 2 s intervals.
wait_for_api() {
  local attempts=$1 polls=$2 attempt i
  for attempt in $(seq 1 "$attempts"); do
    for i in $(seq 1 "$polls"); do
      if curl -sf -o /dev/null "$API_URL"; then
        return 0
      fi
      # Known WBS fresh-install race: createAndPromote's email step
      # ("CAS update failed on user_touched") can exit the wikibase
      # container. The bootstrap resumes from its installation-state file,
      # so a restart retries the remaining phases.
      if ! $COMPOSE ps --format '{{.Status}}' wikibase | grep -q 'Up'; then
        echo "wikibase container exited (bootstrap CAS race?) — restarting (attempt $attempt)"
        $COMPOSE restart wikibase || true
        sleep 10
        break
      fi
      sleep 2
    done
  done
  return 1
}

api_answers_siteinfo() {
  curl -sf "$API_URL?action=query&meta=siteinfo&format=json" | grep -q '"generator"'
}

validate_restored_db() {
  local users tables
  users=$(mysql_query "SELECT COUNT(*) FROM user WHERE user_name='${MW_ADMIN_NAME}';" || true)
  tables=$(mysql_query "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${DB_NAME}';" || true)
  echo "restored state: admin rows=${users:-?}, tables=${tables:-?}"
  [ "${users:-0}" -ge 1 ] 2>/dev/null &&
    [ "${tables:-0}" -ge 50 ] 2>/dev/null
}

start_mysql() {
  $COMPOSE up -d mysql
  for i in $(seq 1 60); do
    if $COMPOSE exec -T mysql healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1; then
      return 0
    fi
    sleep 2
  done
  $COMPOSE exec -T mysql healthcheck.sh --connect --innodb_initialized >/dev/null
}

# Start the wiki without letting compose wait on its dependency health gating.
# The compose file's wikibase healthcheck never turns healthy in CI (the
# container answers api.php while `docker compose ps` still reports
# "unhealthy"), so a plain `up -d` blocks for the full start_period + retries
# (~10 min) on every boot — even a restore that is ready in seconds. Start
# wikibase + the independent services with --no-deps, poll the API ourselves,
# then start the jobrunner once MediaWiki answers. (wdqs is needed only for
# the explicit updater step later, ggb for the GeoGebra suites.)
start_wiki_stack() {
  # `up -d` can exit non-zero when the wikibase container dies early (the
  # WBS fresh-install bootstrap's known CAS race); wait_for_api restarts it.
  $COMPOSE up -d --no-deps wikibase wdqs ggb || true
}

start_dependent_services() {
  $COMPOSE up -d --no-deps wikibase-jobrunner
  $COMPOSE ps
}

restore_state() {
  echo "Restoring bootstrapped stack state from $STATE_DIR"
  start_mysql
  mkdir -p dev/config
  for file in "${GENERATED_CONFIG[@]}"; do
    cp -a "$STATE_DIR/config/$file" "dev/config/$file"
  done
  $COMPOSE exec -T mysql mysql -u "$DB_USER" -p"$DB_PASS" "$DB_NAME" < "$STATE_DIR/db.sql"
  start_wiki_stack
}

reset_stack() {
  echo "Discarding the stack state and falling back to a cold boot"
  $COMPOSE down -v || true
  for file in "${GENERATED_CONFIG[@]}"; do
    rm -f "$PWD/dev/config/$file"
  done
  rm -f "$PWD/dev/config/ronzz-wikibase-config.php"
  rm -rf "$PWD/dev/config/.wikibase-image"
}

cold_boot() {
  mkdir -p dev/config seed/generated
  start_mysql
  start_wiki_stack
}

snapshot_state() {
  echo "Snapshotting the bootstrapped state to $STATE_DIR"
  mkdir -p "$STATE_DIR/config"
  for file in "${GENERATED_CONFIG[@]}"; do
    if [ ! -f "dev/config/$file" ]; then
      echo "missing generated config file dev/config/$file"
      return 1
    fi
    cp -a "dev/config/$file" "$STATE_DIR/config/$file"
  done
  local dump_cmd=mysqldump
  if ! $COMPOSE exec -T mysql sh -c 'command -v mysqldump >/dev/null 2>&1'; then
    dump_cmd=mariadb-dump
  fi
  $COMPOSE exec -T mysql "$dump_cmd" \
    -u "$DB_USER" -p"$DB_PASS" --single-transaction --skip-lock-tables \
    "$DB_NAME" > "$STATE_DIR/db.sql"
  if [ ! -s "$STATE_DIR/db.sql" ] || ! grep -q 'CREATE TABLE' "$STATE_DIR/db.sql"; then
    echo "mysqldump output is empty or has no CREATE TABLE"
    return 1
  fi
  ls -lh "$STATE_DIR/db.sql"
}

bring_up() {
  mkdir -p dev/config seed/generated
  if [ "$STATE_HIT" = "true" ] &&
    [ -s "$STATE_DIR/db.sql" ] &&
    [ -f "$STATE_DIR/config/InstanceSettings.php" ] &&
    [ -f "$STATE_DIR/config/LocalSettings.php" ] &&
    [ -f "$STATE_DIR/config/wikibase-php.ini" ]; then
    if restore_state &&
      wait_for_api 1 90 &&
      api_answers_siteinfo &&
      validate_restored_db; then
      start_dependent_services
      echo "Warm start from the cached bootstrapped state succeeded."
      return 0
    fi
    echo "Cached stack state failed validation — falling back to a cold boot."
    reset_stack
    cold_boot
  else
    echo "No cached bootstrapped state available — cold boot."
    cold_boot
  fi

  if ! wait_for_api 3 180; then
    dump_diagnostics
    exit 1
  fi
  if ! api_answers_siteinfo; then
    echo "wiki API is up but siteinfo did not return the expected JSON"
    dump_diagnostics
    exit 1
  fi
  start_dependent_services
  echo "Cold boot succeeded."
  # Snapshot for the workflow's cache-save step; best-effort only — a
  # snapshot failure must never fail an otherwise healthy CI run.
  if ! snapshot_state; then
    echo "warning: could not snapshot the bootstrapped state; the next run will cold boot"
    rm -rf "$STATE_DIR"
  fi
}

case "${1:-}" in
  bring-up)
    bring_up
    ;;
  *)
    echo "Usage: $0 bring-up" >&2
    exit 64
    ;;
esac
