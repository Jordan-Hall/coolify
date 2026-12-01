#!/usr/bin/env bash
# Builds what a release needs for Kubernetes: coolifyctl for both architectures and the Helm chart.
# The addresses of the fork become the defaults of both. Needs cargo and helm.
# Usage: scripts/kubernetes-assets.sh VERSION CDN_URL IMAGE CHART_REPOSITORY OUTPUT_DIR
set -euo pipefail

die() {
	echo "$*" >&2
	exit 1
}

[ "$#" -eq 5 ] || die "expected 5 arguments: VERSION CDN_URL IMAGE CHART_REPOSITORY OUTPUT_DIR, got $#"
VERSION="$1"
CDN_URL="${2%/}"
IMAGE="$3"
CHARTS="${4%/}"
OUTPUT_DIR="$5"

[[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]] || die "'$VERSION' is not a version, expected 1.2.3 or 1.2.3-rc.1"
[[ "$CDN_URL" =~ ^https://[A-Za-z0-9._~:/-]+$ ]] || die "'$2' is not an https:// URL using only letters, digits and . _ ~ : / -"
[[ "$IMAGE" =~ ^[a-z0-9._:/-]+$ ]] || die "'$IMAGE' may only use lowercase letters, digits and . _ : / -"
[[ "$CHARTS" =~ ^oci://[a-z0-9._:/-]+$ ]] || die "'$4' is not an oci:// address in lowercase"
mkdir -p "$OUTPUT_DIR"
OUTPUT_DIR="$(cd "$OUTPUT_DIR" && pwd)"
cd "$(dirname "$0")/../kubernetes"

# The linker of Rust builds static programs for both architectures on either of them
export CARGO_TARGET_X86_64_UNKNOWN_LINUX_MUSL_LINKER=rust-lld CARGO_TARGET_AARCH64_UNKNOWN_LINUX_MUSL_LINKER=rust-lld
for arch in amd64:x86_64 arm64:aarch64; do
	target="${arch#*:}-unknown-linux-musl"
	(
		cd coolifyctl
		COOLIFY_VERSION="$VERSION" COOLIFY_CDN="$CDN_URL" COOLIFY_IMAGE="$IMAGE" COOLIFY_CHART="$CHARTS/coolify" \
			cargo build --locked --release --target "$target"
	)
	install -m 0755 "${CARGO_TARGET_DIR:-coolifyctl/target}/$target/release/coolifyctl" "$OUTPUT_DIR/coolifyctl-linux-${arch%:*}"
done

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
cp -r chart/coolify "$work/coolify"

# replace LINE TEXT: changes one line of the values that must exist exactly once
replace() {
	[ "$(grep -cxF -- "$1" "$work/coolify/values.yaml")" = 1 ] || die "values.yaml must have the line '$1' exactly once"
	awk -v line="$1" -v text="$2" '$0 == line { print text; next } { print }' "$work/coolify/values.yaml" >"$work/values"
	mv "$work/values" "$work/coolify/values.yaml"
}
replace '  repository: docker.io/coollabsio/coolify' "  repository: $IMAGE"
replace 'chart: oci://ghcr.io/coollabsio/charts/coolify' "chart: $CHARTS/coolify"
replace 'env: {}' "env: {COOLIFY_CDN: \"$CDN_URL\", VERSIONS_URL: \"$CDN_URL/versions.json\", RELEASES_URL: \"$CDN_URL/releases.json\"}"
helm package "$work/coolify" --version "$VERSION" --app-version "$VERSION" --destination "$work" >/dev/null
install -m 0644 "$work/coolify-$VERSION.tgz" "$OUTPUT_DIR/coolify-chart-$VERSION.tgz"
echo "wrote coolifyctl and the Helm chart of Coolify $VERSION to $OUTPUT_DIR"
