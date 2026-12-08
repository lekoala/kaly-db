#!/usr/bin/env bash
set -euo pipefail

version="3.11.31"
root="$(cd "$(dirname "$0")/../.." && pwd)"
out="$root/.temp/sqldef/$version"
mkdir -p "$out"

if [[ "$(uname -s)" != Linux || "$(uname -m)" != x86_64 ]]; then
  echo "This reproducible experiment currently supports Linux x86_64 only" >&2
  exit 2
fi

fetch() {
  local name="$1" expected="$2"
  local archive="$out/$name.tar.gz"
  if [[ ! -x "$out/$name" ]]; then
    curl -fsSL "https://github.com/sqldef/sqldef/releases/download/v$version/${name}_linux_amd64.tar.gz" -o "$archive"
    actual="$(sha256sum "$archive" | awk '{print $1}')"
    if [[ "$actual" != "$expected" ]]; then
      echo "sha256 mismatch for $name: $actual" >&2
      exit 1
    fi
    tar -xzf "$archive" -C "$out" "$name"
    chmod +x "$out/$name"
  fi
}

fetch sqlite3def f39551dda7ff64bcc4052a81871c54922e821198997f46eaf51531a788ada102
fetch psqldef a07782adec908cfebf2f70bb8651d95d9a8adb526faf69192c7edfedfedb0b05

echo "$out"
