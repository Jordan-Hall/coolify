<?php

namespace App\Actions\Kubernetes;

use App\Models\GithubApp;
use App\Models\KubernetesObject;
use App\Models\KubernetesOperation;
use App\Models\KubernetesRevision;
use App\Models\User;
use App\Services\Kubernetes\Edit\EditRoute;
use App\Services\Kubernetes\Edit\EditTarget;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\Git\GitFile;
use App\Services\Kubernetes\Git\GithubRepository;
use App\Services\Kubernetes\Git\GitLocation;
use App\Services\Kubernetes\Git\GitOps;
use App\Services\Kubernetes\Git\TextDiff;
use App\Services\Kubernetes\KubernetesException;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/** Changes a file in the repository that Argo CD or Flux follows, with a pull request. */
final class EditGit
{
    private const string FILES = '~\.(ya?ml|json|tpl)$~i';

    /** Files that run something when they change, instead of describing what runs. */
    private const string PIPELINES = '~(^|/)\.[^/]+/|(^|/)(\.[^/]+|azure-pipelines|bitbucket-pipelines|buildspec|cloudbuild|codefresh|appveyor|circle)\.(ya?ml|json)$~i';

    /** What Kustomize and Helm know by its name. */
    private const string KNOWN = '~(^|/)(kustomization|Chart|([^/]*[-._])?values([-._][^/]*)?)\.ya?ml$~';

    private const int MOST_LISTED = 500;

    private const int MOST_READ = 25;

    private ?GithubRepository $repository = null;

    private ?string $branch = null;

    private function __construct(private readonly User $user, private readonly int $teamId, public readonly KubernetesObject $object, public readonly GitOps $source, private readonly int $location, private readonly ?string $app) {}

    /**
     * @param  int  $location  Which of the places of the source.
     * @param  ?string  $app  The GitHub App, or else the first that can read the repository.
     *
     * @throws KubernetesException Why the person cannot.
     */
    public static function for(User $user, int $teamId, KubernetesObject $asked, int $location = 0, ?string $app = null): self
    {
        $target = EditTarget::resolve($user, $teamId, $asked);
        if ($target->route !== EditRoute::Git) {
            throw new KubernetesException(ErrorCode::Refused, 'Neither Argo CD nor Flux deploys this.');
        }
        if ($target->object->cluster->team_id !== $teamId) {
            throw new KubernetesException(ErrorCode::Forbidden, 'Only the team of the cluster changes its repositories.');
        }

        // What the cluster says of its repositories decides where this reads and writes.
        if (! $user->isAdminOfTeam($teamId)) {
            throw new KubernetesException(ErrorCode::Forbidden, 'Only an admin of the team changes its repositories.');
        }

        return new self($user, $teamId, $target->object, GitOps::of($target->object), $location, $app);
    }

    public function location(): GitLocation
    {
        return $this->source->locations[$this->location]
            ?? throw new KubernetesException(ErrorCode::Refused, "{$this->source->controller} does not take {$this->source->name} from a Git repository.");
    }

    public function repository(): GithubRepository
    {
        if ($this->repository !== null) {
            return $this->repository;
        }
        $found = $this->location()->repository() ?? throw new KubernetesException(ErrorCode::Refused, 'Coolify does not know this address of a repository.');
        $last = null;
        foreach ($this->apps($found['host'])->when($this->app !== null, fn (Builder $apps) => $apps->where('uuid', $this->app))->orderBy('id')->get() as $app) {
            try {
                $repository = new GithubRepository($app, $found['name']);
                $this->branch = $this->location()->revision === 'HEAD' ? $repository->defaultBranch() : $this->location()->revision;
                $repository->head($this->branch);

                return $this->repository = $repository;
            } catch (KubernetesException $exception) {
                $last = $exception;
            }
        }
        if ($last !== null) {
            throw $last->reason === ErrorCode::NotFound ? new KubernetesException(ErrorCode::NotFound, "No GitHub App of this team finds the branch {$this->branch} of {$found['name']}.") : $last;
        }

        throw new KubernetesException(ErrorCode::Refused, "Add a GitHub App for {$found['name']} at {$found['host']} to this team. It needs write access to contents and pull requests.");
    }

