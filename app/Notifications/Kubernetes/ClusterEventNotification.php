<?php

namespace App\Notifications\Kubernetes;

use App\Models\KubernetesCluster;
use App\Models\KubernetesClusterEvent;
use App\Notifications\CustomEmailNotification;
use App\Notifications\Dto\DiscordMessage;
use App\Notifications\Dto\PushoverMessage;
use App\Notifications\Dto\SlackMessage;
use Illuminate\Notifications\Messages\MailMessage;

/** Dispatches Kubernetes cluster events over Coolify's existing team notification channels. */
class ClusterEventNotification extends CustomEmailNotification
{
    public function __construct(
        public KubernetesCluster $cluster,
        public KubernetesClusterEvent $event,
    ) {
        $this->onQueue('high');
    }

    public function via(object $notifiable): array
    {
        if (! method_exists($notifiable, 'getEnabledChannels')) {
            return [];
        }

        return $notifiable->getEnabledChannels($this->coolifyEventKey());
    }

    public function coolifyEventKey(): string
    {
        return match ($this->event->event_type) {
            'deploy_succeeded' => 'deployment_success',
            'deploy_failed', 'scan_blocked' => 'deployment_failure',
            'backup_failed' => 'backup_failure',
            'cluster_unreachable', 'disk_pressure' => 'server_unreachable',
            default => 'status_change',
        };
    }

    public function toMail(?object $notifiable = null): MailMessage
    {
        return (new MailMessage)
            ->subject("Coolify Kubernetes [{$this->cluster->name}]: {$this->event->title}")
            ->line($this->event->message)
            ->line("Cluster: {$this->cluster->name} | Event: {$this->event->event_type} | Severity: {$this->event->severity}");
    }

    public function toDiscord(): DiscordMessage
    {
        $color = match ($this->event->severity) {
            'critical' => DiscordMessage::errorColor(),
            'warning' => DiscordMessage::warningColor(),
            default => DiscordMessage::successColor(),
        };

        $msg = new DiscordMessage(
            title: "[{$this->cluster->name}] {$this->event->title}",
            description: $this->event->message,
            color: $color,
            isCritical: $this->event->severity === 'critical',
        );
        $msg->addField(name: 'Event', value: $this->event->event_type, inline: true);
        $msg->addField(name: 'Severity', value: $this->event->severity, inline: true);

        return $msg;
    }

    public function toSlack(): SlackMessage
    {
        return new SlackMessage(
            title: "[{$this->cluster->name}] {$this->event->title}",
            description: $this->event->message,
        );
    }

    /** @return array<string, mixed> */
    public function toTelegram(): array
    {
        return [
            'message' => "Coolify Kubernetes [{$this->cluster->name}]: {$this->event->title}\n{$this->event->message}",
        ];
    }

    public function toPushover(): PushoverMessage
    {
        return new PushoverMessage(
            title: "[{$this->cluster->name}] {$this->event->title}",
            message: $this->event->message,
            level: $this->event->severity === 'critical' ? 'error' : 'info',
        );
    }

    /** @return array<string, mixed> */
    public function toWebhook(): array
    {
        return [
            'success' => $this->event->severity === 'info',
            'event' => 'kubernetes.'.$this->event->event_type,
            'cluster_uuid' => $this->cluster->uuid,
            'cluster_name' => $this->cluster->name,
            'severity' => $this->event->severity,
            'title' => $this->event->title,
            'message' => $this->event->message,
            'payload' => $this->event->payload ?? [],
        ];
    }
}
