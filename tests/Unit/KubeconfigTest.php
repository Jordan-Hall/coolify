<?php

use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\Kubeconfig;
use Symfony\Component\Yaml\Yaml;

const PEM = "-----BEGIN CERTIFICATE-----\nabc\n-----END CERTIFICATE-----\n";

function kubeconfig(array $cluster = [], array $user = [], array $top = []): string
{
    return Yaml::dump($top + [
        'apiVersion' => 'v1', 'kind' => 'Config', 'current-context' => 'main',
        'clusters' => [['name' => 'c', 'cluster' => $cluster + ['server' => 'https://10.0.0.1:6443', 'certificate-authority-data' => base64_encode(PEM)]]],
        'users' => [['name' => 'u', 'user' => $user ?: ['token' => 'secret-token']]],
        'contexts' => [['name' => 'other', 'context' => ['cluster' => 'x', 'user' => 'u']], ['name' => 'main', 'context' => ['cluster' => 'c', 'user' => 'u']]],
    ], 8);
}

it('reads the endpoint, the authority and the token', function () {
    expect(Kubeconfig::credential(kubeconfig())->toArray())->toBe(['server' => 'https://10.0.0.1:6443', 'ca' => PEM, 'token' => 'secret-token']);
});

it('reads a client certificate and the name of the server', function () {
    $credential = Kubeconfig::credential(kubeconfig(['tls-server-name' => 'kubernetes'], ['client-certificate-data' => base64_encode(PEM), 'client-key-data' => chunk_split(base64_encode(PEM), 10)]));

    expect($credential->toArray())->toBe(['server' => 'https://10.0.0.1:6443', 'ca' => PEM, 'server_name' => 'kubernetes', 'client_certificate' => PEM, 'client_key' => PEM]);
});

it('refuses everything that runs a program, reads a file or weakens the connection', function (array $cluster, array $user) {
    expect(fn () => Kubeconfig::credential(kubeconfig($cluster, $user)))->toThrow(InvalidArgumentException::class, 'This kubeconfig cannot be used');
})->with([
    'exec' => [[], ['exec' => ['command' => 'sh', 'args' => ['-c', 'id']]]],
    'exec beside a token' => [[], ['token' => 'x', 'exec' => ['command' => 'sh']]],
    'auth provider' => [[], ['auth-provider' => ['name' => 'oidc']]],
    'token file' => [[], ['tokenFile' => '/etc/passwd']],
    'certificate file' => [[], ['client-certificate' => '/a', 'client-key' => '/b']],
    'key file' => [[], ['token' => 'x', 'client-key' => '/b']],
    'password' => [[], ['username' => 'a', 'password' => 'b']],
    'impersonation' => [[], ['token' => 'x', 'as' => 'system:admin']],
    'impersonated groups' => [[], ['token' => 'x', 'as-groups' => ['system:masters']]],
    'no verification' => [['insecure-skip-tls-verify' => true], []],
    'authority file' => [['certificate-authority' => '/a'], []],
    'proxy' => [['proxy-url' => 'http://proxy.test'], []],
]);

it('refuses what is not a usable kubeconfig', function (string $text, string $reason) {
    expect(fn () => Kubeconfig::credential($text))->toThrow(InvalidArgumentException::class, $reason);
})->with([
    ['', 'not a kubeconfig'],
    ['hello', 'not a kubeconfig'],
    ['{kind: Pod, clusters: []}', 'not a kubeconfig'],
    ["a: [\nsecret", 'not valid YAML'],
    [str_repeat('x', 1024 * 1024 + 1), 'too large'],
    [fn () => kubeconfig(user: ['token' => ' ']), 'no token'],
    [fn () => kubeconfig(['server' => '']), 'no server'],
    [fn () => kubeconfig(['certificate-authority-data' => 'x']), 'certificate-authority-data'],
    [fn () => kubeconfig(top: ['current-context' => 'gone']), 'no context "gone"'],
    [fn () => kubeconfig(top: ['current-context' => 'other']), 'no cluster'],
    [fn () => kubeconfig(top: ['current-context' => '']), 'Choose one'],
    [fn () => kubeconfig(top: ['users' => 'x']), 'no user'],
    [fn () => kubeconfig(top: ['contexts' => [['name' => 'main']]]), 'no context for this context'],
]);

it('never creates an object from the YAML', function () {
    expect(fn () => Kubeconfig::credential('!php/object \'O:8:"stdClass":0:{}\''))->toThrow(InvalidArgumentException::class);
});

it('lists the contexts with the current one first, and uses the chosen one', function () {
    $text = kubeconfig(top: ['contexts' => [['name' => 'a', 'context' => ['cluster' => 'c', 'user' => 'u']], ['name' => 'main', 'context' => ['cluster' => 'x', 'user' => 'u']]]]);

    expect(Kubeconfig::contexts($text))->toBe(['main', 'a'])
        ->and(Kubeconfig::credential($text, 'a')->token)->toBe('secret-token');
});

it('uses the only context when none is current', function () {
    expect(Kubeconfig::credential(kubeconfig(top: ['current-context' => null, 'contexts' => [['name' => 'a', 'context' => ['cluster' => 'c', 'user' => 'u']]]]))->server)->toBe('https://10.0.0.1:6443');
});

it('does not show the secrets of a credential in a dump', function () {
    expect(print_r(new Credential('https://a.test', token: 'secret-token', clientKey: 'secret-key'), true))->not->toContain('secret');
});
