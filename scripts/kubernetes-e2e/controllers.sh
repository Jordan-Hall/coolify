#!/usr/bin/env bash
# Installs what the edit contract tests edit the objects of: controllers.sh KUBECONFIG
# It writes to the whole cluster, so use one that can be thrown away.
set -euo pipefail
export KUBECONFIG=$(realpath "$1")
apply() { kubectl apply --server-side --force-conflicts "$@" >/dev/null; }
kubectl create namespace argocd --dry-run=client -o yaml | apply -f -
apply -n argocd -f https://raw.githubusercontent.com/argoproj/argo-cd/v3.6.3/manifests/core-install.yaml
# The server of Argo CD makes this, and the core does not have it.
kubectl wait --for=condition=Established crd/appprojects.argoproj.io --timeout=60s
echo '{"apiVersion":"argoproj.io/v1alpha1","kind":"AppProject","metadata":{"name":"default","namespace":"argocd"},"spec":{"sourceRepos":["*"],"destinations":[{"namespace":"*","server":"*"}],"clusterResourceWhitelist":[{"group":"*","kind":"*"}]}}' | apply -f -
apply -f https://github.com/fluxcd/flux2/releases/download/v2.10.1/install.yaml
apply -f https://github.com/cloudnative-pg/cloudnative-pg/releases/download/v1.30.2/cnpg-1.30.2.yaml
# The image that this names was taken away.
curl -fsSL https://raw.githubusercontent.com/kubero-dev/kubero-operator/main/deploy/operator.0.2.2.yaml | sed 's#gcr.io/kubebuilder/kube-rbac-proxy#quay.io/brancz/kube-rbac-proxy#' | apply -f -
for namespace in argocd flux-system cnpg-system kubero-operator-system; do
    kubectl rollout status deployment,statefulset -n "$namespace" --timeout=600s
done
