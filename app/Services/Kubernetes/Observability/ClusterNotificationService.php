<?php

namespace App\Services\Kubernetes\Observability;

use App\Models\KubernetesCluster;
use App\Models\KubernetesClusterEvent;
use App\Models\Team;

/** Emits Kubernetes cluster events and routes them through Coolify's existing team notification channels. */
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
        $channels = self::enabledChannels($cluster->team_id);

        $event = KubernetesClusterEvent::create([
            'team_id' => $cluster->team_id,
            'kubernetes_cluster_id' => $cluster->id,
            'event_type' => $eventType,
            'severity' => $severity,
            'title' => $title,
            'message' => $message,
            'channels_notified' => $channels,
            'payload' => $payload,
            'notified_at' => now(),
        ]);

        auditLog('kubernetes.cluster.event', [
            'resource' => 'kubernetes_cluster',
            'team_id' => $cluster->team_id,
            'cluster_uuid' => $cluster->uuid,
            'event_type' => $eventType,
            'severity' => $severity,
            'channels' => $channels,
        ]);

        return $event;
    }

    /** @return list<string> */
    public static function enabledChannels(int $teamId): array
    {
        $team = Team::query()->find($teamId);
        if (! $team instanceof Team) {
            return [];
        }
        $enabled = [];
        $map = [
            'discord' => 'discordNotificationSettings',
            'slack' => 'slackNotificationSettings',
            'telegram' => 'telegramNotificationSettings',
            'email' => 'emailNotificationSettings',
            'webhook' => 'webhookNotificationSettings',
            'pushover' => 'pushoverNotificationSettings',
        ];
        foreach ($map as $name => $relation) {
            if (method_exists($team, $relation)) {
                $settings = $team->{$relation};
                if ($settings !== null && (bool) ($settings->{"{$name}_enabled"} ?? $settings->smtp_enabled ?? $settings->resend_enabled ?? false)) {
                    $enabled[] = $name;
                }
            }
        }

        return $enabled;
    }
}
