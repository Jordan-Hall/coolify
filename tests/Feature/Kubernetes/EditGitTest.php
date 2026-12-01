<?php

use App\Actions\Kubernetes\EditGit;
use App\Actions\Kubernetes\EditObject;
use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Models\InstanceSettings;
use App\Models\KubernetesCluster;
use App\Models\KubernetesOperation;
use App\Models\KubernetesRevision;
use App\Models\Team;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\Git\GitLocation;
use App\Services\Kubernetes\Git\TextDiff;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\FakeGithub;
use Tests\Support\Kubernetes\FakeKubernetesGateway;
use Tests\Support\Kubernetes\GitWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
    app()->instance(KubernetesGateway::class, $this->gateway = new FakeKubernetesGateway);
    $this->fake = $this->gateway->add();
    $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => 'shop']]);
    $this->cluster = KubernetesCluster::factory()->for(Team::factory())->make(['name' => 'prod']);
    $this->cluster->setCredential(new Credential($this->fake->endpoint, token: $this->fake->token))->save();
    GitWorld::kinds($this->fake);
    $this->web = GitWorld::argo($this->fake);
    $this->sync = function (): void {
        ReconcileKubernetesInventory::run($this->cluster);
        $this->cluster->refresh();
    };
    ($this->sync)();
    AccessWorld::open($this->cluster);
    $this->user = AccessWorld::user($this->cluster->team);
    $this->object = fn (?array $live = null) => $this->cluster->objects()->where('uid', ($live ?? $this->web)['metadata']['uid'])->firstOrFail();
    $this->git = fn (...$more) => EditGit::for($this->user, $this->cluster->team_id, ($this->object)(), ...$more);
    $this->code = fn (Closure $do): ?ErrorCode => rescue(fn () => [$do(), null][1], fn (Throwable $exception) => $exception instanceof KubernetesException ? $exception->reason : throw $exception, false);
    $this->app_ = GitWorld::app($this->cluster->team);
    $this->github = FakeGithub::fake();
    $this->github->put('apps/web/web.yaml', GitWorld::FILE);
    $this->github->put('apps/web/kustomization.yaml', "resources: [web.yaml]\n");
    $this->github->put('other/secret.txt', 'x');
    $this->application = fn (array $more) => $this->fake->change(new ObjectRef('argoproj.io/v1alpha1', 'Application', 'web', 'argocd'), fn (array $live): array => array_replace_recursive($live, $more));
    $this->propose = function (string $text, string $title = ''): KubernetesOperation {
        $file = ($this->git)()->open('apps/web/web.yaml');

        return ($this->git)()->propose($file->path, $file->sha, $text, $title);
    };
    $this->new = str_replace('replicas: 1', 'replicas: 3', GitWorld::FILE);
});

it('knows the repository of an application of Argo CD', function () {
    $git = ($this->git)();
    expect([$git->source->controller, $git->source->name, $git->source->isPaused])->toBe(['Argo CD', 'Application web', false])
        ->and($git->location())->toEqual(new GitLocation('https://github.com/acme/deploy.git', 'HEAD', 'apps/web'))
        ->and([$git->repository()->name, $git->branch()])->toBe(['acme/deploy', 'main'])
        ->and($git->files())->toBe(['apps/web/web.yaml', 'apps/web/kustomization.yaml'])
        ->and($git->open('apps/web/web.yaml')->text)->toBe(GitWorld::FILE);
});

it('knows the places of an application with several sources', function () {
    ($this->application)(['spec' => ['source' => null, 'sources' => [['repoURL' => 'https://charts.example.com', 'chart' => 'web', 'targetRevision' => '1.2.3'], ['repoURL' => 'git@github.com:acme/values', 'targetRevision' => 'prod', 'ref' => 'values'], ['repoURL' => 'ssh://git@github.com:22/acme/deploy.git', 'path' => './apps/web/']]]]);
    expect(($this->git)()->source->locations)->toEqual([new GitLocation('git@github.com:acme/values', 'prod', ''), new GitLocation('ssh://git@github.com:22/acme/deploy.git', 'HEAD', 'apps/web')])
        ->and(($this->git)(location: 1)->repository()->name)->toBe('acme/deploy')
        ->and(($this->code)(fn () => ($this->git)(location: 2)->repository()))->toBe(ErrorCode::Refused);
});

