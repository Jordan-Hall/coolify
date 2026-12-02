<?php

use App\Models\InstanceSettings;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\Helm\ChartSource;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
    Http::preventStrayRequests();
    $this->tgz = "\x1f\x8bpackage";
    $this->digest = hash('sha256', $this->tgz);
    $this->why = function (ChartSource $source, string $name = 'web', string $version = '1.2.3'): array {
        try {
            $source->package($name, $version);
        } catch (KubernetesException $exception) {
            return [$exception->reason, $exception->getMessage()];
        }

        return [null, null];
    };
    $this->index = fn (string $url = 'web-1.2.3.tgz', ?string $digest = null): string => <<<YAML
        apiVersion: v1
        entries:
          web-extra:
          - version: 1.2.3
            urls: [https://1.1.1.1/wrong.tgz]
          web:
          - version: 2.0.0
            urls:
            - https://1.1.1.1/newer.tgz
          - version: 1.2.3
            digest: "$digest"
            description: |
              text

              more
            urls:
            - $url
          zzz:
          - version: 1.2.3
            urls: [https://1.1.1.1/wrong.tgz]
        generated: "2026-01-01T00:00:00Z"
        YAML;
});

it('takes the package of a version from a repository', function () {
    Http::fake(['https://1.1.1.1/charts/index.yaml' => fn () => Http::response(($this->index)(digest: $this->digest)), 'https://1.1.1.1/charts/web-1.2.3.tgz' => fn () => Http::response($this->tgz)]);
    expect((new ChartSource('https://1.1.1.1/charts/'))->package('web', '1.2.3'))->toBe($this->tgz);
});

it('reads an index whose lists have no indent, and one of JSON', function () {
    $flat = "entries:\n  a: []\n  web:\n  - urls:\n    - web-1.2.3.tgz\n    version: 1.2.3\n";
    $json = json_encode(['entries' => ['web' => [['version' => '1.2.3', 'urls' => ['web-1.2.3.tgz']]]]]);
    Http::fake(['https://1.1.1.1/index.yaml' => Http::sequence()->push($flat)->push("entries:\n  web:\n    - urls:\n        - web-1.2.3.tgz\n      version: 1.2.3\n")->push($json), '*/web-1.2.3.tgz' => fn () => Http::response($this->tgz)]);
    foreach (range(1, 3) as $ignored) {
        expect((new ChartSource('https://1.1.1.1'))->package('web', '1.2.3'))->toBe($this->tgz);
    }
});

it('refuses what the repository does not have or that is not what it names', function () {
    Http::fake(['*/index.yaml' => fn () => Http::response(($this->index)(digest: str_repeat('a', 64))), '*.tgz' => fn () => Http::response($this->tgz)]);
    $source = new ChartSource('https://1.1.1.1/charts');
    expect(($this->why)($source, 'web', '9.9.9'))->toBe([ErrorCode::Invalid, 'The repository does not have web 9.9.9.'])
        ->and(($this->why)($source, 'none')[0])->toBe(ErrorCode::Invalid)
        ->and(($this->why)($source)[1])->toBe('The package is not the one that the repository names.');
});

it('refuses what is not a package, or is too large', function () {
    Http::fake(['*/index.yaml' => fn () => Http::response(($this->index)()), '*.tgz' => Http::sequence()->push('<html>')->push("\x1f\x8b".str_repeat('a', ChartSource::MOST_BYTES))->push('', 404)]);
    $source = new ChartSource('https://1.1.1.1/charts');
    expect(($this->why)($source)[1])->toBe('This is not the package of a chart (.tgz).')
        ->and(($this->why)($source)[0])->toBe(ErrorCode::TooLarge)
        ->and(($this->why)($source)[1])->toBe('The address of the chart answers with 404.');
});

it('gives a login only to whom it is for', function () {
    Http::fake([
        'https://1.1.1.1/index.yaml' => Http::response('', 302, ['Location' => 'https://8.8.8.8/index.yaml']),
        'https://8.8.8.8/index.yaml' => fn () => Http::response(($this->index)('https://1.1.1.1/a.tgz')),
        'https://1.1.1.1/a.tgz' => fn () => Http::response($this->tgz),
    ]);
    (new ChartSource('https://1.1.1.1', 'me', 'secret'))->package('web', '1.2.3');
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://1.1.1.1/index.yaml' && $request->hasHeader('Authorization', 'Basic '.base64_encode('me:secret')));
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://8.8.8.8/index.yaml' && ! $request->hasHeader('Authorization'));
});

