<?php

namespace App\Livewire\Project\KubernetesApplication;

use App\Actions\Kubernetes\SaveWorkload;
use App\Actions\Node\Build\IssueNodeGitCredential;
use App\Livewire\Project\KubernetesApplication\Concerns\FindsWorkload;
use App\Models\KubernetesWorkload;
use App\Models\RegistryCredential;
use BackedEnum;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** One card of settings of an application. All of them save in the same way, so a card is only a list of its fields. */
class Settings extends Component
{
    use FindsWorkload;

    /** Each field has a kind, a label and what may be said about it. */
    public const array CARDS = [
        'details' => ['Application details', 'Renaming the application does not change its name in the cluster.', [
            'name' => ['text', 'Name', null], 'description' => ['text', 'Description', null],
        ]],
        'image' => ['Image', 'The next deployment uses it. Coolify looks up the digest once, so every pod runs the same image.', [
            'image' => ['text', 'Image', 'For example ghcr.io/owner/app:1.2'], 'registry_credential_uuid' => ['credential', 'Registry credential', null],
        ]],
        'source' => ['Git source', 'Where Coolify reads the code for each build.', [
            'git_repository' => ['text', 'Repository', 'HTTPS or SSH Git URL.'], 'git_branch' => ['text', 'Branch', null],
            'git_commit_sha' => ['text', 'Commit SHA', 'Empty or HEAD builds the tip of the branch.'],
            'github_app_uuid' => ['github_app', 'GitHub App', 'Used for private repositories over HTTPS.'],
            'private_key_uuid' => ['private_key', 'Deploy key', 'Used for private repositories over SSH.'],
            'watch_paths' => ['area', 'Watch paths', 'One glob per line. Empty builds on every push.'],
            'is_git_submodules_enabled' => ['bool', 'Git submodules', null],
            'is_git_lfs_enabled' => ['bool', 'Git LFS', null],
            'is_git_shallow_clone_enabled' => ['bool', 'Shallow clone', null],
        ]],
        'build' => ['Build', 'How the cluster builds an image from the source. Each deployment pins the digest it built.', [
            'build_pack' => ['choice', 'Build pack', null, ['railpack' => 'Railpack', 'nixpacks' => 'Nixpacks', 'dockerfile' => 'Dockerfile', 'inline' => 'Inline Dockerfile', 'static' => 'Static']],
            'base_directory' => ['text', 'Base directory', 'Relative to the root of the repository.'],
            'dockerfile_location' => ['text', 'Dockerfile location', 'Relative to the base directory.'],
            'publish_directory' => ['text', 'Publish directory', 'Served by Nginx when static or Nixpacks static.'],
            'build_target' => ['text', 'Docker target stage', null],
            'static_image' => ['text', 'Static server image', 'Empty uses the default unprivileged Nginx image.'],
            'is_spa' => ['bool', 'Single-page application (SPA fallback to index.html)', null],
            'dockerfile' => ['area', 'Dockerfile', 'Used when the build pack is Inline Dockerfile.'],
            'install_command' => ['text', 'Install command', null],
            'build_command' => ['text', 'Build command', null],
            'build_start_command' => ['text', 'Start command', null],
            'custom_nginx_configuration' => ['area', 'Custom Nginx configuration', 'Empty uses the default configuration for static or SPA sites.'],
            'build_repository' => ['text', 'Image repository override', 'Empty pushes to the build repository of the cluster.'],
            'registry_credential_uuid' => ['credential', 'Registry credential', 'Used to push to the image repository override or pull private base images.'],
            'use_build_secrets' => ['bool', 'Pass build-time variables as BuildKit secrets', null],
            'inject_build_args_to_dockerfile' => ['bool', 'Inject build-time ARG declarations into Dockerfile', null],
            'include_source_commit_in_build' => ['bool', 'Include SOURCE_COMMIT build argument', null],
            'disable_build_cache' => ['bool', 'Disable BuildKit layer cache', null],
        ]],
        'container' => ['Container', 'One part of the command on each line. Without one, the image decides.', [
            'command' => ['lines', 'Entrypoint', 'It takes the place of the entrypoint of the image.'], 'arguments' => ['lines', 'Start command', 'It takes the place of the command of the image.'],
        ]],
        'commands' => ['Deployment commands', 'The pre-deployment command runs with the new image before any new pod starts, and its failure stops the deployment. The other runs once after it.', [
            'pre_deployment_command' => ['area', 'Pre-deployment command', null], 'post_deployment_command' => ['area', 'Post-deployment command', null],
            'deployment_command_timeout' => ['number', 'Time limit in seconds', null],
        ]],
        'ports' => ['Ports', 'Domains and other pods of the environment reach these.', [
            'ports' => ['numbers', 'Ports of the container', 'One on each line.'],
            'published_ports' => ['pairs', 'Ports of the servers', 'One on each line, such as 30080=80. Every server of the cluster opens it, from 30000 to 32767.'],
        ]],
        'scaling' => ['Scaling', 'With a highest number, Kubernetes adds pods when they are busy.', [
            'replicas' => ['number', 'Pods', null], 'max_replicas' => ['number', 'Highest number of pods', 'Empty keeps the number of pods as it is.'], 'cpu_target' => ['number', 'CPU target in percent', null],
        ]],
        'draining' => ['Connection draining', 'What a pod gets to finish its open requests when it has to go.', [
            'drain_seconds' => ['number', 'Wait before the stop in seconds', 'Longer than the slowest normal request.'], 'stop_seconds' => ['number', 'Time to stop in seconds', null],
        ]],
        'limits' => ['Resource limits', 'A request is kept free for the pod, and a limit is the most it gets.', [
            'cpu_request' => ['text', 'CPU request', 'For example 250m or 0.5'], 'cpu_limit' => ['text', 'CPU limit', null],
            'memory_request' => ['text', 'Memory request', 'For example 256Mi'], 'memory_limit' => ['text', 'Memory limit', null],
        ]],
        'gpu' => ['GPU and placement', 'A server needs every one of the labels to get a pod.', [
            'gpus' => ['number', 'GPUs', null], 'gpu_resource' => ['text', 'GPU resource', 'The name that the device plugin of the cluster uses.'], 'node_selector' => ['pairs', 'Server labels', 'One on each line, such as disk=ssd'],
        ]],
        'healthcheck' => ['Health check', 'A pod gets traffic when it passes, starts again when it stops passing, and a deployment waits for it.', [
            'health_check_enabled' => ['bool', 'Enabled', null],
            'health_check_type' => ['choice', 'Type', null, ['http' => 'HTTP request', 'tcp' => 'Port', 'cmd' => 'Command']],
            'health_check_command' => ['text', 'Command', 'Only for the type Command.'], 'health_check_path' => ['text', 'Path', null],
            'health_check_port' => ['number', 'Port', 'Empty uses the first port.'], 'health_check_host' => ['text', 'Host', null],
            'health_check_scheme' => ['choice', 'Scheme', null, ['http' => 'HTTP', 'https' => 'HTTPS']],
            'health_check_interval' => ['number', 'Interval in seconds', null], 'health_check_timeout' => ['number', 'Timeout in seconds', null],
            'health_check_retries' => ['number', 'Retries', null], 'health_check_start_period' => ['number', 'Start period in seconds', null],
        ]],
        'expert' => ['Security', 'Pods get no more rights than the namespace allows.', [
            'pod_profile' => ['choice', 'Pod security', null, ['restricted' => 'Restricted', 'baseline' => 'Baseline']],
            'run_as_user' => ['number', 'User ID', 'Empty uses the user of the image.'], 'fs_group' => ['number', 'Group ID of volumes', null],
            'capabilities' => ['lines', 'Capabilities', 'One on each line.'], 'read_only_root' => ['bool', 'Read-only root filesystem', null],
            'custom_labels' => ['pairs', 'Labels', 'One on each line, such as team=web'],
        ]],
        'advanced' => ['Deployments', 'How deployments and their variables behave.', [
            'is_auto_deploy_enabled' => ['bool', 'Automatic deployments', null], 'is_auto_cancel_enabled' => ['bool', 'Cancel waiting deployments of older versions', null],
        ]],
        'redirects' => ['Redirects', 'For all domains of the application.', [
            'www_redirect' => ['choice', 'Direction', null, ['both' => 'Allow www and non-www', 'www' => 'Redirect to www', 'non-www' => 'Redirect to non-www']],
            'force_https' => ['bool', 'Redirect HTTP to HTTPS', null], 'permanent_redirect' => ['bool', 'Permanent redirects', null],
        ]],
        'proxy' => ['Proxy options', 'For all domains of the application. Traefik applies them.', [
            'is_gzip_enabled' => ['bool', 'Gzip', null], 'is_stripprefix_enabled' => ['bool', 'Strip the path of the domain', null],
            'is_http_basic_auth_enabled' => ['bool', 'Basic authentication', null],
            'http_basic_auth_username' => ['text', 'Username', null], 'http_basic_auth_password' => ['password', 'Password', 'Empty keeps the password.'],
            'ingress_allowed_ips' => ['lines', 'Allowed IP addresses', 'One address or range on each line. Empty allows every address.'],
            'ingress_request_headers' => ['headers', 'Request headers', 'One on each line, such as X-Team: web'], 'ingress_response_headers' => ['headers', 'Response headers', null],
        ]],
    ];

