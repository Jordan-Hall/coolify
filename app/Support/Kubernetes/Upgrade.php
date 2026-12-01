<?php

namespace App\Support\Kubernetes;

use App\Exceptions\UpgradeAlreadyRunningException;
use App\Services\CoolifyUpgradeStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * A requested upgrade of Coolify on Kubernetes. The pods may run on different nodes, so the database
 * carries the request to the upgrader pod, and the result of the upgrade Job back to the dashboard.
 *
 * @property int $id
 * @property string $target_version
 * @property string $status requested, running (the Job exists), installing (Helm works), done or failed
 * @property string $message
 * @property ?Carbon $started_at
 * @property Carbon $updated_at
 */
class Upgrade extends Model
{
    /** Minutes that the Job may have no image or no node. */
    public const PULL_MINUTES = 5;

    private const STEPS = ['requested' => '1', 'running' => '2', 'installing' => '4', 'done' => '6', 'failed' => 'error'];

    protected $table = 'kubernetes_upgrades';

    protected $fillable = ['target_version', 'status', 'message', 'started_at'];

    protected $casts = ['started_at' => 'datetime'];

    public static function ownedByHelm(): bool
    {
        return config('constants.kubernetes.enabled') && config('constants.kubernetes.owner') !== 'coolifyctl';
    }

    /** An image tag: the value becomes part of a Job and of a command line. */
    public static function isVersion(string $version): bool
    {
        return (bool) preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}\z/', $version);
    }

    /** The command for an installation that belongs to Helm. */
    public static function helmCommand(string $version): string
    {
        $release = preg_match('/\A\d+\.\d+/', $version);

        return sprintf(
            'helm upgrade %s %s --namespace %s --version %s --reset-then-reuse-values --set image.tag=%s,image.digest=',
            config('constants.kubernetes.release'),
            config('constants.kubernetes.chart'),
            config('constants.kubernetes.namespace'),
            $release ? $version : config('constants.kubernetes.chart_version'),
            $release ? '' : $version,
        );
    }

    public static function current(): ?self
    {
        return self::query()->orderByDesc('id')->first();
    }

    public static function request(string $version): self
    {
        if (! self::isVersion($version)) {
            throw new InvalidArgumentException('The version is not valid.');
        }

        return Cache::lock('kubernetes-upgrade', 10)->block(5, function () use ($version) {
            if (CoolifyUpgradeStatus::isRunning(self::statusLine(), now())) {
                throw new UpgradeAlreadyRunningException;
            }

            return self::query()->create(['target_version' => $version, 'status' => 'requested', 'message' => 'Waiting for the upgrader']);
        });
    }

    /** The status in the format that the upgrade script writes on a Docker host. */
    public static function statusLine(): string
    {
        $upgrade = self::current();

        return $upgrade ? self::STEPS[$upgrade->status].'|'.$upgrade->message.'|'.$upgrade->updated_at->toIso8601String() : '';
    }

    /** Ends the current upgrade, or records why a new one could not start. */
    public static function fail(string $message): void
    {
        $message = self::oneLine($message);
        $upgrade = self::current();
        if ($upgrade && ! in_array($upgrade->status, ['done', 'failed'], true)) {
            $upgrade->update(['status' => 'failed', 'message' => $message]);
        } else {
            self::query()->create(['target_version' => '', 'status' => 'failed', 'message' => $message]);
        }
    }

    /** The Job exists. The Job may already have gone further. */
    public function start(): bool
    {
        return $this->move(['requested'], 'running', 'Getting the new version', ['started_at' => now()]);
    }

    /** True for one caller only, so a Job never installs twice. */
    public function claim(): bool
    {
        return $this->move(['requested', 'running'], 'installing', 'Installing the new version');
    }

    public function finish(bool $success, string $message): bool
    {
        return $this->move(['installing'], $success ? 'done' : 'failed', $message);
    }

    /** @param  list<string>  $from */
    private function move(array $from, string $status, string $message, array $values = []): bool
    {
        $moved = self::query()->whereKey($this->id)->whereIn('status', $from)
            ->update(['status' => $status, 'message' => self::oneLine($message), ...$values]) === 1;
        $this->refresh();

        return $moved;
    }

    private static function oneLine(string $message): string
    {
        return str($message)->replaceMatches('/[|\s]+/', ' ')->trim()->limit(1000)->value();
    }
}
