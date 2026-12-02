<?php

function serviceTemplatesUrl(?string $cdn): string
{
    $code = 'require "vendor/autoload.php"; function_exists("env") || exit(1); echo (require "config/constants.php")["services"]["official"];';
    $env = 'env -u COOLIFY_CDN '.($cdn === null ? '' : 'COOLIFY_CDN='.escapeshellarg($cdn).' ');

    return trim((string) shell_exec('cd '.escapeshellarg(dirname(__DIR__, 2)).' && '.$env.escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($code)));
}

it('reads the service templates from the release source of the installation', function (?string $cdn, string $url) {
    expect(serviceTemplatesUrl($cdn))->toBe($url);
})->with([
    'upstream when unset' => [null, 'https://cdn.coollabs.io/coolify/service-templates-latest.json'],
    'upstream when empty' => ['', 'https://cdn.coollabs.io/coolify/service-templates-latest.json'],
    'custom source' => ['https://example.test/rel', 'https://example.test/rel/service-templates-latest.json'],
    'custom source with a slash' => ['https://example.test/rel/', 'https://example.test/rel/service-templates-latest.json'],
]);