it('knows what it can find at which address', function (string $url, ?array $expected) {
    expect(GitLocation::of($url, 'HEAD', '')->repository())->toBe($expected === null ? null : array_combine(['host', 'name'], $expected));
})->with([
    ['https://GitHub.com/a/b', ['github.com', 'a/b']], ['https://u:p@github.com/a/b.git', ['github.com', 'a/b']], ['git@github.com:a/b.c.git', ['github.com', 'a/b.c']], ['ssh://git@ghe.example.com:2222/a/b/', ['ghe.example.com', 'a/b']],
    ['https://github.com/a', null], ['https://github.com/a/b/c', null], ['https://github.com/a/..', null], ['file:///a/b', null], ['https://github.com/a/b?x=1', null], ['', null],
]);

it('knows when Argo CD is paused', function (array $more, bool $paused) {
    ($this->application)($more);
    expect(($this->git)()->source->isPaused)->toBe($paused);
})->with([
    'by hand' => [['spec' => ['syncPolicy' => ['automated' => null]]], true], 'switched off' => [['spec' => ['syncPolicy' => ['automated' => ['enabled' => false]]]], true],
    'on' => [['spec' => ['syncPolicy' => ['automated' => ['enabled' => true]]]], false], 'at work' => [['spec' => ['syncPolicy' => null], 'status' => ['operationState' => ['phase' => 'Running']]], false],
    'done' => [['spec' => ['syncPolicy' => null], 'status' => ['operationState' => ['phase' => 'Succeeded']]], true],
]);

it('believes no application that does not deploy the object', function (array $more) {
    ($this->application)($more);
    expect(fn () => ($this->git)())->toThrow(KubernetesException::class, 'cannot read the Application');
})->with([
    'another object' => [['status' => ['resources' => [['group' => 'apps', 'kind' => 'Deployment', 'name' => 'other', 'namespace' => 'shop']]]]], 'another namespace' => [['status' => ['resources' => [['namespace' => 'x']]]]],
    'another kind' => [['status' => ['resources' => [['kind' => 'StatefulSet']]]]], 'another group' => [['status' => ['resources' => [['group' => 'x']]]]], 'another cluster' => [['spec' => ['destination' => ['server' => 'https://10.0.0.9']]]],
]);

it('finds an application in its own namespace', function () {
    $live = GitWorld::argo($this->fake, 'api', 'team-a', 'team-a_api:apps/Deployment:shop/api');
    ($this->sync)();
    expect(($this->git)() && EditGit::for($this->user, $this->cluster->team_id, ($this->object)($live))->source->name === 'Application api')->toBeTrue();
});

it('knows what Flux deploys', function (bool $helm) {
    $live = $helm ? GitWorld::fluxHelm($this->fake) : GitWorld::flux($this->fake);
    ($this->sync)();
    $of = fn () => EditGit::for($this->user, $this->cluster->team_id, ($this->object)($live));
    expect([$of()->source->controller, $of()->source->name, $of()->source->isPaused])->toBe(['Flux', $helm ? 'HelmRelease api' : 'Kustomization apps', false])
        ->and($of()->location())->toEqual(new GitLocation('ssh://git@github.com/acme/deploy', 'prod', 'apps'))
        ->and($of()->source->written->kind)->toBe($helm ? 'HelmRelease' : 'Deployment');
    $this->fake->change($helm ? new ObjectRef('helm.toolkit.fluxcd.io/v2', 'HelmRelease', 'api', 'shop') : new ObjectRef('kustomize.toolkit.fluxcd.io/v1', 'Kustomization', 'apps', 'flux-system'), fn (array $object): array => array_replace_recursive($object, ['spec' => ['suspend' => true]]));
    expect($of()->source->isPaused)->toBeTrue();
})->with([false, true]);