    /** Only for who may see secrets, because people write them here. */
    private const array SENSITIVE = ['command', 'arguments', 'pre_deployment_command', 'post_deployment_command', 'health_check_command', 'custom_labels',
        'http_basic_auth_username', 'http_basic_auth_password', 'ingress_request_headers', 'ingress_response_headers',
        'dockerfile', 'custom_nginx_configuration', 'install_command', 'build_command', 'build_start_command'];

    #[Locked]
    public string $card;

    /** @var array<string, string|bool> */
    public array $values = [];

    /** What the form showed. Only what differs from it is saved. */
    #[Locked]
    public array $shown = [];

    public function mount(KubernetesWorkload $workload, string $card): void
    {
        abort_unless(array_key_exists($card, self::CARDS), 404);
        $this->workload = $workload;
        $this->card = $card;
        $this->authorize('view', $workload);
        $this->fillForm();
    }

    public function save(): void
    {
        $this->resetErrorBag();
        $changed = array_filter(array_intersect_key($this->values, $this->fields()), fn (mixed $value, string $key): bool => $value !== ($this->shown[$key] ?? null), ARRAY_FILTER_USE_BOTH);
        $data = [];
        try {
            $this->authorize('update', $this->workload);
            foreach ($changed as $key => $value) {
                $data[$key] = $this->parse($this->fields()[$key][0], $value, $key);
            }
            if ($data !== []) {
                SaveWorkload::run($this->workload, $data, auth()->user());
            }
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $key => $messages) {
                $field = explode('.', $key)[0];
                $this->addError(array_key_exists($field, $this->fields()) ? "values.$field" : 'settings', $messages[0]);
            }

            return;
        }
        $this->workload->refresh();
        $this->fillForm();
        $this->dispatch('success', 'Settings saved. The next deployment uses them.');
        $this->dispatch('workload-changed');
    }

    /** Is there anything on the card that Coolify may change? */
    public static function isFor(string $card, KubernetesWorkload $workload): bool
    {
        return match ($card) {
            'source' => $workload->buildsFromGit(),
            'build' => $workload->buildsFromSource(),
            'image' => ! $workload->buildsFromSource() && (! $workload->isAdopted() || array_intersect(array_keys(self::CARDS[$card][2]), SaveWorkload::adoptedSettings($workload)) !== []),
            default => ! $workload->isAdopted() || array_intersect(array_keys(self::CARDS[$card][2]), SaveWorkload::adoptedSettings($workload)) !== [],
        };
    }

    /** Fills the default Nginx configuration for a static or SPA site into the form. */
    public function generateNginxConfiguration(): void
    {
        abort_unless($this->card === 'build', 404);
        $this->authorize('update', $this->workload);
        $this->authorize('viewSensitive', $this->workload);
        $this->values['custom_nginx_configuration'] = defaultNginxConfiguration(($this->values['is_spa'] ?? false) ? 'spa' : 'static');
    }

    private function fillForm(): void
    {
        $this->values = array_combine(array_keys($this->fields()), array_map($this->text(...), array_keys($this->fields()), array_column($this->fields(), 0)));
        $this->shown = $this->values;
    }

    /** @return array<string, array> The fields of the card that the user may see. */
    private function fields(): array
    {
        $fields = self::CARDS[$this->card][2];
        if ($this->workload->isAdopted()) {
            $fields = array_intersect_key($fields, array_flip(SaveWorkload::adoptedSettings($this->workload)));
        }

        return auth()->user()->can('viewSensitive', $this->workload) ? $fields : array_diff_key($fields, array_flip(self::SENSITIVE));
    }

    private function text(string $key, string $kind): string|bool
    {
        $value = match ($key) {
            'registry_credential_uuid' => $this->workload->registryCredential?->uuid,
            'github_app_uuid' => $this->workload->githubApp?->uuid,
            'private_key_uuid' => $this->workload->privateKey?->uuid,
            'http_basic_auth_password' => null,
            default => $this->workload->{$key},
        };
        $value = $value instanceof BackedEnum ? $value->value : $value;

        return match ($kind) {
            'bool' => (bool) $value,
            'lines', 'numbers' => implode("\n", array_map(self::line(...), $value ?? [])),
            'pairs' => implode("\n", array_map(fn (string|int $name, string|int $of): string => "$name=$of", array_keys($value ?? []), array_values($value ?? []))),
            'headers' => implode("\n", array_map(fn (array $header): string => "{$header['name']}: {$header['value']}", $value ?? [])),
            default => (string) $value,
        };
    }

    /** A part with a line break stays one part: it is shown as JSON. */
    private static function line(string|int $value): string
    {
        $value = (string) $value;

        return $value === '' || $value !== trim($value) || str_contains($value, "\n") || str_starts_with($value, '"') ? json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $value;
    }

    private function parse(string $kind, mixed $value, string $key): mixed
    {
        if ($kind === 'bool') {
            return (bool) $value;
        }
        is_scalar($value) || $value === null || throw ValidationException::withMessages([$key => 'This is not text.']);
        $value = (string) $value;
        $lines = array_values(array_filter(array_map(trim(...), explode("\n", str_replace("\r\n", "\n", $value))), fn (string $line): bool => $line !== ''));
        $pair = function (string $line, string $separator) use ($key): array {
            str_contains($line, $separator) || throw ValidationException::withMessages([$key => "Write a name, {$separator} and a value on each line."]);

            return array_map(trim(...), explode($separator, $line, 2));
        };

        return match ($kind) {
            'lines' => array_map(function (string $line): string {
                $decoded = str_starts_with($line, '"') ? json_decode($line) : null;

                return is_string($decoded) ? $decoded : $line;
            }, $lines),
            'numbers' => array_map(self::number(...), $lines),
            'number' => trim($value) === '' ? null : self::number(trim($value)),
            'pairs' => array_map($key === 'published_ports' ? self::number(...) : strval(...), array_column(array_map(fn (string $line): array => $pair($line, '='), $lines), 1, 0)),
            'headers' => array_map(fn (string $line): array => array_combine(['name', 'value'], $pair($line, ':')), $lines),
            default => trim($value) === '' ? null : trim($value),
        };
    }

    /** What is no number stays as it is, for the rule that refuses it. */
    private static function number(string $value): int|string
    {
        return filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) ?? $value;
    }

    public function render(): View
    {
        [$title, $help] = self::CARDS[$this->card];
        $fields = $this->fields();
        $canUseCredentials = auth()->user()->can('useTeamCredentials', $this->workload);

        return view('livewire.project.kubernetes-application.settings', [
            'title' => $title, 'help' => $help, 'fields' => $fields,
            'canUpdate' => auth()->user()->can('update', $this->workload),
            'credentials' => array_key_exists('registry_credential_uuid', $fields) && $canUseCredentials
                ? RegistryCredential::query()->where('team_id', $this->workload->team_id)->orderBy('name')->get(['uuid', 'name', 'registry'])
                : collect(array_filter([$this->workload->registryCredential])),
            'githubApps' => array_key_exists('github_app_uuid', $fields) && $canUseCredentials
                ? IssueNodeGitCredential::githubApps($this->workload->team_id)->orderBy('name')->get(['uuid', 'name'])
                : collect(array_filter([$this->workload->githubApp])),
            'privateKeys' => array_key_exists('private_key_uuid', $fields) && $canUseCredentials
                ? IssueNodeGitCredential::privateKeys($this->workload->team_id)->orderBy('name')->get(['uuid', 'name'])
                : collect(array_filter([$this->workload->privateKey])),
        ]);
    }
}
