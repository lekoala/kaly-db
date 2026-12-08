#!/usr/bin/env bash
set -euo pipefail

version="1.15.0"
root="$(cd "$(dirname "$0")/../.." && pwd)"
out="$root/.temp/pgschema/$version"
mkdir -p "$out"

if [[ "$(uname -s)" != Linux || "$(uname -m)" != x86_64 ]]; then
  echo "This reproducible experiment currently supports Linux x86_64 only" >&2
  exit 2
fi

binary="$out/pgschema"
if [[ ! -x "$binary" ]]; then
  tmp="$out/pgschema-download"
  curl -fsSL "https://github.com/pgplex/pgschema/releases/download/v$version/pgschema-$version-linux-amd64" -o "$tmp"
  actual="$(sha256sum "$tmp" | awk '{print $1}')"
  expected="51a5315cf8f27ab8bc3379aa29f0a8eed1aa73b8fa7e1f4fb1f1e303bc6481bb"
  if [[ "$actual" != "$expected" ]]; then
    echo "sha256 mismatch for pgschema: $actual" >&2
    exit 1
  fi
  chmod +x "$tmp"
  mv "$tmp" "$binary"
fi

echo "$out/pgschema"