it('believes no Kustomization that does not deploy the object, and edits no tag', function () {
    $live = GitWorld::flux($this->fake);
    ($this->sync)();
    $of = fn () => EditGit::for($this->user, $this->cluster->team_id, ($this->object)($live));
    $this->fake->change(new ObjectRef('source.toolkit.fluxcd.io/v1', 'GitRepository', 'deploy', 'flux-system'), fn (array $object): array => array_replace_recursive($object, ['spec' => ['ref' => ['tag' => 'v1']]]));
    expect($of()->location()->revision)->toBe('v1')->and(fn () => $of()->repository())->toThrow(KubernetesException::class, 'finds the branch v1');
    $this->fake->change(new ObjectRef('kustomize.toolkit.fluxcd.io/v1', 'Kustomization', 'apps', 'flux-system'), fn (array $object): array => array_replace_recursive($object, ['status' => ['inventory' => ['entries' => [['id' => 'x']]]]]));
    expect($of)->toThrow(KubernetesException::class, 'does not deploy this');
});

it('lets a direct edit through only while it is paused', function () {
    $editor = fn () => EditObject::for($this->user, $this->cluster->team_id, ($this->object)());
    $edit = function () use ($editor) {
        $seen = $editor()->open();
        $new = $seen->with(['spec', 'replicas'], 3);

        return $editor()->apply($new, $seen->version(), $editor()->review($new, $seen->version())->consent());
    };
    expect($edit)->toThrow(KubernetesException::class, 'pause Application web first');
    ($this->application)(['spec' => ['syncPolicy' => ['automated' => null]]]);
    expect($edit()->status)->toBe('finished');
    ($this->application)(['spec' => ['syncPolicy' => ['automated' => ['prune' => true]]]]);
    expect(fn () => $editor()->undo(KubernetesRevision::query()->sole()))->toThrow(KubernetesException::class, 'pause Application web first');
});

it('refuses a direct edit when nobody can tell if it is paused', function () {
    $this->cluster->objects()->where('kind', 'Application')->delete();
    $editor = EditObject::for($this->user, $this->cluster->team_id, ($this->object)());
    $seen = $editor->open();
    expect(fn () => $editor->review($seen->with(['spec', 'replicas'], 3), $seen->version()))->toThrow(KubernetesException::class, 'does not know if it is paused');
});

it('proposes a change with a pull request, and nothing on the branch itself', function () {
    $file = ($this->git)()->open('apps/web/web.yaml');
    expect(($this->git)()->review($file->path, $file->sha, str_replace("\n", "\r\n", rtrim($this->new))))->toContain(['-', '  replicas: 1'], ['+', '  replicas: 3'])->not->toContain(['-', 'kind: Deployment']);
    $operation = ($this->propose)($this->new, ' Scale web ');
    expect($operation->only('status', 'action'))->toBe(['status' => 'finished', 'action' => 'pull request'])
        ->and($operation->options['pull'])->toBe('https://github.com/acme/deploy/pull/1')
        ->and($this->github->pulls[1])->toMatchArray(['title' => 'Scale web', 'base' => 'main', 'state' => 'open'])
        ->and($this->github->read('main', 'apps/web/web.yaml'))->toBe(GitWorld::FILE)
        ->and($this->github->read($this->github->pulls[1]['head'], 'apps/web/web.yaml'))->toBe($this->new)
        ->and($this->github->pulls[1]['head'])->toStartWith('coolify/web-')
        ->and(json_encode($operation->options))->not->toContain('replicas');
});

