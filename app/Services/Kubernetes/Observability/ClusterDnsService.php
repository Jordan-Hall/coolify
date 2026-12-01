<?php

namespace App\Services\Kubernetes\Observability;

use App\Models\KubernetesDnsRecord;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;

/** Syncs, replaces, and releases DNS records for KubernetesWorkload hostnames targeting the cluster ingress endpoint. */
final class ClusterDnsService
{
    /** @return list<KubernetesDnsRecord> */
    public static function syncWorkload(KubernetesWorkload $workload, ?string $targetOverride = null, ?string $zoneName = null): array
    {
        $cfg = is_array($workload->cluster->observability_config) ? $workload->cluster->observability_config : [];
        $target = trim((string) ($targetOverride ?? ($cfg['ingress_ip'] ?? null) ?? parse_url((string) $workload->cluster->endpoint, PHP_URL_HOST) ?? ''));
        if ($target === '' || (! filter_var($target, FILTER_VALIDATE_IP) && ! filter_var($target, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))) {
            throw new KubernetesException(ErrorCode::Invalid, 'Cluster ingress IP or valid hostname target is required for DNS sync.');
        }
        $recordType = filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? 'AAAA'
            : (filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? 'A' : 'CNAME');

        $hosts = [];
        foreach (is_array($workload->domain_routes) ? $workload->domain_routes : [] as $route) {
            $url = is_array($route) ? (string) ($route['domain'] ?? '') : (string) $route;
            $host = parse_url(str_contains($url, '://') ? $url : "https://{$url}", PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                $hosts[] = strtolower($host);
            }
        }
        $hosts = array_values(array_unique($hosts));
        $records = [];

        foreach ($hosts as $hostname) {
            $records[] = KubernetesDnsRecord::updateOrCreate(
                ['kubernetes_workload_id' => $workload->id, 'hostname' => $hostname],
                [
                    'team_id' => $workload->team_id,
                    'record_type' => $recordType,
                    'target' => $target,
                    'zone_name' => $zoneName ?? implode('.', array_slice(explode('.', $hostname), -2)),
                    'status' => 'synced',
                    'last_synced_at' => now(),
                ],
            );
        }

        return $records;
    }

    public static function releaseHostname(KubernetesWorkload $workload, string $hostname): bool
    {
        return KubernetesDnsRecord::query()
            ->where('kubernetes_workload_id', $workload->id)
            ->where('hostname', strtolower(trim($hostname)))
            ->delete() > 0;
    }
}
