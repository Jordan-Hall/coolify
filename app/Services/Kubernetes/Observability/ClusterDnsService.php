<?php

namespace App\Services\Kubernetes\Observability;

use App\Models\DnsProviderZone;
use App\Models\KubernetesDnsRecord;
use App\Models\KubernetesWorkload;
use App\Models\ManagedDnsRecord;
use App\Services\Dns\CloudflareDnsProvider;
use App\Services\Dns\ManagedDnsRecordCleanup;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use Throwable;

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
        if ($hosts === []) {
            return [];
        }

        $provider = app(CloudflareDnsProvider::class);
        $cleanup = app(ManagedDnsRecordCleanup::class);
        $records = [];

        foreach ($hosts as $hostname) {
            $zones = $provider->findZones((int) $workload->team_id, $hostname);
            $zone = filled($zoneName)
                ? $zones->first(fn (DnsProviderZone $z): bool => strtolower($z->name) === strtolower(trim((string) $zoneName)))
                : $zones->first();

            if (! $zone instanceof DnsProviderZone) {
                throw new KubernetesException(
                    ErrorCode::Refused,
                    "No configured DNS provider zone found for hostname '{$hostname}'. Connect a DNS provider integration for this team before syncing DNS.",
                );
            }

            $stale = ManagedDnsRecord::query()
                ->where('team_id', $workload->team_id)
                ->where('name', $hostname)
                ->where('content', '!=', $target)
                ->whereHas('references', fn ($query) => $query
                    ->where('resource_type', $workload->getMorphClass())
                    ->where('resource_id', $workload->getKey()))
                ->get();
            foreach ($stale as $oldRecord) {
                $cleanup->release($oldRecord, [[$workload->getMorphClass(), $workload->getKey()]], true);
            }

            try {
                $provider->createRecord($zone, $hostname, $target, $workload, proxied: false, roundRobin: false);
            } catch (Throwable $e) {
                throw new KubernetesException(ErrorCode::Unreachable, "DNS provider sync failed for {$hostname}: {$e->getMessage()}");
            }

            $records[] = KubernetesDnsRecord::updateOrCreate(
                ['kubernetes_workload_id' => $workload->id, 'hostname' => $hostname],
                [
                    'team_id' => $workload->team_id,
                    'record_type' => $recordType,
                    'target' => $target,
                    'zone_name' => $zone->name,
                    'status' => 'synced',
                    'last_synced_at' => now(),
                ],
            );
        }

        return $records;
    }

    public static function releaseHostname(KubernetesWorkload $workload, string $hostname): bool
    {
        $normalized = strtolower(trim($hostname));
        $cleanup = app(ManagedDnsRecordCleanup::class);

        $managed = ManagedDnsRecord::query()
            ->where('team_id', $workload->team_id)
            ->where('name', $normalized)
            ->whereHas('references', fn ($query) => $query
                ->where('resource_type', $workload->getMorphClass())
                ->where('resource_id', $workload->getKey()))
            ->get();

        foreach ($managed as $record) {
            $cleanup->release($record, [[$workload->getMorphClass(), $workload->getKey()]], true);
        }

        return KubernetesDnsRecord::query()
            ->where('kubernetes_workload_id', $workload->id)
            ->where('hostname', $normalized)
            ->delete() > 0;
    }
}