it('closes an open pull request to undo it', function () {
    ($this->propose)($this->new);
    $edit = KubernetesRevision::query()->sole();
    expect($this->github->pulls[1]['title'])->toBe('Change Deployment web')->and(($this->git)()->reviewUndo($edit))->toBe('close');
    expect(($this->git)()->undo($edit)->status)->toBe('finished')
        ->and($this->github->pulls[1]['state'])->toBe('closed')->and(array_keys($this->github->branches))->toBe(['main', 'prod'])
        ->and(($this->code)(fn () => ($this->git)()->undo($edit->refresh())))->toBe(ErrorCode::Conflict);
});

it('proposes the text from before to undo a merge', function () {
    ($this->propose)($this->new);
    $edit = KubernetesRevision::query()->sole();
    $this->github->merge(1);
    expect(($this->git)()->reviewUndo($edit))->toBe('revert');
    expect(($this->git)()->undo($edit)->status)->toBe('finished')
        ->and($this->github->read($this->github->pulls[2]['head'], 'apps/web/web.yaml'))->toBe(GitWorld::FILE)
        ->and($this->github->pulls[2]['title'])->toBe('Undo pull request #1')
        ->and($edit->refresh()->undone_at)->not->toBeNull()
        ->and(($this->git)()->reviewUndo(KubernetesRevision::query()->latest('id')->first()))->toBe('close');
});

it('undoes nothing that others changed, closed or own', function () {
    ($this->propose)($this->new);
    $edit = KubernetesRevision::query()->sole();
    $this->github->pulls[1]['state'] = 'closed';
    expect(fn () => ($this->git)()->undo($edit))->toThrow(KubernetesException::class, 'nothing came of it');
    $this->github->merge(1);
    $this->github->put('apps/web/web.yaml', 'a: 1');
    expect(fn () => ($this->git)()->undo($edit))->toThrow(KubernetesException::class, 'changed again');
    $this->app_->forceFill(['team_id' => Team::factory()->create()->id])->save();
    expect(fn () => ($this->git)()->undo($edit))->toThrow(KubernetesException::class, 'GitHub App of this edit is gone');
    $edit->forceFill(['object_uid' => $this->web['metadata']['uid']])->save();
    expect(($this->code)(fn () => ($this->git)()->undo($edit)))->toBe(ErrorCode::NotFound);
});

it('undoes only an edit of the same object', function () {
    ($this->propose)($this->new);
    $edit = KubernetesRevision::query()->sole();
    $edit->forceFill(['object_uid' => 'git:other'])->save();
    expect(($this->code)(fn () => ($this->git)()->undo($edit)))->toBe(ErrorCode::NotFound);
});

it('does not take a new object with the name for the old one', function () {
    $this->cluster->objects()->where('kind', 'Deployment')->update(['uid' => 'old', 'root_uid' => 'old']);
    expect(($this->code)(fn () => EditGit::for($this->user, $this->cluster->team_id, $this->cluster->objects()->where('uid', 'old')->sole())->source()))->toBe(ErrorCode::Conflict);
});

it('undoes only once, at the same time too', function () {
    ($this->propose)($this->new);
    $edit = KubernetesRevision::query()->sole();
    KubernetesOperation::query()->sole()->replicate(['uuid'])->forceFill(['uuid' => 'other', 'action' => 'undo', 'status' => 'running', 'options' => ['undoes' => $edit->uuid]])->save();
    expect(($this->code)(fn () => ($this->git)()->undo($edit)))->toBe(ErrorCode::Conflict)->and($this->github->pulls[1]['state'])->toBe('open');
});

