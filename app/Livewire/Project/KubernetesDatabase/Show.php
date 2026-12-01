<?php

namespace App\Livewire\Project\KubernetesDatabase;

use App\Actions\Kubernetes\DeleteDatabase;
use App\Actions\Kubernetes\DeployDatabase;
use App\Actions\Kubernetes\ImportDatabase;
use App\Actions\Kubernetes\ManageBackup;
use App\Actions\Kubernetes\ManageExternalSecret;
use App\Actions\Kubernetes\ManageScheduledTask;
use App\Actions\Kubernetes\SaveDatabase;
use App\Models\Environment;
use App\Models\KubernetesDatabase;
use App\Models\Project;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

class Show extends Component
{
    public Project $project;

    public Environment $environment;

    public KubernetesDatabase $database;

    public string $name = '';

    public string $image = '';

    public string $storageSize = '10Gi';

    public string $engineConfig = '';

    public bool $sslEnabled = false;

    public bool $isPublic = false;

    public ?int $publicPort = null;

    public function mount(string $project_uuid, string $environment_uuid, string $database_uuid): void
    {
        $this->project = Project::ownedByCurrentTeam()->where('uuid', $project_uuid)->firstOrFail();
        $this->environment = $this->project->environments()->where('uuid', $environment_uuid)->firstOrFail();
        $this->database = KubernetesDatabase::query()->where('environment_id', $this->environment->id)->where('uuid', $database_uuid)->firstOrFail();
        Gate::authorize('view', $this->database);

        $this->name = $this->database->name;
        $this->image = $this->database->image;
        $this->storageSize = $this->database->storage_size;
        $this->engineConfig = (string) ($this->database->engine_config ?? '');
        $this->sslEnabled = (bool) $this->database->ssl_enabled;
        $this->isPublic = (bool) $this->database->is_public;
        $this->publicPort = $this->database->public_port;
    }

    public function save(): void
    {
        $this->database = SaveDatabase::run(Auth::user(), $this->database, [
            'name' => $this->name,
            'image' => $this->image,
            'storage_size' => $this->storageSize,
            'engine_config' => $this->engineConfig,
            'ssl_enabled' => $this->sslEnabled,
            'is_public' => $this->isPublic,
            'public_port' => $this->publicPort,
        ]);
        $this->dispatch('success', 'Database configuration saved.');
    }

    public function deploy(): void
    {
        DeployDatabase::deploy($this->database, Auth::user());
        $this->database->refresh();
        $this->dispatch('success', 'Database deployed.');
    }

    public function stop(): void
    {
        DeployDatabase::stop($this->database, Auth::user());
        $this->database->refresh();
        $this->dispatch('success', 'Database stopped.');
    }

    public function createBackup(string $strategy = 'dump', ?string $frequency = '0 2 * * *', ?string $s3Uuid = null): void
    {
        $payload = [
            'strategy' => $strategy,
            's3_storage_uuid' => $s3Uuid,
            'enabled' => $strategy !== 'csi_snapshot',
        ];
        if ($strategy === 'dump' && filled($frequency)) {
            $payload['frequency'] = $frequency;
        }
        ManageBackup::create(Auth::user(), $this->database, $payload);
        $this->dispatch('success', 'Backup schedule created.');
    }

    public function startImport(string $sourcePath, string $s3Uuid, ?string $targetDatabase = null, bool $overwrite = false): void
    {
        ImportDatabase::run(Auth::user(), $this->database, [
            'source_type' => 's3',
            's3_storage_uuid' => $s3Uuid,
            'source_path' => $sourcePath,
            'target_database' => $targetDatabase,
            'overwrite_existing' => $overwrite,
        ]);
        $this->dispatch('success', 'Database import started.');
    }

    public function addScheduledTask(string $name, string $command, string $frequency = '0 * * * *'): void
    {
        ManageScheduledTask::create(Auth::user(), $this->database, [
            'name' => $name,
            'command' => $command,
            'frequency' => $frequency,
        ]);
        $this->dispatch('success', 'Scheduled task added.');
    }

    public function saveExternalSecret(string $storeName, array $remoteRefs): void
    {
        ManageExternalSecret::save(Auth::user(), $this->database, [
            'secret_store_name' => $storeName,
            'remote_refs' => $remoteRefs,
        ]);
        $this->dispatch('success', 'External secret saved.');
    }

    public function deleteDatabase(bool $deleteVolumes = false): mixed
    {
        DeleteDatabase::run($this->database, Auth::user(), $deleteVolumes);

        return redirect()->route('project.resource.index', [
            'project_uuid' => $this->project->uuid,
            'environment_uuid' => $this->environment->uuid,
        ]);
    }

    public function render(): View
    {
        return view('livewire.project.kubernetes-database.show', [
            'backups' => $this->database->backups()->with('executions')->get(),
            'imports' => $this->database->imports()->get(),
            'tasks' => $this->database->scheduled_tasks()->get(),
            'externalSecrets' => $this->database->external_secrets()->get(),
        ]);
    }
}