    public function branch(): string
    {
        $this->repository();

        return $this->branch;
    }

    /** @return list<string> The files in the directory of the source, the one that describes the object first. */
    public function files(): array
    {
        $blobs = $this->blobs();
        $files = array_slice(array_keys($blobs), 0, self::MOST_LISTED);
        $name = $this->source->written->name;
        usort($files, fn (string $a, string $b): int => [! str_contains($a, $name), $a] <=> [! str_contains($b, $name), $b]);
        foreach (array_slice($files, 0, self::MOST_READ) as $at => $file) {
            if ($this->describes($this->repository()->text($blobs[$file]))) {
                return [$file, ...array_slice($files, 0, $at), ...array_slice($files, $at + 1)];
            }
        }

        return $files;
    }

    public function open(string $path): GitFile
    {
        $blobs = $this->blobs();
        $gone = new KubernetesException(ErrorCode::NotFound, "The branch has no file $path that can be edited.");
        $sha = $blobs[$path] ?? throw $gone;
        $text = $this->repository()->text($sha);
        if (! self::isNamed($path, $blobs) && ! self::isManifest($text)) {
            throw $gone;
        }

        return new GitFile($path, $sha, $text);
    }

    /** @return list<array{' '|'-'|'+', string}> What would change in the file. */
    public function review(string $path, string $sha, string $text): array
    {
        $file = $this->open($path);
        if ($file->sha !== $sha) {
            throw new KubernetesException(ErrorCode::Conflict, 'The file changed since it was shown.');
        }
        $text = self::text($text);
        if ($text === $file->text) {
            throw new KubernetesException(ErrorCode::Invalid, 'Nothing is different.');
        }
        if (self::isManifest($file->text) && ! self::isManifest($text)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Each part of the file needs to be valid YAML with an apiVersion and a kind.');
        }
        // A template is not YAML, before and after.
        if (self::isReadable($file->text) && ! self::isReadable($text)) {
            throw new KubernetesException(ErrorCode::Invalid, 'The file is no longer valid YAML.');
        }

        return TextDiff::between($file->text, $text);
    }

    /** @throws KubernetesException What is wrong with the request. What goes wrong at GitHub is in the operation. */
    public function propose(string $path, string $sha, string $text, string $title): KubernetesOperation
    {
        $this->review($path, $sha, $text);
        $title = trim($title) === '' ? "Change {$this->source->written->kind} {$this->source->written->name}" : trim($title);
        if (mb_strlen($title) > 200 || preg_match('/[\r\n]/', $title) === 1) {
            throw new KubernetesException(ErrorCode::Invalid, 'The title is one line of 200 characters.');
        }

        return $this->pull($this->repository(), $this->branch(), $path, $sha, $this->repository()->text($sha), self::text($text), $title);
    }

    /** @return 'close'|'revert' What an undo would do. */
    public function reviewUndo(KubernetesRevision $edit): string
    {
        $was = $this->made($edit);
        $repository = $this->of($was);
        $state = $repository->state($was['pull']);
        if ($state === 'closed') {
            throw new KubernetesException(ErrorCode::Conflict, 'The pull request was closed, so nothing came of it.');
        }
        if ($state === 'merged') {
            $now = $repository->files($repository->head($was['branch']), dirname($was['path']) === '.' ? '' : dirname($was['path']))[$was['path']] ?? null;
            if ($now !== $was['after']) {
                throw new KubernetesException(ErrorCode::Conflict, 'The file was changed again after this edit, so it cannot be undone alone.');
            }
        }

        return $state === 'open' ? 'close' : 'revert';
    }

    /** Closes the pull request, or proposes the text from before when it was merged. */
    public function undo(KubernetesRevision $edit): KubernetesOperation
    {
        $does = $this->reviewUndo($edit);
        $was = $this->made($edit);
        $repository = $this->of($was);
        if ($does === 'revert') {
            return $this->pull($repository, $was['branch'], $was['path'], $was['after'], $repository->text($was['after']), $edit->before, "Undo pull request #{$was['pull']}", $edit);
        }
        $operation = $this->operation('undo', ['paths' => [$was['path']], 'undoes' => $edit->uuid, 'pull' => $was['url']], $edit);

        return $this->finish($operation, function () use ($repository, $was, $edit): void {
            $repository->close($was['pull'], $was['head']);
            $edit->update(['undone_at' => now()]);
        });
    }