it('refuses what it cannot propose', function (Closure $do, ErrorCode $code) {
    $file = ($this->git)()->open('apps/web/web.yaml');
    expect(($this->code)(fn () => $do->call($this, $file)))->toBe($code)->and($this->github->pulls)->toBe([])->and(KubernetesOperation::count())->toBe(0);
})->with([
    'a stale file' => [function ($file) {
        $this->github->put($file->path, $this->new);
        ($this->git)()->propose($file->path, $file->sha, $this->new, '');
    }, ErrorCode::Conflict],
    'no change' => [fn ($file) => ($this->git)()->propose($file->path, $file->sha, $file->text, ''), ErrorCode::Invalid],
    'no YAML' => [fn ($file) => ($this->git)()->propose($file->path, $file->sha, 'a: [', ''), ErrorCode::Invalid],
    'a long title' => [fn ($file) => ($this->git)()->propose($file->path, $file->sha, $this->new, str_repeat('a', 201)), ErrorCode::Invalid],
    'a title of two lines' => [fn ($file) => ($this->git)()->propose($file->path, $file->sha, $this->new, "a\nb"), ErrorCode::Invalid],
    'no file' => [fn () => ($this->git)()->open('apps/web/none.yaml'), ErrorCode::NotFound],
    'other files' => [fn () => ($this->git)()->open('other/secret.txt'), ErrorCode::NotFound],
    'workflows' => [function () {
        $this->github->put('.github/workflows/a.yml', 'a: 1');
        ($this->git)()->open('.github/workflows/a.yml');
    }, ErrorCode::NotFound],
    'a link' => [function () {
        $this->github->put('apps/web/link.yaml', 'web.yaml', '120000');
        ($this->git)()->open('apps/web/link.yaml');
    }, ErrorCode::NotFound],
    'a large file' => [function () {
        $this->github->put('apps/web/large.yaml', str_repeat('a', 1024 * 1024 + 1));
        ($this->git)()->open('apps/web/large.yaml');
    }, ErrorCode::TooLarge],
    'no text' => [function () {
        $this->github->put('apps/web/binary.yaml', "\xff\xfe");
        ($this->git)()->open('apps/web/binary.yaml');
    }, ErrorCode::Invalid],
]);

it('lets a template be no YAML', function () {
    $this->github->put('apps/web/Chart.yaml', "name: web\n");
    $this->github->put('apps/web/templates/t.yaml', "a: {{ .b }}\n- c");
    $file = ($this->git)()->open('apps/web/templates/t.yaml');
    expect(($this->git)()->propose($file->path, $file->sha, "a: {{ .c }}\n- c", '')->status)->toBe('finished');
});

it('says what GitHub refused, and leaves no branch', function (string $at) {
    $this->github->refuse = $at;
    $operation = ($this->propose)($this->new);
    expect($operation->status)->toBe('failed')->and($operation->message)->toContain('needs write access to contents and pull requests')
        ->and(array_keys($this->github->branches))->toBe(['main', 'prod'])->and(KubernetesRevision::count())->toBe(0);
})->with(['git/refs', 'contents', 'pulls']);

it('lists the directory of a repository that is too large to list', function () {
    $this->github->truncate = true;
    expect(($this->git)()->files())->toBe(['apps/web/web.yaml', 'apps/web/kustomization.yaml'])->and(($this->propose)($this->new)->status)->toBe('finished');
    ($this->application)(['spec' => ['source' => ['path' => 'none']]]);
    expect(fn () => ($this->git)()->files())->toThrow(KubernetesException::class, 'no directory none');
});

it('uses no GitHub App of another team, or of another host', function (array $change) {
    $this->app_->forceFill(array_replace($change, array_key_exists('team_id', $change) ? ['team_id' => Team::factory()->create()->id] : []))->save();
    expect(fn () => ($this->git)()->repository())->toThrow(KubernetesException::class, 'Add a GitHub App for acme/deploy at github.com');
})->with([[['team_id' => 1]], [['team_id' => 1, 'is_system_wide' => true]], [['html_url' => 'https://ghe.example.com']], [['is_public' => true]], [['installation_id' => null]]]);

