<?php

/**
 * The image has Helm and its own chart, so an upgrade needs nothing from the internet besides the image.
 */
beforeEach(function () {
    $this->dockerfile = file_get_contents(dirname(__DIR__, 2).'/docker/production/Dockerfile');
    $this->release = file_get_contents(dirname(__DIR__, 2).'/kubernetes/coolifyctl/src/release.rs');
});

it('has the same verified Helm as the installer', function (string $argument, string $pattern) {
    preg_match($pattern, $this->release, $expected);
    preg_match("/^ARG $argument=(\S+)$/m", $this->dockerfile, $found);

    expect($expected[1])->not->toBeEmpty()
        ->and($found[1] ?? null)->toBe($expected[1])
        ->and($this->dockerfile)->toContain('sha256sum -c');
})->with([
    ['HELM_VERSION', '/HELM_VERSION: &str = "([^"]+)"/'],
    ['HELM_SHA256_AMD64', '/"(d1c0278d46beab79582d7e50f5b3dc206944ba8e577cde618513fd07daa53983)"/'],
    ['HELM_SHA256_ARM64', '/"(df31cb61680ef728f82c770e5280dd565617bee6b039d37e85c677288be4bbb0)"/'],
]);

it('has the chart with the version of the image', function () {
    expect($this->dockerfile)->toContain('COPY --chown=www-data:www-data kubernetes/chart ./kubernetes/chart')
        ->and($this->dockerfile)->toMatch('/sed -i .*\^version:.*\$\{COOLIFY_VERSION.*\^appVersion:.*\$\{COOLIFY_VERSION.*kubernetes\/chart\/coolify\/Chart\.yaml/s');
});

it('builds kubelink with the version of Rust that its tests use', function (string $image) {
    $root = dirname(__DIR__, 2);
    preg_match('/^channel = "([^"]+)"$/m', file_get_contents("$root/kubelink/rust-toolchain.toml"), $expected);

    expect(file_get_contents("$root/docker/$image/Dockerfile"))->toContain("ARG RUST_VERSION={$expected[1]}\n")->toContain('cargo build --release --locked')
        ->and(file_get_contents("$root/.dockerignore"))->toContain("\nkubelink/target\n");
})->with(['production', 'development']);
