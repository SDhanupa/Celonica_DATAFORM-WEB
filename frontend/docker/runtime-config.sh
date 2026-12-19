#!/bin/sh
# Writes /config.js from the container's environment at start, so one image serves every address. Only public values belong here:
# every visitor can read this file. A value that is not set is left out, and the one built into the image is used.
set -eu
out=/var/run/ceystem
mkdir -p "$out"

# $1 name in the page, $2 value, $3 the characters it may hold (so a value can never end the string and become script)
field() {
  [ -n "$2" ] || return 0
  if printf '%s' "$2" | grep -Eq "^$3\$" && [ "$(printf '%s' "$2" | wc -l)" -eq 0 ]; then printf '  %s: "%s",\n' "$1" "$2"
  else echo "runtime-config: the value for $1 is not valid" >&2; exit 1; fi
}

{
  echo 'window.__CEYSTEM_CONFIG__ = {'
  field keycloakUrl "${KEYCLOAK_PUBLIC_URL:-}" 'https?://[A-Za-z0-9.:-]+(/[A-Za-z0-9._/-]*)?'
  field keycloakRealm "${KEYCLOAK_REALM:-}" '[A-Za-z0-9._-]+'
  field keycloakClientId "${KEYCLOAK_CLIENT_ID:-}" '[A-Za-z0-9._-]+'
  echo '};'
} > "$out/config.js.new"
mv "$out/config.js.new" "$out/config.js"
