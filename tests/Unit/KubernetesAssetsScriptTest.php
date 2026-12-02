<?php

use Symfony\Component\Yaml\Yaml;

/**
 * Runs scripts/kubernetes-assets.sh with a stand-in for cargo that writes what it was asked to build.
 *
 * @param  list<string>  $args
 * @return array{exit: int, output: string, dir: string}
 */
function runKubernetesAssets(array $args): array
{
    $dir = sys_get_temp_dir().'/coolify-k8s-assets-'.bin2hex(random_bytes(6));
    mkdir("$dir/bin", 0700, true);
    file_put_contents("$dir/bin/cargo", "#!/bin/bash\nset -e\nt=\"\${@: -1}\"; mkdir -p $dir/target/\$t/release\necho \"\$* \$COOLIFY_VERSION \$COOLIFY_CDN \$COOLIFY_IMAGE \$COOLIFY_CHART\" > $dir/target/\$t/release/coolifyctl\n");
    chmod("$dir/bin/cargo", 0755);
    $process = proc_open(
        ['bash', dirname(__DIR__, 2).'/scripts/kubernetes-assets.sh', ...$args, "$dir/out"],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        null,
        ['PATH' => "$dir/bin:/usr/local/bin:/usr/bin:/bin", 'HOME' => $dir, 'CARGO_TARGET_DIR' => "$dir/target"],
    );
    $output = stream_get_contents($pipes[1]);

    return ['exit' => proc_close($process), 'output' => $output, 'dir' => $dir];
}

const KUBERNETES_ASSETS_ARGS = ['1.2.3', 'https://x.test/rel/', 'ghcr.io/example/fork', 'oci://ghcr.io/example/fork/charts'];

afterEach(function () {
    exec('rm -rf '.escapeshellarg(sys_get_temp_dir()).'/coolify-k8s-assets-*');
});

it('builds coolifyctl for both architectures with the addresses of the fork', function (string $arch, string $target) {
    $result = runKubernetesAssets(KUBERNETES_ASSETS_ARGS);
    $file = "{$result['dir']}/out/coolifyctl-linux-$arch";

    expect($result['exit'])->toBe(0, $result['output'])
        ->and(file_get_contents($file))->toBe("build --locked --release --target $target 1.2.3 https://x.test/rel ghcr.io/example/fork oci://ghcr.io/example/fork/charts/coolify\n")
        ->and(is_executable($file))->toBeTrue();
})->with([['amd64', 'x86_64-unknown-linux-musl'], ['arm64', 'aarch64-unknown-linux-musl']]);

it('packs the chart with the version and the addresses of the fork', function () {
    $result = runKubernetesAssets(KUBERNETES_ASSETS_ARGS);
    $read = fn (string $name) => Yaml::parse(shell_exec('tar xzOf '.escapeshellarg("{$result['dir']}/out/coolify-chart-1.2.3.tgz")." coolify/$name"));
    $values = $read('values.yaml');

    expect($read('Chart.yaml'))->toMatchArray(['version' => '1.2.3', 'appVersion' => '1.2.3'])
        ->and($values['image']['repository'])->toBe('ghcr.io/example/fork')
        ->and($values['chart'])->toBe('oci://ghcr.io/example/fork/charts/coolify')
        ->and($values['env'])->toBe([
            'COOLIFY_CDN' => 'https://x.test/rel',
            'VERSIONS_URL' => 'https://x.test/rel/versions.json',
            'RELEASES_URL' => 'https://x.test/rel/releases.json',
        ])
        ->and(Yaml::parseFile(dirname(__DIR__, 2).'/kubernetes/chart/coolify/values.yaml')['env'])->toBe([]);
});

it('refuses wrong arguments', function (int $index, string $value) {
    $args = KUBERNETES_ASSETS_ARGS;
    $args[$index] = $value;
    $result = runKubernetesAssets($args);

    expect($result['exit'])->toBe(1)
        ->and(is_dir("{$result['dir']}/out"))->toBeFalse();
})->with([
    [0, 'latest'],
    [1, 'http://x.test'],
    [1, 'https://x.test/"'],
    [2, 'ghcr.io/Example'],
    [3, 'https://ghcr.io/example'],
]);