    /** @return Builder<KubernetesRevision> */
    public function edits(): Builder
    {
        return KubernetesRevision::query()->where(['kubernetes_cluster_id' => $this->object->kubernetes_cluster_id, 'object_uid' => $this->key()]);
    }

    private function pull(GithubRepository $repository, string $branch, string $path, string $sha, string $before, string $text, string $title, ?KubernetesRevision $undoes = null): KubernetesOperation
    {
        $written = $this->source->written;
        $operation = $this->operation($undoes === null ? 'pull request' : 'undo', array_filter(['paths' => [$path], 'route' => EditRoute::Git->value, 'repository' => $repository->name, 'undoes' => $undoes?->uuid]), $undoes);
        $head = 'coolify/'.Str::slug($written->name).'-'.Str::lower(Str::random(8));

        return $this->finish($operation, function () use ($repository, $branch, $path, $sha, $before, $text, $title, $head, $operation, $written, $undoes): void {
            $pull = $repository->propose($branch, $repository->head($branch), $head, $path, $sha, $text, $title, "Changes $written->kind ".($written->namespace === null ? '' : "$written->namespace/")."$written->name.");
            DB::transaction(function () use ($repository, $branch, $path, $before, $head, $operation, $pull, $undoes): void {
                $operation->update(['options' => $operation->options + ['pull' => $pull['url']]]);
                KubernetesRevision::create([
                    'kubernetes_cluster_id' => $this->object->kubernetes_cluster_id, 'kubernetes_operation_id' => $operation->id, 'object_uid' => $this->key(), 'route' => EditRoute::Git, 'paths' => [$path], 'undo_of_id' => $undoes?->id,
                    'before' => $before,
                    'after' => json_encode(['app' => $repository->app->uuid, 'repository' => $repository->name, 'branch' => $branch, 'path' => $path, 'head' => $head, 'pull' => $pull['number'], 'url' => $pull['url'], 'after' => $pull['sha']], JSON_THROW_ON_ERROR),
                ]);
                $undoes?->update(['undone_at' => now()]);
            });
            KubernetesRevision::trim($this->object->kubernetes_cluster_id, $this->key());
        });
    }

    private function operation(string $action, array $options, ?KubernetesRevision $undoes): KubernetesOperation
    {
        return DB::transaction(function () use ($action, $options, $undoes): KubernetesOperation {
            if ($undoes !== null) {
                $locked = KubernetesRevision::query()->whereKey($undoes->id)->lockForUpdate()->firstOrFail();
                $isAtWork = KubernetesOperation::query()->where(['kubernetes_cluster_id' => $this->object->kubernetes_cluster_id, 'object_uid' => $this->object->uid, 'action' => 'undo', 'options->undoes' => $undoes->uuid, 'status' => 'running'])->exists();
                if ($locked->undone_at !== null || $isAtWork) {
                    throw new KubernetesException(ErrorCode::Conflict, 'This was undone before.');
                }
            }

            return KubernetesOperation::create([
                'kubernetes_cluster_id' => $this->object->kubernetes_cluster_id, 'team_id' => $this->teamId, 'user_id' => $this->user->id, 'object_uid' => $this->object->uid,
                'kind' => $this->object->kind, 'namespace' => $this->object->namespace, 'name' => $this->object->name, 'action' => $action, 'options' => $options,
            ])->refresh();
        });
    }

    private function finish(KubernetesOperation $operation, Closure $do): KubernetesOperation
    {
        try {
            $do();
        } catch (KubernetesException $exception) {
            $operation->finish('failed', $exception->getMessage());
            ActOnObject::audit($operation, 'warning');

            return $operation;
        } catch (Throwable $exception) {
            $operation->finish('failed', 'Coolify could not go on with this. Look at the repository before you try it again.');
            ActOnObject::audit($operation, 'warning');
            throw $exception;
        }
        $operation->finish('finished');
        ActOnObject::audit($operation);

        return $operation;
    }