it('uses the GitHub App that was chosen, or the first that can', function () {
    $blind = $this->app_;
    $blind->forceFill(['installation_id' => 404])->save();
    $second = GitWorld::app($this->cluster->team, 'second');
    expect(($this->git)()->repository()->app->id)->toBe($second->id)->and(($this->code)(fn () => ($this->git)(app: $blind->uuid)->repository()))->toBe(ErrorCode::Unreachable)
        ->and(($this->code)(fn () => ($this->git)(app: 'none')->repository()))->toBe(ErrorCode::Refused);
});

it('is closed to others', function () {
    $guest = Team::factory()->create();
    $this->cluster->namespaces()->sole()->grants()->create(['team_id' => $guest->id, 'abilities' => ['write']]);
    $of = fn ($user, Team $team) => ($this->code)(fn () => EditGit::for($user, $team->id, ($this->object)()));
    $other = Team::factory()->create();
    expect($of(AccessWorld::user($guest), $guest))->toBe(ErrorCode::Forbidden)->and($of(AccessWorld::user($other), $other))->toBe(ErrorCode::NotFound)
        ->and($of(AccessWorld::user($this->cluster->team, 'member', [['scope' => 'team', 'levels' => ['read']]]), $this->cluster->team))->toBe(ErrorCode::Forbidden);
    Http::assertNothingSent();
});

it('shows which lines change', function () {
    $lines = fn (int ...$numbers): string => implode("\n", $numbers);
    expect(TextDiff::between($lines(...range(1, 20)), $lines(...[...range(1, 4), 50, ...range(6, 15), ...range(17, 20)])))->toBe([
        [' ', '2'], [' ', '3'], [' ', '4'], ['-', '5'], ['+', '50'], [' ', '6'], [' ', '7'], [' ', '8'],
        [' ', '13'], [' ', '14'], [' ', '15'], ['-', '16'], [' ', '17'], [' ', '18'], [' ', '19'],
    ])->and(TextDiff::between('', 'a'))->toBe([['-', ''], ['+', 'a']])->and(TextDiff::between('a', 'a'))->toBe([])
        ->and(TextDiff::between("a\nb", "a\nx\nb"))->toBe([[' ', 'a'], ['+', 'x'], [' ', 'b']])
        ->and(count(TextDiff::between($lines(...range(1, 1500)), $lines(...range(2001, 3500)))))->toBe(3000);
});

it('opens no file outside the directory of the source, and none of a pipeline', function (string $path) {
    $this->github->put($path, "a: 1\n");
    expect(($this->code)(fn () => ($this->git)()->open($path)))->toBe(ErrorCode::NotFound)
        ->and(($this->code)(fn () => ($this->git)()->propose($path, sha1("blob 5\0a: 1\n"), "a: 2\n", '')))->toBe(ErrorCode::NotFound);
})->with(['apps/api/api.yaml', 'apps/website.yaml', 'apps/web/.github/workflows/x.yml', 'apps/web/azure-pipelines.yml', 'apps/web/.gitlab-ci.yml']);

it('opens no pipeline when the source is the whole repository', function (string $path, bool $isOpen) {
    ($this->application)(['spec' => ['source' => ['path' => '.']]]);
    $this->github->put($path, GitWorld::FILE);
    expect(($this->code)(fn () => ($this->git)()->open($path)))->toBe($isOpen ? null : ErrorCode::NotFound);
})->with([['.github/workflows/x.yml', false], ['.gitea/workflows/x.yaml', false], ['.gitlab-ci.yml', false], ['bitbucket-pipelines.yml', false], ['my-azure-pipelines.yml', true], ['web/a.yaml', true]]);

