<?php

namespace App\Services\Kubernetes\Provisioning;

use App\Models\KubernetesServer;
use App\Models\PrivateKey;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

final class CoolifySshRunner implements ServerSshRunner
{
    public function probe(KubernetesServer $server): array
    {
        $privateKey = $this->requirePrivateKey($server);
        $hostKey = $this->scanHostKey($server);

        $script = <<<'SH'
set -eu
OS_NAME=$(. /etc/os-release 2>/dev/null && printf '%s' "${PRETTY_NAME:-unknown}" || uname -s)
KERNEL=$(uname -r)
K3S_READY=0
if command -v systemctl >/dev/null 2>&1 && (command -v curl >/dev/null 2>&1 || command -v k3s >/dev/null 2>&1); then
  K3S_READY=1
fi
printf 'OS=%s\nKERNEL=%s\nK3S_READY=%s\n' "$OS_NAME" "$KERNEL" "$K3S_READY"
SH;

        $output = $this->runSsh($server, $privateKey, $hostKey['line'], $script, 30);
        $parsed = $this->parseKeyValues($output);

        return [
            'ssh_host_key_fingerprint' => $hostKey['fingerprint'],
            'os_info' => [
                'os' => $parsed['OS'] ?? 'unknown',
                'kernel' => $parsed['KERNEL'] ?? 'unknown',
                'k3s_ready' => ($parsed['K3S_READY'] ?? '0') === '1',
            ],
        ];
    }

    public function patchPackages(KubernetesServer $server, array $packages = []): array
    {
        $privateKey = $this->requirePrivateKey($server);
        foreach ($packages as $pkg) {
            if (! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9.+_-]{0,127}$/', $pkg)) {
                throw new KubernetesException(ErrorCode::Invalid, "Invalid package name '{$pkg}'.");
            }
        }

        $hostKey = $this->scanHostKey($server);
        if ($server->host_key_check_mode === 'strict' && filled($server->ssh_host_key_fingerprint) && $server->ssh_host_key_fingerprint !== $hostKey['fingerprint']) {
            throw new KubernetesException(ErrorCode::Conflict, 'SSH host key mismatch detected before patching.');
        }

        $pkgArgs = implode(' ', array_map('escapeshellarg', $packages));
        $sudo = $server->user === 'root' ? '' : 'sudo -n ';
        $upgradeCmd = $packages === []
            ? "{$sudo}DEBIAN_FRONTEND=noninteractive apt-get -y -o Dpkg::Options::=\"--force-confdef\" -o Dpkg::Options::=\"--force-confold\" upgrade"
            : "{$sudo}DEBIAN_FRONTEND=noninteractive apt-get -y -o Dpkg::Options::=\"--force-confdef\" -o Dpkg::Options::=\"--force-confold\" install --only-upgrade {$pkgArgs}";

        $script = <<<SH
set -eu
if command -v apt-get >/dev/null 2>&1; then
  {$sudo}apt-get update -qq
  {$upgradeCmd}
  PENDING=\$(apt list --upgradable 2>/dev/null | tail -n +2 | wc -l | tr -d ' ')
elif command -v dnf >/dev/null 2>&1; then
  {$sudo}dnf -y upgrade {$pkgArgs}
  PENDING=\$(dnf check-update -q 2>/dev/null | awk 'NF >= 3 {c++} END {print c+0}')
else
  echo "No supported package manager (apt-get or dnf) found." >&2
  exit 1
fi
printf '\nCOOLIFY_PENDING_UPDATES=%s\n' "\${PENDING:-0}"
SH;

        $output = $this->runSsh($server, $privateKey, $hostKey['line'], $script, 600);
        $pending = 0;
        if (preg_match('/COOLIFY_PENDING_UPDATES=([0-9]+)/', $output, $m)) {
            $pending = (int) $m[1];
        }

        return [
            'patched_packages' => $packages,
            'pending_updates' => $pending,
            'output' => Str::limit(trim($output), 4000, ''),
        ];
    }

    private function requirePrivateKey(KubernetesServer $server): PrivateKey
    {
        $privateKey = $server->privateKey()->first();
        if (! $privateKey instanceof PrivateKey || blank($privateKey->private_key)) {
            throw new KubernetesException(ErrorCode::Refused, 'An SSH private key must be attached to the server before connecting.');
        }

        return $privateKey;
    }

    /** @return array{fingerprint: string, line: string} */
    private function scanHostKey(KubernetesServer $server): array
    {
        $scan = Process::timeout(15)->run([
            'ssh-keyscan',
            '-p',
            (string) $server->port,
            '-T',
            '10',
            (string) $server->ip,
        ]);

        $lines = array_values(array_filter(
            array_map('trim', explode("\n", $scan->output())),
            fn (string $line): bool => $line !== '' && ! str_starts_with($line, '#'),
        ));

        if (! $scan->successful() || $lines === []) {
            throw new KubernetesException(ErrorCode::Unreachable, "Unable to retrieve SSH host key from {$server->ip}:{$server->port}.");
        }

        $keyLine = $lines[0];
        $fpProc = Process::timeout(10)->input($keyLine."\n")->run(['ssh-keygen', '-lf', '-']);
        if (! $fpProc->successful() || ! preg_match('/(SHA256:[A-Za-z0-9+\/=]+)/', $fpProc->output(), $match)) {
            throw new KubernetesException(ErrorCode::Unreachable, "Unable to compute SSH host key fingerprint for {$server->ip}:{$server->port}.");
        }

        return ['fingerprint' => $match[1], 'line' => $keyLine];
    }

    private function runSsh(KubernetesServer $server, PrivateKey $privateKey, string $knownHostLine, string $script, int $timeout): string
    {
        $keyPath = tempnam(sys_get_temp_dir(), 'coolify-k8s-key-');
        $hostsPath = tempnam(sys_get_temp_dir(), 'coolify-k8s-hosts-');
        if ($keyPath === false || $hostsPath === false) {
            throw new KubernetesException(ErrorCode::Unreachable, 'Unable to allocate temporary SSH files.');
        }

        try {
            file_put_contents($keyPath, rtrim((string) $privateKey->private_key)."\n");
            chmod($keyPath, 0600);
            file_put_contents($hostsPath, $knownHostLine."\n");
            chmod($hostsPath, 0600);

            $strict = $server->host_key_check_mode === 'disabled' ? 'no' : 'yes';
            $result = Process::timeout($timeout)
                ->input($script)
                ->run([
                    'ssh',
                    '-i', $keyPath,
                    '-p', (string) $server->port,
                    '-o', 'BatchMode=yes',
                    '-o', 'ConnectTimeout=15',
                    '-o', "StrictHostKeyChecking={$strict}",
                    '-o', "UserKnownHostsFile={$hostsPath}",
                    "{$server->user}@{$server->ip}",
                    '--',
                    'sh', '-s',
                ]);

            if (! $result->successful()) {
                $err = trim($result->errorOutput() ?: $result->output() ?: 'SSH command failed.');
                throw new KubernetesException(ErrorCode::Unreachable, "SSH execution failed on {$server->ip}: {$err}");
            }

            return $result->output();
        } finally {
            @unlink($keyPath);
            @unlink($hostsPath);
        }
    }

    /** @return array<string, string> */
    private function parseKeyValues(string $output): array
    {
        $out = [];
        foreach (explode("\n", $output) as $line) {
            if (str_contains($line, '=')) {
                [$k, $v] = explode('=', trim($line), 2);
                $out[$k] = $v;
            }
        }

        return $out;
    }
}
