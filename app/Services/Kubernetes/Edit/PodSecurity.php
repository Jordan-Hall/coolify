<?php

namespace App\Services\Kubernetes\Edit;

use stdClass;

/** What in a pod reaches out of it: to the server, to other pods or to the API of the cluster. */
final class PodSecurity
{
    private const array VOLUMES = ['configMap', 'csi', 'downwardAPI', 'emptyDir', 'ephemeral', 'persistentVolumeClaim', 'projected', 'secret'];

    private const array CAPABILITIES = [
        'AUDIT_WRITE', 'CHOWN', 'DAC_OVERRIDE', 'FOWNER', 'FSETID', 'KILL', 'MKNOD', 'NET_BIND_SERVICE', 'SETFCAP', 'SETGID', 'SETPCAP', 'SETUID', 'SYS_CHROOT',
    ];

    private const array SYSCTLS = [
        'kernel.shm_rmid_forced', 'net.ipv4.ip_local_port_range', 'net.ipv4.ip_unprivileged_port_start', 'net.ipv4.tcp_syncookies', 'net.ipv4.ping_group_range',
        'net.ipv4.ip_local_reserved_ports', 'net.ipv4.tcp_keepalive_time', 'net.ipv4.tcp_fin_timeout', 'net.ipv4.tcp_keepalive_intvl', 'net.ipv4.tcp_keepalive_probes',
    ];

    /** @return list<string> */
    public static function reaches(?stdClass $spec): array
    {
        if ($spec === null) {
            return [];
        }
        $found = [];
        foreach (['hostNetwork' => 'the network of the server', 'hostPID' => 'the processes of the server', 'hostIPC' => 'the shared memory of the server'] as $field => $text) {
            ($spec->$field ?? false) === true && $found[] = "It uses $text.";
        }
        foreach ($spec->volumes ?? [] as $volume) {
            foreach (array_keys((array) $volume) as $source) {
                if ($source !== 'name' && ! in_array($source, self::VOLUMES, true)) {
                    $found[] = "It mounts a volume of the kind $source: ".json_encode($volume->$source).'.';
                }
            }
            // It stands for any login of the namespace.
            foreach ($volume->projected->sources ?? [] as $source) {
                isset($source->serviceAccountToken) && $found[] = "Volume $volume->name holds a token of its service account.";
                (isset($source->clusterTrustBundle) || isset($source->podCertificate)) && $found[] = "Volume $volume->name holds certificates of the cluster.";
            }
            isset($volume->csi) && $found[] = 'It mounts a volume of the driver '.json_encode($volume->csi).'.';
        }
        $found[] = 'It runs as the service account '.($spec->serviceAccountName ?? $spec->serviceAccount ?? 'default').'.';
        ($spec->automountServiceAccountToken ?? true) === true && $found[] = 'It holds the token of its service account.';
        filled($spec->nodeName ?? null) && $found[] = "It goes around the scheduler, to the server $spec->nodeName.";
        filled($spec->runtimeClassName ?? null) && $found[] = "It runs with the runtime class $spec->runtimeClassName.";
        str_starts_with((string) ($spec->priorityClassName ?? ''), 'system-') && $found[] = 'It has the priority of a part of the cluster.';
        foreach ($spec->securityContext->sysctls ?? [] as $sysctl) {
            in_array($sysctl->name ?? '', self::SYSCTLS, true) || $found[] = 'It changes the kernel setting '.($sysctl->name ?? '').'.';
        }
        self::context('The pod', $spec->securityContext ?? null, $found);
        foreach (['initContainers', 'containers', 'ephemeralContainers'] as $list) {
            foreach ($spec->$list ?? [] as $container) {
                $name = 'Container '.($container->name ?? '');
                $context = $container->securityContext ?? null;
                ($context->privileged ?? false) === true && $found[] = "$name is privileged.";
                foreach ($context->capabilities->add ?? [] as $capability) {
                    in_array($capability, self::CAPABILITIES, true) || $found[] = "$name has the capability $capability.";
                }
                ! in_array($context->procMount ?? 'Default', ['Default'], true) && $found[] = "$name sees all of /proc.";
                foreach ($container->ports ?? [] as $port) {
                    ($port->hostPort ?? 0) !== 0 && $found[] = "$name takes the port $port->hostPort of the server.";
                }
                foreach (['livenessProbe', 'readinessProbe', 'startupProbe'] as $probe) {
                    foreach (['httpGet', 'tcpSocket'] as $kind) {
                        filled($container->$probe->$kind->host ?? null) && $found[] = "$name makes the server call {$container->$probe->$kind->host}.";
                    }
                }
                foreach (['postStart', 'preStop'] as $hook) {
                    foreach (['httpGet', 'tcpSocket'] as $kind) {
                        filled($container->lifecycle->$hook->$kind->host ?? null) && $found[] = "$name makes the server call {$container->lifecycle->$hook->$kind->host}.";
                    }
                }
                self::context($name, $context, $found);
            }
        }

        return array_values(array_unique($found));
    }

    /** @return list<string> What the new one reaches and the old one did not. */
    public static function added(?stdClass $before, ?stdClass $after): array
    {
        return array_values(array_diff(self::reaches($after), self::reaches($before ?? new stdClass)));
    }

    /** @param list<string> $found */
    private static function context(string $name, ?stdClass $context, array &$found): void
    {
        ($context->seccompProfile->type ?? null) === 'Unconfined' && $found[] = "$name has no seccomp profile.";
        ($context->appArmorProfile->type ?? null) === 'Unconfined' && $found[] = "$name has no AppArmor profile.";
        filled($context->seLinuxOptions->user ?? null) && $found[] = "$name has the SELinux user {$context->seLinuxOptions->user}.";
        filled($context->seLinuxOptions->role ?? null) && $found[] = "$name has the SELinux role {$context->seLinuxOptions->role}.";
        $type = $context->seLinuxOptions->type ?? '';
        in_array($type, ['', 'container_t', 'container_init_t', 'container_kvm_t', 'container_engine_t'], true) || $found[] = "$name has the SELinux type $type.";
        ($context->windowsOptions->hostProcess ?? false) === true && $found[] = "$name is a process of the server.";
    }
}
