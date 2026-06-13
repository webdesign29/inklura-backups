#!/usr/bin/env bash
#
# build-zip.sh — package inklura-backups into a WordPress-installable ZIP whose
# top-level folder is `inklura-backups/` (so WP installs/updates it into
# wp-content/plugins/inklura-backups/). Used to attach the asset to a GitHub
# release (the updater's download_url points at the release zip).
#
#   bin/build-zip.sh [output.zip]     # default: ./inklura-backups.zip
#
set -euo pipefail

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT="${1:-$REPO/inklura-backups.zip}"
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT

mkdir -p "$STAGE/inklura-backups"

# Runtime files + the docs users want; no dev tooling.
rsync -a \
	--exclude '.git' \
	--exclude '.github' \
	--exclude 'tests' \
	--exclude 'bin' \
	--exclude 'docs' \
	--exclude 'node_modules' \
	--exclude 'vendor' \
	--exclude 'composer.json' \
	--exclude 'composer.lock' \
	--exclude 'phpcs.xml' \
	--exclude '.gitignore' \
	--exclude '*.zip' \
	"$REPO"/ "$STAGE/inklura-backups/"

rm -f "$OUT"
( cd "$STAGE" && zip -qr "$OUT" inklura-backups )

VER="$(grep -m1 "Version:" "$REPO/inklura-backups.php" | tr -dc '0-9.')"
echo "Built $OUT (inklura-backups v$VER)"
unzip -l "$OUT" | tail -n +2 | head -12
