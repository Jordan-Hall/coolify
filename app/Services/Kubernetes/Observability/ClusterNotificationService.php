<?php

namespace App\Services\Kubernetes\Observability;

use App\Models\AuditEvent;
use App\Models\KubernetesCluster;
use App\Models\Team;
use App\Notifications\Kubernetes\ClusterEventNotification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Notification;

/** Emits Kubernetes cluster events into Coolify's AuditEvent log and dispatches notifications through existing team channels. */
final class ClusterNotificationService
{
    public const string AUDIT_EVENT_NAME = 'kubernetes.cluster.event';

    public const array EVENT_TYPES = [
        'cluster_unreachable',
        'pod_crashloop',
        'deploy_succeeded',
        'deploy_failed',
        'backup_failed',
        'scan_blocked',
        'disk_pressure',
    ];

    /** @param array<string, mixed> $payload */
    public static function emit(
        KubernetesCluster $cluster,
        string $eventType,
        string $severity,
        string $title,
        string $message,
        array $payload = [],
    ): AuditEvent {
        $team = Team::query()->find($cluster->team_id);
        $channels = [];

        if ($team instanceof Team) {
            $notification = new ClusterEventNotification($cluster, $eventType, $severity, $title, $message, $payload);
            $via = $notification->via($team);
            $channels = array_values(array_map(
                fn (string $class): string => strtolower(str_replace('Channel', '', class_basename($class))),
                $via,
            ));
            if ($via !== []) {
                Notification::send($team, $notification);
            }
        }

        $level = match ($severity) {
            'critical', 'error' => 'error',
            'warning' => 'warning',
            default => 'info',
        };

        return AuditEvent::query()->create([
            'team_id' => $cluster->team_id,
            'event' => self::AUDIT_EVENT_NAME,
            'source' => 'kubernetes',
            'action' => $eventType,
            'level' => $level,
            'actor_type' => 'system',
            'resource_type' => 'kubernetes_cluster',
            'resource_uuid' => $cluster->uuid,
            'resource_name' => $cluster->name,
            'description' => $title,
            'metadata' => AuditEvent::redact([
                'event_type' => $eventType,
                'severity' => $severity,
                'title' => $title,
                'message' => $message,
                'channels_notified' => $channels,
                'payload' => $payload,
                'notified_at' => now()->toIso8601String(),
            ]),
        ]);
    }

    /** @return Collection<int, AuditEvent> */
    public static function eventsForCluster(KubernetesCluster $cluster, int $limit = 100): Collection
    {
        return AuditEvent::query()
            ->where('team_id', $cluster->team_id)
            ->where('event', self::AUDIT_EVENT_NAME)
            ->where('resource_uuid', $cluster->uuid)
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }
}
