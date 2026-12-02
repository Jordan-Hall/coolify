<?php

namespace App\Services\Kubernetes\Observability;

use App\Models\DnsProviderZone;
use App\Models\KubernetesWorkload;
use App\Models\ManagedDnsRecord;
use App\Services\Dns\CloudflareDnsProvider;
use App\Services\Dns\ManagedDnsRecordCleanup;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Database\Eloquent\Collection;
use Throwable;

/** Syncs Kubernetes workload domains into Coolify's existing ManagedDnsRecord & CloudflareDnsProvider pipeline. */
final class ClusterDnsService
{
    /** @return Collection<int, ManagedDnsRecord> */
    public static function forWorkload(KubernetesWorkload $workload): Collection
    {
        return ManagedDnsRecord::query()
            ->where('team_id', $workload->team_id)
            ->whereHas('references', fn ($query) => $query
                ->where('resource_type', $workload->getMorphClass())
                ->where('resource_id', $workload->getKey()))
            ->with('zone')
            ->orderBy('name')
            ->get();
    }

    /** @return list<ManagedDnsRecord> */
    public static function syncWorkload(KubernetesWorkload $workload, ?string $targetOverride = null, ?string $zoneName = null): array
    {
        $cfg = is_array($workload->cluster->observability_config) ? $workload->cluster->observability_config : [];
        $target = trim((string) ($targetOverride ?? ($cfg['ingress_ip'] ?? null) ?? parse_url((string) $workload->cluster->endpoint, PHP_URL_HOST) ?? ''));
        if ($target === '' || (! filter_var($target, FILTER_VALIDATE_IP) && ! filter_var($target, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))) {
            throw new KubernetesException(ErrorCode::Invalid, 'Cluster ingress IP or valid hostname target is required for DNS sync.');
        }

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

            try {
                $record = $provider->createRecord($zone, $hostname, $target, $workload, proxied: false, roundRobin: true);
            } catch (Throwable $e) {
                throw new KubernetesException(ErrorCode::Unreachable, "DNS provider sync failed for {$hostname}: {$e->getMessage()}");
            }

            foreach ($stale as $oldRecord) {
                $cleanup->release($oldRecord, [[$workload->getMorphClass(), $workload->getKey()]], true);
            }

            $records[] = $record->loadMissing('zone');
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

        if ($managed->isEmpty()) {
            return false;
        }

        foreach ($managed as $record) {
            $cleanup->release($record, [[$workload->getMorphClass(), $workload->getKey()]], true);
        }

        return true;
    }
}
