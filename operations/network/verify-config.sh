#!/bin/bash
# Validate every server fragment against fake IDs, outside the active Nginx tree.
set -euo pipefail
cd "$(dirname "$0")"
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
node generate.cjs "$work" --inventory
cmp inventory.json "$work/inventory.json"
node - "$work" <<'JS'
const units=require("./inventory.json");
let id=1000;
for(const host in units) units[host]=Object.fromEntries(units[host].map(k=>[k,id++]));
require('fs').writeFileSync(process.argv[2]+"/units.json",JSON.stringify(units));
JS
node generate.cjs "$work"
{
 echo "error_log stderr; pid $work/pid; events {} http { access_log off; include $work/00-reklam-network.conf;"
 while read -r host dir;do
  echo "server { listen 127.0.0.1:39861; server_name $host; include $work/$host.on; }"
 done < "$work/hosts"
 echo "}"
} >"$work/test.conf"
nginx -t -p "$work" -c "$work/test.conf"
