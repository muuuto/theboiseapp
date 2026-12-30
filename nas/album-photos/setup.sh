#!/usr/bin/env bash
# Sets up and starts the album photos program on the NAS.
# Usage (via SSH on the NAS, in this folder):  sudo bash setup.sh
# Safe to run again: it keeps the values already in .env. To change the Immich key, empty its line
# in .env (nano .env) and run this again.
set -euo pipefail
cd "$(dirname "$0")"

[ -f .env ] || cp env.example .env
chmod 600 .env
chmod 644 server.mjs compose.yaml

get() { grep -E "^$1=" .env | head -1 | cut -d= -f2-; }
set_value() { # rewrites the line without showing the value or passing it to another command
  local name="$1" value="$2" line tmp
  tmp=$(mktemp .env.XXXXXX)
  while IFS= read -r line || [ -n "$line" ]; do
    case "$line" in
      "$name="*) printf '%s=%s\n' "$name" "$value" ;;
      *) printf '%s\n' "$line" ;;
    esac
  done < .env > "$tmp"
  chmod 600 "$tmp"
  mv "$tmp" .env
}

if [ -z "$(get SITE_SECRET)" ]; then
  set_value SITE_SECRET "$(od -An -tx1 -N32 /dev/urandom | tr -d ' \n')"
  echo "Made the secret shared with the website"
fi

if [ -z "$(get IMMICH_API_KEY)" ]; then
  printf 'Paste the Immich key (it stays hidden) and press Enter: '
  read -rs key
  echo
  key=$(printf '%s' "$key" | tr -d '[:space:]')
  [ -n "$key" ] || { echo "No key given: nothing started"; exit 1; }
  set_value IMMICH_API_KEY "$key"
fi

docker compose up -d --force-recreate

echo
echo "Checking..."
sleep 3
docker exec album-photos node server.mjs check