it('does not give the login to a package on another host', function () {
    Http::fake(['https://1.1.1.1/index.yaml' => fn () => Http::response(($this->index)('https://8.8.8.8/a.tgz')), 'https://8.8.8.8/a.tgz' => fn () => Http::response($this->tgz)]);
    (new ChartSource('https://1.1.1.1', 'me', 'secret'))->package('web', '1.2.3');
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://8.8.8.8/a.tgz' && ! $request->hasHeader('Authorization'));
});

it('does not ask an address that Coolify may not reach', function (string $url) {
    Http::fake(['https://1.1.1.1/index.yaml' => Http::response('', 302, ['Location' => $url])]);
    expect(($this->why)(new ChartSource('https://1.1.1.1'))[0])->toBe(ErrorCode::Invalid);
    Http::assertSentCount(1);
})->with(['http://1.1.1.1/index.yaml', 'https://169.254.169.254/index.yaml', 'https://127.0.0.1/index.yaml', 'https://localhost/index.yaml', 'file:///etc/passwd']);

it('does not ask a package address that Coolify may not reach', function () {
    Http::fake(['*/index.yaml' => fn () => Http::response(($this->index)('https://169.254.169.254/a.tgz'))]);
    expect(($this->why)(new ChartSource('https://1.1.1.1'))[0])->toBe(ErrorCode::Invalid);
    Http::assertSentCount(1);
});

it('does not follow on and on', function () {
    Http::fake(['*' => Http::response('', 302, ['Location' => 'https://1.1.1.1/index.yaml'])]);
    expect(($this->why)(new ChartSource('https://1.1.1.1'))[1])->toBe('The address leads on and on.');
});

it('takes the package from a registry, with the token that it gives', function (string $address) {
    $manifest = json_encode(['layers' => [['mediaType' => 'application/other', 'digest' => 'sha256:'.str_repeat('b', 64)], ['mediaType' => 'application/vnd.cncf.helm.chart.content.v1.tar+gzip', 'digest' => "sha256:$this->digest"]]]);
    Http::fake([
        'https://1.1.1.1/v2/org/web/manifests/1.2.3_4' => fn (Request $request) => $request->hasHeader('Authorization', 'Bearer t') ? Http::response($manifest)
            : Http::response('', 401, ['WWW-Authenticate' => 'Bearer realm="https://8.8.8.8/token",service="registry",scope="x"']),
        'https://8.8.8.8/token*' => Http::response(['token' => 't']),
        "https://1.1.1.1/v2/org/web/blobs/sha256:$this->digest" => Http::response('', 307, ['Location' => 'https://9.9.9.9/blob']),
        'https://9.9.9.9/blob' => fn () => Http::response($this->tgz),
    ]);
    expect((new ChartSource($address))->package('web', '1.2.3+4'))->toBe($this->tgz);
    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://8.8.8.8/token?service=registry&scope=repository%3Aorg%2Fweb%3Apull'));
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://9.9.9.9/blob' && ! $request->hasHeader('Authorization'));
})->with(['oci://1.1.1.1/org', 'oci://1.1.1.1/org/web/']);

it('logs in to a registry that asks for the password itself', function () {
    $manifest = json_encode(['layers' => [['mediaType' => 'application/vnd.cncf.helm.chart.content.v1.tar+gzip', 'digest' => "sha256:$this->digest"]]]);
    Http::fake(['*/manifests/*' => fn () => Http::response($manifest), '*/blobs/*' => Http::response("\x1f\x8bother")]);
    expect(($this->why)(new ChartSource('oci://1.1.1.1/org', 'me', 'secret'))[1])->toBe('The package is not the one that the registry names.');
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Basic '.base64_encode('me:secret')));
});

it('gives the login of a registry to the place it gets its token from', function () {
    Http::fake([
        '*/manifests/*' => Http::response('', 401, ['WWW-Authenticate' => 'Bearer realm="https://8.8.8.8/token",service="registry"']),
        'https://8.8.8.8/token*' => Http::response([]),
    ]);
    expect(($this->why)(new ChartSource('oci://1.1.1.1/org', 'me', 'secret'))[1])->toBe('The registry does not let Coolify read this chart.');
    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://8.8.8.8/token') && $request->hasHeader('Authorization', 'Basic '.base64_encode('me:secret')));
});

it('refuses an address that is none', function (string $address) {
    Http::fake();
    expect(($this->why)(new ChartSource($address))[0])->toBe(ErrorCode::Invalid);
    Http::assertNothingSent();
})->with(['http://1.1.1.1', 'oci://', 'oci://me@1.1.1.1/a', 'oci://1.1.1.1/a?b', 'file:///etc', 'text']);
