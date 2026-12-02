<?php

namespace App\Models;

use App\Traits\HasS3Destinations;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class ScheduledDatabaseBackup extends BaseModel
{
    use HasS3Destinations;

    public const string STRATEGY_DUMP = 'dump';

    public const string STRATEGY_CSI_SNAPSHOT = 'csi_snapshot';

    protected function casts(): array
    {
        return [
            'dump_all' => 'boolean',
            'database_backup_retention_max_storage_locally' => 'float',
            'database_backup_retention_max_storage_s3' => 'float',
            'missing_backup_notification_days' => 'integer',
            'last_execution_at' => 'datetime',
        ];
    }

    protected $fillable = [
        'uuid',
        'team_id',
        'kubernetes_cluster_id',
        'kubernetes_namespace',
        'description',
        'name',
        'strategy',
        'volume_snapshot_class',
        'pvc_name',
        'enabled',
        'save_s3',
        'frequency',
        'database_backup_retention_amount_locally',
        'database_type',
        'database_id',
        's3_storage_id',
        'databases_to_backup',
        'dump_all',
        'database_backup_retention_days_locally',
        'database_backup_retention_max_storage_locally',
        'database_backup_retention_amount_s3',
        'database_backup_retention_days_s3',
        'database_backup_retention_max_storage_s3',
        'timeout',
        'disable_local_backup',
        'missing_backup_notification_days',
    ];

    public static function ownedByCurrentTeam()
    {
        return ScheduledDatabaseBackup::whereRelation('team', 'id', currentTeam()->id)->orderBy('created_at', 'desc');
    }

    public static function ownedByCurrentTeamAPI(int $teamId)
    {
        return ScheduledDatabaseBackup::whereRelation('team', 'id', $teamId)->orderBy('created_at', 'desc');
    }

    public function team()
    {
        return $this->belongsTo(Team::class);
    }

    public function database(): MorphTo
    {
        return $this->morphTo();
    }

    /** A dump backup of a database on a cluster (decision 0010), which Sentinel runs on its Node. */
    public function isNodeDatabase(): bool
    {
        return $this->database_type === (new NodeWorkload)->getMorphClass();
    }

    /** A dump Job or CSI VolumeSnapshot backup running on a Kubernetes cluster. */
    public function isKubernetesBackup(): bool
    {
        return $this->kubernetes_cluster_id !== null;
    }

    public function kubernetesCluster(): BelongsTo
    {
        return $this->belongsTo(KubernetesCluster::class, 'kubernetes_cluster_id');
    }

    public function cronJobName(): string
    {
        return 'coolify-bkp-'.substr(str_replace('-', '', (string) $this->uuid), 0, 12);
    }

    public function latest_log(): HasOne
    {
        return $this->hasOne(ScheduledDatabaseBackupExecution::class)->latest();
    }

    public function executions(): HasMany
    {
        // Last execution first
        return $this->hasMany(ScheduledDatabaseBackupExecution::class)->orderBy('created_at', 'desc');
    }

    public function s3()
    {
        return $this->belongsTo(S3Storage::class, 's3_storage_id');
    }

    public function s3Storages(): BelongsToMany
    {
        return $this->belongsToMany(S3Storage::class, 'scheduled_database_backup_s3_storage')->withTimestamps();
    }

    public function executionsPaginated(int $skip = 0, int $take = 10)
    {
        $executions = $this->hasMany(ScheduledDatabaseBackupExecution::class)->with('s3Replicas.s3')->orderBy('created_at', 'desc');
        $count = $executions->count();
        $executions = $executions->skip($skip)->take($take)->get();

        return [
            'count' => $count,
            'executions' => $executions,
        ];
    }

    /** The schedule of Coolify's own database on Kubernetes: no server and no container is involved. */
    public function isKubernetesCore(): bool
    {
        return config('constants.kubernetes.enabled')
            && $this->database_type === (new StandalonePostgresql)->getMorphClass()
            && (int) $this->database_id === 0;
    }

    public function server()
    {
        if ($this->database) {
            if ($this->database instanceof ServiceDatabase) {
                $destination = data_get($this->database->service, 'destination');
                $server = data_get($destination, 'server');
            } else {
                $destination = data_get($this->database, 'destination');
                $server = data_get($destination, 'server');
            }
            if ($server) {
                return $server;
            }
        }

        return null;
    }
}
