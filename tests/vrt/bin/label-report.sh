#!/usr/bin/env bash
# Adoption check for the VRT pull request gate, for the monthly retro.
#
# Counts pull requests merged into the development branch by VRT label, and
# how long each approval came after its run. Warning signs: skips outnumbering
# runs, or approvals within a minute of a run.
#
# Usage: tests/vrt/bin/label-report.sh [days] [base branch]
# Example: tests/vrt/bin/label-report.sh 30 12.x
set -euo pipefail

days="${1:-30}"
base="${2:-$(git rev-parse --abbrev-ref origin/HEAD 2>/dev/null | sed 's#origin/##' || echo 12.x)}"
since="$(date -u -v-"${days}"d +%Y-%m-%d 2>/dev/null || date -u -d "${days} days ago" +%Y-%m-%d)"
repo="$(gh repo view --json nameWithOwner -q .nameWithOwner)"

prs="$(gh pr list --repo "$repo" --state merged --base "$base" --search "merged:>=${since}" --limit 500 --json number,labels)"
count() { jq --arg l "$1" '[.[] | select(any(.labels[]; .name == $l))] | length' <<<"$prs"; }

total="$(jq length <<<"$prs")"
none="$(jq '[.[] | select(all(.labels[]; .name | startswith("vrt:") | not))] | length' <<<"$prs")"
echo "Pull requests merged into ${base} since ${since}: ${total}"
echo "  vrt:skip             $(count vrt:skip)"
echo "  vrt:run              $(count vrt:run)"
echo "  vrt:rebuild-and-run  $(count vrt:rebuild-and-run)"
echo "  vrt:approved         $(count vrt:approved)"
echo "  no VRT label         ${none}"

echo
echo "Minutes from the last run label to vrt:approved:"
for number in $(jq -r '.[] | select(any(.labels[]; .name == "vrt:approved")) | .number' <<<"$prs"); do
  gh api "repos/${repo}/issues/${number}/events" --paginate \
    --jq '[.[] | select(.event == "labeled") | {label: .label.name, at: .created_at}]' \
    | jq -r --arg n "$number" '
      (map(select(.label == "vrt:run" or .label == "vrt:rebuild-and-run")) | last | .at) as $run
      | (map(select(.label == "vrt:approved")) | last | .at) as $approved
      | if $run and $approved then
          ((($approved | fromdateiso8601) - ($run | fromdateiso8601)) / 60 | floor) as $m
          | "  #\($n): \($m)\(if $m < 1 then "  <- approved within a minute of the run" else "" end)"
        else "  #\($n): no run label before approval" end'
done
