#!/bin/bash
# A copy of the web app on this build machine, with a throwaway owner login, for the app tests.
#   testserver.sh <folder>   then read <folder>/pass
set -euo pipefail
repo=$(cd "$(dirname "$0")/.." && pwd)
base=$1
mkdir -p "$base/public_html"
cp -R "$repo/curativecare" "$base/public_html/"
token=$(openssl rand -hex 32)
code=$(printf %s "$token" | openssl dgst -sha256 -r | cut -c1-24)
openssl rand -hex 12 > "$base/pass"
printf '{"code":"%s","expires":%d}\n' "$code" $(( $(date +%s) + 3600 )) > "$base/public_html/curativecare/setup-approval.json"
nohup php -S 127.0.0.1:8123 -t "$base/public_html" > "$base/php.log" 2>&1 &
sleep 3
curl -sSf -X POST -H 'X-CC: 1' -d "{\"action\":\"setup\",\"token\":\"$token\",\"user\":\"owner\",\"password\":\"$(cat "$base/pass")\"}" http://127.0.0.1:8123/curativecare/api.php
echo
