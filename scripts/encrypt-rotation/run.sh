#!/usr/bin/env bash
#
# Run a REAL_AES_ENCRYPTION rotation script on every site of an environment.
#
#   scripts/encrypt-rotation/run.sh <inventory|step2|step4> <local|dev|stage|prod> [options]
#
# Options:
#   --dry-run          step2/step4 only: check and report, change nothing.
#   --sites <file>     Only these sites (one site name per line, e.g. "aaai").
#   --jobs <n>         Sites to run in parallel (default 4).
#
# Site aliases come from drush/sites/*.site.yml. Each site's output goes to
# scripts/encrypt-rotation/logs/<step>-<env>-<time>/<site>.log. The records
# from every site are collected into keys.tsv, profiles.tsv and env.tsv in the
# same directory, with the site name as the first column, and one line per
# site is written to summary.tsv. Exits non-zero if any site failed.

set -euo pipefail

DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$DIR/../.." && pwd)"

usage() { sed -n '3,16p' "$0" | sed 's/^# \{0,1\}//'; exit 1; }

[[ $# -ge 2 ]] || usage
STEP="$1"; ENV="$2"; shift 2
case "$STEP" in
  inventory) SCRIPT="$DIR/inventory.php" ;;
  step2) SCRIPT="$DIR/step2-move-to-old-key.php" ;;
  step4) SCRIPT="$DIR/step4-move-to-new-key.php" ;;
  *) usage ;;
esac
[[ "$ENV" =~ ^(local|dev|stage|prod)$ ]] || usage

DRY_RUN=""; SITES_FILE=""; JOBS=4
while [[ $# -gt 0 ]]; do
  case "$1" in
    --dry-run) DRY_RUN="dry-run"; shift ;;
    --sites) SITES_FILE="$2"; shift 2 ;;
    --jobs) JOBS="$2"; shift 2 ;;
    *) usage ;;
  esac
done

# Sites that have an alias for this environment.
mapfile -t SITES < <(grep -l "^${ENV}:\s*$" "$ROOT"/drush/sites/*.site.yml | xargs -n1 basename | sed 's/\.site\.yml$//' | sort)
if [[ -n "$SITES_FILE" ]]; then
  mapfile -t WANTED < <(grep -v '^\s*$' "$SITES_FILE" | sed 's/^@//; s/\..*$//' | sort -u)
  mapfile -t SITES < <(comm -12 <(printf '%s\n' "${SITES[@]}") <(printf '%s\n' "${WANTED[@]}"))
fi
[[ ${#SITES[@]} -gt 0 ]] || { echo "No sites found for $ENV." >&2; exit 1; }

LOG_DIR="$DIR/logs/${STEP}-${ENV}-$(date +%Y%m%d-%H%M%S)${DRY_RUN:+-dry-run}"
mkdir -p "$LOG_DIR"
# The PHP is piped to `drush php:script -`, which eval()s it, so drop the tag.
CODE="$LOG_DIR/.code.php"
sed '1{/^<?php/d}' "$SCRIPT" > "$CODE"

echo "Running $STEP${DRY_RUN:+ (dry run)} on ${#SITES[@]} $ENV site(s), $JOBS at a time."
echo "Logs: $LOG_DIR"

run_site() {
  local site="$1" log="$LOG_DIR/$1.log" result status
  timeout 600 "$ROOT/vendor/bin/drush" "@${site}.${ENV}" php:script - $DRY_RUN < "$CODE" > "$log" 2>&1 || true
  result="$(grep -m1 $'^RESULT\t' "$log" || true)"
  if [[ -z "$result" ]]; then
    status="fail"; result="no RESULT line (see log)"
  else
    status="$(cut -f2 <<< "$result")"
    result="$(cut -f3- <<< "$result")"
  fi
  printf '%s\t%s\t%s\n' "$site" "$status" "$result" >> "$LOG_DIR/summary.tsv"
  printf '%-30s %-5s %s\n' "$site" "$status" "$result"
}
export -f run_site
export ROOT ENV DRY_RUN LOG_DIR CODE

printf '%s\n' "${SITES[@]}" | xargs -P "$JOBS" -I{} bash -c 'run_site "$@"' _ {}

echo
echo "Sites by result:"
cut -f2 "$LOG_DIR/summary.tsv" | sort | uniq -c

if [[ "$STEP" != inventory ]]; then
  if grep -q $'\tfail\t' "$LOG_DIR/summary.tsv"; then
    echo "Some sites failed. Do not move to the next step until they are fixed." >&2
    exit 1
  fi
  exit 0
fi

# Collect each record type across sites, with the site name in front.
for type in KEY PROFILE ENV; do
  out="$LOG_DIR/$(tr '[:upper:]' '[:lower:]' <<< "$type").tsv"
  : > "$out"
  for site in "${SITES[@]}"; do
    grep "^${type}"$'\t' "$LOG_DIR/$site.log" 2>/dev/null | cut -f2- | sed "s/^/${site}\t/" >> "$out" || true
  done
done

echo
echo "Env var fingerprints (expect one per variable per environment):"
awk -F'\t' '$3=="set"{print $2, "len=" $4, $5}' "$LOG_DIR/env.tsv" | sort | uniq -c
echo
echo "Keys by provider, profile and status:"
awk -F'\t' '{print $4, $5, $6}' "$LOG_DIR/key.tsv" | sort | uniq -c
echo
echo "Keys by what uses them:"
awk -F'\t' '{print $2, "->", $8}' "$LOG_DIR/key.tsv" | sort | uniq -c | sort -rn

if grep -q $'\tfail\t' "$LOG_DIR/summary.tsv"; then
  echo "Some sites failed. See their logs." >&2
  exit 1
fi
