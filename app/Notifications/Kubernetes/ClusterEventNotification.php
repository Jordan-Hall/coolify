<?php

namespace App\Notifications\Kubernetes;

use App\Models\KubernetesCluster;
use App\Notifications\CustomEmailNotification;
use App\Notifications\Dto\DiscordMessage;
use App\Notifications\Dto\PushoverMessage;
use App\Notifications\Dto\SlackMessage;
use Illuminate\Notifications\Messages\MailMessage;

/** Dispatches Kubernetes cluster events over Coolify's existing team notification channels. */
class ClusterEventNotification extends CustomEmailNotification
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public KubernetesCluster $cluster,
        public string $eventType,
        public string $severity,
        public string $title,
        public string $message,
        public array $payload = [],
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
        return match ($this->eventType) {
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
            ->subject("Coolify Kubernetes [{$this->cluster->name}]: {$this->title}")
            ->line($this->message)
            ->line("Cluster: {$this->cluster->name} | Event: {$this->eventType} | Severity: {$this->severity}");
    }

    public function toDiscord(): DiscordMessage
    {
        $color = match ($this->severity) {
            'critical' => DiscordMessage::errorColor(),
            'warning' => DiscordMessage::warningColor(),
            default => DiscordMessage::successColor(),
        };

        $msg = new DiscordMessage(
            title: "[{$this->cluster->name}] {$this->title}",
            description: $this->message,
            color: $color,
            isCritical: $this->severity === 'critical',
        );
        $msg->addField(name: 'Event', value: $this->eventType, inline: true);
        $msg->addField(name: 'Severity', value: $this->severity, inline: true);

        return $msg;
    }

    public function toSlack(): SlackMessage
    {
        return new SlackMessage(
            title: "[{$this->cluster->name}] {$this->title}",
            description: $this->message,
        );
    }

    /** @return array<string, mixed> */
    public function toTelegram(): array
    {
        return [
            'message' => "Coolify Kubernetes [{$this->cluster->name}]: {$this->title}\n{$this->message}",
        ];
    }

    public function toPushover(): PushoverMessage
    {
        return new PushoverMessage(
            title: "[{$this->cluster->name}] {$this->title}",
            message: $this->message,
            level: $this->severity === 'critical' ? 'error' : 'info',
        );
    }

    /** @return array<string, mixed> */
    public function toWebhook(): array
    {
        return [
            'success' => $this->severity === 'info',
            'event' => 'kubernetes.'.$this->eventType,
            'cluster_uuid' => $this->cluster->uuid,
            'cluster_name' => $this->cluster->name,
            'severity' => $this->severity,
            'title' => $this->title,
            'message' => $this->message,
            'payload' => $this->payload,
        ];
    }
}
