# The steps of an image build in a cluster: read the source, plan the build, and let BuildKit build and push it.
ARG BUILDKIT_VERSION=v0.34.1
FROM moby/buildkit:${BUILDKIT_VERSION}-rootless AS buildkit

FROM alpine:3.22
ARG TARGETARCH
ARG NIXPACKS_VERSION=1.41.0
ARG RAILPACK_VERSION=0.43.0
RUN apk add --no-cache ca-certificates coreutils crane curl git git-lfs openssh-client-default tar \
    && case "$TARGETARCH" in amd64) rust=x86_64 rail=x86_64 ;; arm64) rust=aarch64 rail=arm64 ;; *) exit 1 ;; esac \
    && curl -fsSL "https://github.com/railwayapp/nixpacks/releases/download/v${NIXPACKS_VERSION}/nixpacks-v${NIXPACKS_VERSION}-${rust}-unknown-linux-musl.tar.gz" | tar -xz -C /usr/local/bin nixpacks \
    && curl -fsSL "https://github.com/railwayapp/railpack/releases/download/v${RAILPACK_VERSION}/railpack-v${RAILPACK_VERSION}-${rail}-unknown-linux-musl.tar.gz" | tar -xz -C /usr/local/bin railpack \
    && adduser -D -u 1000 builder
COPY --from=buildkit /usr/bin/buildctl /usr/local/bin/buildctl
COPY --chmod=0755 coolify-build /usr/local/bin/coolify-build
USER 1000:1000
ENTRYPOINT ["/usr/local/bin/coolify-build"]
