#!/usr/bin/env bash
# Runs the gateway contract suite with a real cluster: contract.sh KUBECONFIG [KUBELINK_BINARY]
# The kubeconfig needs the rights of an administrator. Only namespaces named coolify-contract-* are written;
# the read-only login (coolify-access, coolify-observer) is applied and removed,
# and one node is cordoned for a moment.
# The edit tests need helm, what controllers.sh installs, and in KUBERNETES_CONTRACT_NODE_SSH a command that logs in to the node as root.
set -euo pipefail
cd "$(dirname "$0")/../.."
kubeconfig=$(realpath "$1")
binary=${2:-}
if [ -z "$binary" ]; then
    cargo build --release --locked --manifest-path kubelink/Cargo.toml
    binary=kubelink/target/release/kubelink
fi
key=base64:$(head -c 32 /dev/urandom | base64 -w0)
listen=127.0.0.1:${KUBELINK_PORT:-17090}
token=$(printf kubelink | openssl dgst -sha256 -hmac "$key" | sed 's/.* //')
KUBELINK_TOKEN=$token KUBELINK_LISTEN=$listen "$binary" &
pid=$!
trap 'kill $pid 2>/dev/null || true' EXIT
for _ in $(seq 50); do curl -fsS "http://$listen/health" >/dev/null 2>&1 && break; sleep 0.1; done
KUBERNETES_CONTRACT_KUBECONFIG=$kubeconfig KUBERNETES_CONTRACT_KUBELINK=http://$listen KUBERNETES_CONTRACT_KEY=$key \
    php -d memory_limit=-1 artisan test --compact tests/Feature/Kubernetes/GatewayContractTest.php tests/Feature/Kubernetes/InventoryContractTest.php tests/Feature/Kubernetes/DrainContractTest.php tests/Feature/Kubernetes/EditContractTest.php tests/Feature/Kubernetes/DeployContractTest.php
