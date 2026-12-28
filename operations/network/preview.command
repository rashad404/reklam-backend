#!/bin/bash
# Local-only mock IDs. Never provision publisher inventory from this preview.
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$PATH"
cd "$(dirname "$0")"
ops="$PWD"
mkdir -p ../../../.local
work=$(mktemp -d ../../../.local/placement-check.XXXXXX)
trap 'rm -rf "$work"' EXIT
node - "$work" <<'JS'
const units=require("./inventory.json");
let id=1000;
for(const host in units)units[host]=Object.fromEntries(units[host].map(key=>[key,id++]));
require("fs").writeFileSync(process.argv[2]+"/units.json",JSON.stringify(units));
JS
node generate.cjs "$work"
(
 cd "$work"
 unset LIVE
 status=0
 node "$ops/qa.cjs" "$@" || status=$?
 if compgen -G 'test-*.jpg' >/dev/null;then
   printf 'Inspect the mock captures in %s before closing this preview.\n' "$PWD"
   if [ -t 0 ];then read -r -p "Press Return after inspection to remove captures. ";fi
 fi
 exit "$status"
)