it('opens only what is certainly for the cluster', function (string $path, string $text, bool $isOpen) {
    $this->github->put('apps/web/chart/Chart.yaml', "name: web\n");
    $this->github->put($path, $text);
    expect(($this->code)(fn () => ($this->git)()->open($path)))->toBe($isOpen ? null : ErrorCode::NotFound);
})->with([
    ['apps/web/azure-pipelines-release.yml', "steps:\n- script: x\n", false], ['apps/web/package.json', '{"scripts": {"postinstall": "x"}}', false],
    ['apps/web/Taskfile.yml', "version: 3\n", false], ['apps/web/action.yml', "runs: {}\n", false], ['apps/web/broken.yaml', "a: {{ .b }}\n- c", false], ['apps/web/empty.yaml', "# a\n---\n", false], ['apps/web/word.yaml', "word\n", false],
    ['apps/web/mixed.yaml', GitWorld::FILE."---\nsteps: []\n", false], ['apps/web/no-kind.yaml', "apiVersion: v1\n", false], ['apps/web/no-version.yaml', "kind: Pod\n", false], ['apps/web/a/templates/x.yaml', "steps: []\n", false], ['apps/web/myvalues.yaml', "steps: []\n", false],
    ['apps/web/two.yaml', "# first\n---\n".GitWorld::FILE."---\n".GitWorld::FILE, true], ['apps/web/a.json', '{"apiVersion": "v1", "kind": "ConfigMap"}', true],
    ['apps/web/kustomization.yaml', "resources: []\n", true], ['apps/web/values.yaml', "a: 1\n", true], ['apps/web/values-prod.yaml', "a: 1\n", true], ['apps/web/prod.values.yml', "a: 1\n", true],
    ['apps/web/chart/Chart.yaml', "name: web\n", true], ['apps/web/chart/templates/x.yaml', "a: {{ .b }}\n- c", true], ['apps/web/chart/templates/tests/_x.tpl', '{{ .b }}', true],
]);

it('lets a manifest only become a manifest', function () {
    $file = ($this->git)()->open('apps/web/web.yaml');
    expect(($this->code)(fn () => ($this->git)()->review($file->path, $file->sha, "steps: []\n")))->toBe(ErrorCode::Invalid);
});

it('lets only an admin change a repository', function () {
    $member = AccessWorld::user($this->cluster->team, 'member', [['scope' => 'team', 'levels' => ['read', 'write', 'deploy']]]);
    expect(($this->code)(fn () => EditGit::for($member, $this->cluster->team_id, ($this->object)())))->toBe(ErrorCode::Forbidden)
        ->and(($this->code)(fn () => EditGit::for(AccessWorld::user($this->cluster->team, 'admin'), $this->cluster->team_id, ($this->object)())))->toBeNull();
});

it('trusts no application that only says that it deploys the object', function () {
    GitWorld::argo($this->fake, namespace: 'team-a');
    ($this->application)(['spec' => ['source' => ['path' => 'real']]]);
    ($this->sync)();
    expect(($this->git)()->location()->path)->toBe('real');

    // Not even when the real one does not know the object, or when nobody can tell which is real.
    ($this->application)(['status' => ['resources' => [['name' => 'other']]]]);
    expect(($this->code)(fn () => ($this->git)()))->toBe(ErrorCode::Refused);
    ($this->application)(['status' => ['resources' => [['name' => 'web']]]]);
    GitWorld::controller($this->fake, 'team-a');
    ($this->sync)();
    expect(($this->code)(fn () => ($this->git)()))->toBe(ErrorCode::Refused);
    $this->fake->change(new ObjectRef('apps/v1', 'Deployment', 'web', 'shop'), fn (array $live): array => array_replace_recursive($live, ['metadata' => ['annotations' => ['argocd.argoproj.io/tracking-id' => 'team-a_web:apps/Deployment:shop/web']]]));
    ($this->sync)();
    expect(($this->git)()->location()->path)->toBe('apps/web');
});

