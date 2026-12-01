#!/usr/bin/env bash
# Writes the flat release files of a fork to OUTPUT_DIR. install.sh and upgrade.sh get the fork's
# CDN and image as defaults, so `curl | bash` of the fork's install.sh uses the fork's files and image.
# EXTRA_DIR has the files of scripts/kubernetes-assets.sh and nothing else.
# Usage: scripts/fork-assets.sh VERSION CDN_URL IMAGE OUTPUT_DIR [EXTRA_DIR]
set -euo pipefail

GREEN=$'\033[32m' RED=$'\033[31m' RESET=$'\033[0m'

ok() { printf '  %s✔%s %s\n' "$GREEN" "$RESET" "$*"; }
die() {
	printf '  %s✖%s %s\n' "$RED" "$RESET" "$*" >&2
	exit 1
}

[ "$#" -eq 4 ] || [ "$#" -eq 5 ] || die "expected 4 or 5 arguments: VERSION CDN_URL IMAGE OUTPUT_DIR [EXTRA_DIR], got $#"
VERSION="$1"
CDN_URL="${2%/}"
IMAGE="$3"
OUTPUT_DIR="$4"

[[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]] || die "'$VERSION' is not a version, expected 1.2.3 or 1.2.3-rc.1"
[[ "$CDN_URL" =~ ^https://[A-Za-z0-9._~:/-]+$ ]] || die "'$2' is not an https:// URL using only letters, digits and . _ ~ : / -"
[[ "$IMAGE" =~ ^[a-z0-9._:/-]+$ ]] || die "'$IMAGE' may only use lowercase letters, digits and . _ : / -"
if [ -e "$OUTPUT_DIR" ] && { [ ! -d "$OUTPUT_DIR" ] || [ -n "$(ls -A "$OUTPUT_DIR")" ]; }; then
	die "$OUTPUT_DIR must be absent or an empty directory"
fi

case "$OUTPUT_DIR" in
/*) ;;
*) OUTPUT_DIR="$PWD/$OUTPUT_DIR" ;;
esac
EXTRA_DIR="${5:-}"
EXTRA_FILES=(coolifyctl-linux-amd64 coolifyctl-linux-arm64 "coolify-chart-$VERSION.tgz")
if [ -n "$EXTRA_DIR" ]; then
	EXTRA_DIR="$(cd "$EXTRA_DIR" && pwd)"
	for file in "${EXTRA_FILES[@]}"; do
		[ -f "$EXTRA_DIR/$file" ] && [ ! -L "$EXTRA_DIR/$file" ] || die "$EXTRA_DIR/$file is not a file"
	done
	[ "$(find "$EXTRA_DIR" -mindepth 1 | wc -l)" -eq "${#EXTRA_FILES[@]}" ] || die "$EXTRA_DIR may only have ${EXTRA_FILES[*]}"
fi
cd "$(dirname "$0")/.."

# write_resolver SOURCE TARGET ANCHOR: copies a script, inserting the fork defaults before the ANCHOR
# line and falling back to them inside its resolve function.
write_resolver() {
	local source="$1" target="$2" anchor="$3" count
	local fallback_if='    if [ -n "$COOLIFY_CDN" ]; then'
	count=$(grep -cxF -- "$anchor" "$source" || true)
	[ "$count" = 1 ] || die "$source has $count lines equal to $anchor, expected 1"
	count=$(grep -cxF -- "$fallback_if" "$source" || true)
	[ "$count" = 1 ] || die "$source has $count lines equal to the COOLIFY_CDN check, expected 1"
	awk -v anchor="$anchor" -v ifline="$fallback_if" -v cdn="$CDN_URL" -v image="$IMAGE" '
		$0 == anchor {
			print "FORK_CDN=\"" cdn "\""
			print "FORK_IMAGE=\"" image "\""
		}
		$0 == ifline {
			print "    COOLIFY_CDN=\"${COOLIFY_CDN:-$FORK_CDN}\""
			print "    COOLIFY_IMAGE=\"${COOLIFY_IMAGE:-$FORK_IMAGE}\""
		}
		{ gsub(/\$CDN\/\.env\.production/, "$CDN/env.production") }
		{ print }
	' "$source" > "$target"
}

mkdir -p "$OUTPUT_DIR"
cp docker-compose.yml docker-compose.prod.yml templates/service-templates-latest.json "$OUTPUT_DIR/"
# A GitHub release renames an asset that starts with a dot, so the file is published without it
cp .env.production "$OUTPUT_DIR/env.production"
cp scripts/upgrade-postgres.sh scripts/patch.sh "$OUTPUT_DIR/"
write_resolver scripts/install.sh "$OUTPUT_DIR/install.sh" resolve_install_source
write_resolver scripts/upgrade.sh "$OUTPUT_DIR/upgrade.sh" resolve_upgrade_source
chmod 755 "$OUTPUT_DIR/install.sh" "$OUTPUT_DIR/upgrade.sh" "$OUTPUT_DIR/upgrade-postgres.sh" "$OUTPUT_DIR/patch.sh"

jq --indent 4 -n --arg version "$VERSION" --slurpfile upstream upstream.json '
	{
		stable: ({coolify: {version: $version}} + $upstream[0]),
		coolify: ({v4: {version: $version}} + ($upstream[0] | del(.traefik))),
		traefik: $upstream[0].traefik
	}
' > "$OUTPUT_DIR/versions.json"
printf '[]\n' > "$OUTPUT_DIR/releases.json"
[ -z "$EXTRA_DIR" ] || (cd "$EXTRA_DIR" && cp "${EXTRA_FILES[@]}" "$OUTPUT_DIR/")

(
	cd "$OUTPUT_DIR"
	find . -maxdepth 1 -type f ! -name SHA256SUMS -printf '%f\n' | LC_ALL=C sort | while IFS= read -r name; do
		sha256sum "$name"
	done > SHA256SUMS
)

ok "wrote the flat release files of Coolify $VERSION for $CDN_URL to $OUTPUT_DIR"