    /** @return array{app: string, repository: string, branch: string, path: string, head: string, pull: int, url: string, after: string} */
    private function made(KubernetesRevision $edit): array
    {
        if ($edit->kubernetes_cluster_id !== $this->object->kubernetes_cluster_id || $edit->object_uid !== $this->key()) {
            throw new KubernetesException(ErrorCode::NotFound, 'There is no such edit of this object.');
        }
        if (! $edit->canUndo()) {
            throw new KubernetesException(ErrorCode::Conflict, $edit->undone_at === null ? 'This edit did not happen.' : 'This was undone before.');
        }

        return json_decode($edit->after, true, 512, JSON_THROW_ON_ERROR);
    }

    private function of(array $was): GithubRepository
    {
        $app = $this->apps()->where('uuid', $was['app'])->first() ?? throw new KubernetesException(ErrorCode::NotFound, 'The GitHub App of this edit is gone.');

        return new GithubRepository($app, $was['repository']);
    }

    /** Never one that another team shares: the address of the repository is only a claim of the cluster. @return Builder<GithubApp> */
    public function apps(?string $host = null): Builder
    {
        return GithubApp::query()->where(['team_id' => $this->teamId, 'is_public' => false])->whereNotNull(['app_id', 'installation_id'])
            ->when($host !== null, fn (Builder $apps) => $apps->whereIn('id', GithubApp::query()->where('team_id', $this->teamId)->get()->filter(fn (GithubApp $app): bool => strtolower((string) parse_url($app->html_url, PHP_URL_HOST)) === $host)->modelKeys()));
    }

    /** @return array<string, string> */
    private function blobs(): array
    {
        $path = $this->location()->path;
        $files = $this->repository()->files($this->repository()->head($this->branch()), $path);

        return array_filter($files, fn (string $file): bool => preg_match(self::FILES, $file) === 1 && preg_match(self::PIPELINES, $file) !== 1
            && ($path === '' || $file === $path || str_starts_with($file, "$path/")), ARRAY_FILTER_USE_KEY);
    }

    private function describes(string $text): bool
    {
        $written = $this->source->written;
        foreach (preg_split('/^---\s*$/m', $text) as $part) {
            try {
                $object = Yaml::parse($part);
            } catch (ParseException) {
                continue;
            }
            if (is_array($object) && [$object['kind'] ?? null, $object['metadata']['name'] ?? null] === [$written->kind, $written->name] && in_array($object['metadata']['namespace'] ?? null, [null, $written->namespace], true)) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, string>  $blobs */
    private static function isNamed(string $path, array $blobs): bool
    {
        if (preg_match(self::KNOWN, $path) === 1) {
            return true;
        }
        // A template belongs to the chart that it is in.
        $chart = preg_match('~^((?:.*/)?)templates/~U', $path, $match) === 1 ? $match[1] : null;

        return $chart !== null && (isset($blobs["{$chart}Chart.yaml"]) || isset($blobs["{$chart}Chart.yml"]));
    }

    /** Many tools read YAML and JSON, so only what is certainly for the cluster is opened. */
    private static function isManifest(string $text): bool
    {
        $found = false;
        foreach (preg_split('/^---\s*$/m', $text) as $part) {
            try {
                $object = Yaml::parse($part, Yaml::PARSE_CUSTOM_TAGS);
            } catch (ParseException) {
                return false;
            }
            if ($object === null) {
                continue;
            }
            if (! is_array($object) || ! is_string($object['apiVersion'] ?? null) || ! is_string($object['kind'] ?? null)) {
                return false;
            }
            $found = true;
        }

        return $found;
    }

    private static function isReadable(string $text): bool
    {
        try {
            foreach (preg_split('/^---\s*$/m', $text) as $part) {
                Yaml::parse($part, Yaml::PARSE_CUSTOM_TAGS);
            }
        } catch (ParseException) {
            return false;
        }

        return true;
    }

    /** A browser sends other ends of lines, and may leave out the last one. */
    private static function text(string $text): string
    {
        $text = str_replace("\r\n", "\n", $text);

        return $text === '' || str_ends_with($text, "\n") ? $text : "$text\n";
    }

    private function key(): string
    {
        return "git:{$this->object->uid}";
    }
}