it('trusts no release that does not have the object', function (array $metadata, array $release, bool $isIts) {
    $live = GitWorld::fluxHelm($this->fake);
    $this->fake->change(new ObjectRef('helm.toolkit.fluxcd.io/v2', 'HelmRelease', 'api', 'shop'), fn (array $object): array => array_replace_recursive($object, ['spec' => ['suspend' => true]], $release));
    $this->fake->change(new ObjectRef('apps/v1', 'Deployment', 'api', 'shop'), fn (array $object): array => array_replace_recursive($object, ['metadata' => $metadata]));
    ($this->sync)();
    expect(($this->code)(fn () => EditGit::for($this->user, $this->cluster->team_id, ($this->object)($live))))->toBe($isIts ? null : ErrorCode::Refused);
})->with([
    'its own' => [[], [], true],
    'the release of another' => [['annotations' => ['meta.helm.sh/release-name' => 'db']], [], false],
    'another namespace' => [['annotations' => ['meta.helm.sh/release-namespace' => 'other']], [], false],
    'a name of its own' => [['annotations' => ['meta.helm.sh/release-name' => 'db']], ['spec' => ['releaseName' => 'db']], true],
    'a target namespace' => [['annotations' => ['meta.helm.sh/release-name' => 'shop-api']], ['spec' => ['targetNamespace' => 'shop']], true],
    'in the inventory' => [[], ['status' => ['inventory' => ['entries' => [['id' => 'shop_api_apps_Deployment', 'v' => 'v1']]]]], true],
    'not in the inventory' => [[], ['status' => ['inventory' => ['entries' => [['id' => 'shop_db_apps_Deployment', 'v' => 'v1']]]]], false],
    'a Kustomization that does not have it' => [['labels' => ['kustomize.toolkit.fluxcd.io/name' => 'apps', 'kustomize.toolkit.fluxcd.io/namespace' => 'flux-system']], [], false],
]);

it('is only paused when both that deploy it are', function () {
    $live = GitWorld::fluxHelm($this->fake);
    $this->fake->change(new ObjectRef('helm.toolkit.fluxcd.io/v2', 'HelmRelease', 'api', 'shop'), fn (array $object): array => array_replace_recursive($object, ['spec' => ['suspend' => true]]));
    $this->fake->change(new ObjectRef('apps/v1', 'Deployment', 'api', 'shop'), fn (array $object): array => array_replace_recursive($object, ['metadata' => ['labels' => ['kustomize.toolkit.fluxcd.io/name' => 'apps', 'kustomize.toolkit.fluxcd.io/namespace' => 'flux-system']]]));
    $kustomization = fn (array $more) => $this->fake->change(new ObjectRef('kustomize.toolkit.fluxcd.io/v1', 'Kustomization', 'apps', 'flux-system'), fn (array $object): array => array_replace_recursive($object, $more));
    $kustomization(['status' => ['inventory' => ['entries' => [1 => ['id' => 'shop_api_apps_Deployment', 'v' => 'v1']]]]]);
    ($this->sync)();
    expect(EditGit::for($this->user, $this->cluster->team_id, ($this->object)($live))->source->isPaused)->toBeFalse();
    $kustomization(['spec' => ['suspend' => true]]);
    expect(EditGit::for($this->user, $this->cluster->team_id, ($this->object)($live))->source->isPaused)->toBeTrue();
});

it('shows no password of a repository', function (string $url, string $shown) {
    expect(GitLocation::of($url, 'HEAD', '')->url)->toBe($shown)->and(GitLocation::of($url, 'HEAD', '')->repository()['name'])->toBe('acme/deploy');
})->with([
    ['https://me:secret@github.com/acme/deploy.git', 'https://github.com/acme/deploy.git'],
    ['https://secret@github.com/acme/deploy', 'https://github.com/acme/deploy'],
    ['https://a:b@c@github.com/acme/deploy', 'https://github.com/acme/deploy'],
    ['ssh://git:secret@github.com:22/acme/deploy', 'ssh://git@github.com:22/acme/deploy'],
    ['ssh://git@github.com:22/acme/deploy', 'ssh://git@github.com:22/acme/deploy'],
    ['git@github.com:acme/deploy', 'git@github.com:acme/deploy'],
]);
