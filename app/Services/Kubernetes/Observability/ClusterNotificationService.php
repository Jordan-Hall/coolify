<?php

namespace App\Services\Kubernetes\Observability;

use App\Models\KubernetesCluster;
use App\Models\KubernetesClusterEvent;
use App\Models\Team;
use App\Notifications\Kubernetes\ClusterEventNotification;
use Illuminate\Support\Facades\Notification;

/** Emits Kubernetes cluster events and dispatches real Laravel notifications through existing team channels. */
final class ClusterNotificationService
{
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
    ): KubernetesClusterEvent {
        $team = Team::query()->find($cluster->team_id);
        $event = KubernetesClusterEvent::create([
            'team_id' => $cluster->team_id,
            'kubernetes_cluster_id' => $cluster->id,
            'event_type' => $eventType,
            'severity' => $severity,
            'title' => $title,
            'message' => $message,
            'channels_notified' => [],
            'payload' => $payload,
            'notified_at' => now(),
        ]);

        $channels = [];
        if ($team instanceof Team) {
            $notification = new ClusterEventNotification($cluster, $event);
            $via = $notification->via($team);
            $channels = array_values(array_map(
                fn (string $class): string => strtolower(str_replace('Channel', '', class_basename($class))),
                $via,
            ));
            if ($via !== []) {
                Notification::send($team, $notification);
            }
            $event->update(['channels_notified' => $channels]);
        }

        auditLog('kubernetes.cluster.event', [
            'resource' => 'kubernetes_cluster',
            'team_id' => $cluster->team_id,
            'cluster_uuid' => $cluster->uuid,
            'event_type' => $eventType,
            'severity' => $severity,
            'channels' => $channels,
        ]);

        return $event->refresh();
    }
}
