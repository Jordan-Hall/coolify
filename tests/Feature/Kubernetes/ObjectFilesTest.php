<?php

use App\Jobs\Kubernetes\PrepareKubernetesFileDownloadJob;
use App\Livewire\KubernetesCluster\ObjectFiles;
use App\Livewire\KubernetesCluster\ObjectShow;
use App\Models\AuditEvent;
use App\Models\InstanceSettings;
use App\Models\KubernetesCluster;
use App\Models\Team;
use App\Services\Kubernetes\Data\CommandResult;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesFilesystemService;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\TerminalTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\FakeKubernetesGateway;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
    config()->set('constants.kubelink.url', 'http://kubelink:7090');
    app()->instance(KubernetesGateway::class, $this->gateway = new FakeKubernetesGateway);
    $this->fake = $this->gateway->add();
    $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => 'shop']]);
    $this->cluster = KubernetesCluster::factory()->for(Team::factory())->make(['name' => 'prod']);
    $this->cluster->setCredential(new Credential($this->fake->endpoint, token: $this->fake->token))->save();
    $this->namespace = AccessWorld::open($this->cluster);
    $this->web = AccessWorld::object($this->cluster, 'shop', ['name' => 'web', 'kind' => 'Deployment', 'plural' => 'deployments', 'api_version' => 'apps/v1']);
    $live = $this->fake->pod('shop', 'web-1');
    $this->pod = AccessWorld::object($this->cluster, 'shop', [
        'uid' => $live['metadata']['uid'], 'root_uid' => $this->web->uid, 'name' => 'web-1',
        'status' => ['containers' => [
            ['name' => 'setup', 'type' => 'init', 'state' => 'terminated', 'ready' => true, 'restarts' => 0],
            ['name' => 'main', 'type' => 'main', 'state' => 'running', 'ready' => true, 'restarts' => 0],
            ['name' => 'side', 'type' => 'main', 'state' => 'running', 'ready' => true, 'restarts' => 0],
        ]],
    ]);
    $this->target = TerminalTarget::identifier($this->pod, 'main');
    $this->be($this->user = AccessWorld::user($this->cluster->team, 'owner'));
    session(['currentTeam' => $this->cluster->team]);
    $this->folder = sys_get_temp_dir().'/files-'.bin2hex(random_bytes(6));
    File::makeDirectory($this->folder);
    $this->page = fn ($object = null) => Livewire::test(ObjectFiles::class, ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => ($object ?? $this->pod)->uid]);
    $this->opened = fn () => ($this->page)()->call('loadFiles')->call('goTo', $this->folder);
    $this->files = fn (bool $tools = false, ?string $readOnly = null) => new KubernetesFilesystemService(TerminalTarget::find($this->user, $this->cluster->team_id, $this->cluster->uuid, $this->target), $tools, $readOnly);
    $this->noShell = fn () => $this->gateway->answer = fn () => new CommandResult(-1, '', 'exec: "sh": executable file not found', false);
    $this->live = fn (Closure $change) => $this->fake->change($this->pod->ref(), $change);
    $this->events = fn () => AuditEvent::query()->where('event', 'like', 'kubernetes.file.%')->orderBy('id')->pluck('event')->all();
});

afterEach(fn () => File::deleteDirectory($this->folder));

it('lists the files of a container, on the page that applications have', function () {
    File::put("$this->folder/.env", 'A=1');
    File::makeDirectory("$this->folder/data");
    symlink('/nowhere', "$this->folder/link");
    ($this->page)($this->web)->assertSet('filesLoaded', false)->call('loadFiles')->assertSet('container', $this->target)->assertSee('web-1 \u00b7 main', false)->assertDontSee('web-1 \u00b7 setup', false)
        ->assertSet('currentPath', getcwd())
        ->call('goTo', $this->folder)->assertSet('entries', fn (array $entries) => collect($entries)->sortBy('name')->pluck('type', 'name')->all() === ['.env' => 'file', 'data' => 'dir', 'link' => 'symlink'])
        ->assertSee('Changes outside a volume are lost when the container restarts.')
        ->call('open', 'data')->assertSet('currentPath', "$this->folder/data")->assertSet('entries', []);
    Livewire::test(ObjectShow::class, ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $this->pod->uid])
        ->assertSee(route('kubernetes-cluster.files', ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $this->pod->uid]));
    $this->get(route('kubernetes-cluster.files', ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $this->pod->uid]))->assertOk();
});

it('makes, edits, renames, uploads and deletes files, and keeps the permissions of what it changes', function () {
    $file = "$this->folder/it's.conf";
    $page = ($this->opened)()->call('createDirectory', 'new')->call('createFile', "it's.conf");
    expect("$this->folder/new")->toBeDirectory()->and($file)->toBeFile();
    chmod($file, 0600);
    $content = str_repeat("é\n", 60_000);
    $page->call('openEditor', "it's.conf")->set('editorContent', $content)->call('saveEditor')->assertDispatched('success', 'Saved.');
    expect(File::get($file))->toBe($content)->and(fileperms($file) & 0777)->toBe(0600)
        ->and(File::files($this->folder, true))->toHaveCount(1);
    $page->call('openEditor', "it's.conf")->assertSet('editorContent', $content)->call('closeEditor');
    $page->call('chmodEntry', "it's.conf", '640')->call('renameEntry', "it's.conf", 'b.conf');
    clearstatcache();
    expect(fileperms("$this->folder/b.conf") & 0777)->toBe(0640);
    $page->set('upload', UploadedFile::fake()->createWithContent('logo.png', "\x89PNG\0\xFF"))->call('uploadFile')->assertDispatched('success', 'Uploaded.');
    expect(File::get("$this->folder/logo.png"))->toBe("\x89PNG\0\xFF");
    $page->call('deleteEntry', 'new');
    expect("$this->folder/new")->not->toBeDirectory();
    expect(array_values(array_unique(($this->events)())))->toEqualCanonicalizing(['kubernetes.file.make-directory', 'kubernetes.file.create', 'kubernetes.file.read', 'kubernetes.file.upload', 'kubernetes.file.chmod', 'kubernetes.file.rename', 'kubernetes.file.delete']);
    $event = AuditEvent::query()->where('event', 'kubernetes.file.chmod')->sole();
    expect($event->team_id)->toBe($this->cluster->team_id)->and(json_encode($event->getAttributes()))->toContain('web-1')->toContain('640')
        ->and(AuditEvent::query()->get()->toJson())->not->toContain(json_encode(str_repeat("é\n", 10)));
});

it('leaves a file as it was when the upload breaks off', function () {
    File::put("$this->folder/a", 'old');
    $this->gateway->answer = fn (array $command) => str_contains($command[2], 'mktemp')
        ? new CommandResult(0, "$this->folder/.coolify-abcdef\n", '', false)
        : new CommandResult(1, '', 'No space left on device', false);
    File::put("$this->folder/local", 'new');
    expect(fn () => ($this->files)()->upload("$this->folder/local", "$this->folder/a"))->toThrow(RuntimeException::class, 'No space left on device');
    $commands = array_map(fn ($sent) => $sent[3][2], array_values(array_filter($this->gateway->sent, fn ($sent) => $sent[0] === 'run')));
    expect($commands)->toHaveCount(3)->and($commands[2])->toStartWith('rm -f ')->and(File::get("$this->folder/a"))->toBe('old');
});

it('does not replace a file with a part of the upload', function () {
    File::put("$this->folder/a", 'old');
    File::put("$this->folder/local", 'new content');
    $this->gateway->answer = fn (array $command) => new CommandResult(0, str_contains($command[2], 'mktemp') ? "$this->folder/.coolify-abcdef
" : '4
', '', false);
    expect(fn () => ($this->files)()->upload("$this->folder/local", "$this->folder/a"))->toThrow(RuntimeException::class, 'did not get all of the file');
    $commands = array_map(fn ($sent) => $sent[3][2], array_values(array_filter($this->gateway->sent, fn ($sent) => $sent[0] === 'run')));
    expect($commands)->toHaveCount(3)->and($commands[2])->toStartWith('rm -f ');
});

it('does not edit what is not text or is too large', function (string $content) {
    File::put("$this->folder/a", $content);
    ($this->opened)()->call('openEditor', 'a')->assertDispatched('error')->assertSet('editorOpen', false)->assertSet('editorContent', '');
})->with(['binary' => ["a\0b"], 'not UTF-8' => ["\xFF\xFE"], 'too large' => [fn () => str_repeat('a', 5 * 1024 * 1024 + 1)]]);

it('says what a container answered, also when it shows nothing', function (CommandResult $result, string $message) {
    $page = ($this->opened)();
    $this->gateway->answer = fn () => $result;
    $page->call('refresh')->assertDispatched('error', $message)->assertSet('entries', []);
})->with([
    'a failure' => [new CommandResult(1, '', 'Input/output error', false), 'Input/output error'],
    'no text' => [new CommandResult(9, '', '', false), 'The command ended with code 9.'],
    'too much' => [new CommandResult(-1, 'x', '', true), 'This is too much to show here. Use the terminal.'],
]);

it('lets who may not change the pod read its files only', function () {
    File::put("$this->folder/a", 'old');
    $this->namespace->update(['is_writable' => false]);
    $page = ($this->opened)()->assertSee('You can read these files, but not change them.')->call('openEditor', 'a')->assertSet('editorContent', 'old')->set('editorContent', 'new');
    foreach ([['saveEditor'], ['createFile', 'b'], ['createDirectory', 'b'], ['chmodEntry', 'a', '777'], ['renameEntry', 'a', 'b'], ['deleteEntry', 'a']] as $call) {
        $page->call(...$call)->assertDispatched('error')->assertNotDispatched('success');
    }
    $page->set('upload', UploadedFile::fake()->createWithContent('b', 'x'))->call('uploadFile')->assertDispatched('error');
    expect(File::get("$this->folder/a"))->toBe('old')->and(fileperms("$this->folder/a") & 0777)->not->toBe(0777)
        ->and(File::files($this->folder, true))->toHaveCount(1)->and(($this->events)())->toBe(['kubernetes.file.read']);
});

it('closes when the permission ends', function (Closure $end) {
    $page = ($this->opened)();
    $end->call($this);
    $sent = count($this->gateway->sent);
    $page->call('createFile', 'a')->assertForbidden();
    expect($this->gateway->sent)->toHaveCount($sent)->and("$this->folder/a")->not->toBeFile();
})->with([
    'terminals off' => [fn () => $this->namespace->update(['is_terminal_enabled' => false])],
    'no admin' => [function () {
        $this->user->teams()->updateExistingPivot($this->cluster->team_id, ['role' => 'member']);
        $this->be($this->user->fresh());
    }],
]);

it('does not take a container that the page did not give', function () {
    ($this->opened)()->call('selectContainer', "{$this->pod->uid}:setup")->assertSet('container', $this->target)
        ->call('selectContainer', "{$this->web->uid}:main")->assertSet('container', $this->target);
});

it('asks for a debug container when the image has no shell, and reads through it', function () {
    ($this->noShell)();
    $this->fake->debugState = ['waiting' => ['reason' => 'ContainerCreating']];
    $page = ($this->page)()->call('loadFiles')->assertSet('shellUnavailable', true)->assertSet('currentPath', '/')->assertSee('Its image has no shell')->assertSee('Add debug container')
        ->call('startDebug')->assertSee('The debug container starts.')->call('checkDebug')->assertSet('debug', fn ($debug) => $debug !== null);
    ($this->live)(function (array $live) {
        $live['status']['ephemeralContainerStatuses'][0]['state'] = ['running' => []];

        return $live;
    });
    $this->gateway->answer = fn () => new CommandResult(0, "directory\t1\t1\t755\troot\troot\t./etc\n", '', false);
    $page->call('checkDebug')->assertSet('debug', null)->assertSet('shellUnavailable', false)->assertSet('useHelper', true)->assertSet('entries.0.name', 'etc');
    [, , $container, $command] = collect($this->gateway->sent)->where(0, 'run')->last();
    expect($container->container)->toStartWith('debug-')->and($command[2])->toStartWith('[ -x /proc/1/root/ ] ||')->toContain("cd '/proc/1/root/'");
    // A second person does not add another one.
    $count = fn () => collect($this->gateway->sent)->where(0, 'act')->count();
    $before = $count();
    $page->call('startDebug');
    expect($count())->toBe($before);
});

it('does not read through a debug container whose first process is another', function (array $spec) {
    ($this->noShell)();
    ($this->live)(fn (array $live) => array_replace_recursive($live, ['spec' => $spec]));
    $page = ($this->page)()->call('loadFiles')->assertSet('shellUnavailable', true)->assertSee('share their processes')
        ->call('startDebug')->assertDispatched('error');
    expect(collect($this->gateway->sent)->where(0, 'act'))->toBeEmpty();
})->with(['host' => [['hostPID' => true]], 'shared' => [['shareProcessNamespace' => true]]]);

it('takes only a running debug container of Coolify that was added for this container', function (array $change) {
    $debug = [...['name' => 'debug-1', 'image' => config('constants.kubelink.debug_image'), 'targetContainerName' => 'main', 'state' => ['running' => []]], ...$change];
    ($this->live)(function (array $live) use ($debug) {
        $live['spec']['ephemeralContainers'] = [collect($debug)->except('state')->all()];
        $live['status']['ephemeralContainerStatuses'] = [['name' => 'debug-1', 'state' => $debug['state']]];

        return $live;
    });
    expect(TerminalTarget::find($this->user, $this->cluster->team_id, $this->cluster->uuid, $this->target)->tools()?->container)->toBe($change === [] ? 'debug-1' : null);
})->with(['right' => [[]], 'image' => [['image' => 'evil']], 'target' => [['targetContainerName' => 'other']], 'ended' => [['state' => ['terminated' => []]]]]);

it('does not follow links out of the container in a debug container', function () {
    $files = ($this->files)(true);
    $command = $files->buildListCommand('/var/run');
    expect($command)->toContain("for path in '/proc/1/root/var' '/proc/1/root/var/run'; do")
        ->and($files->buildDeleteCommand('/var/run'))->toContain("for path in '/proc/1/root/var'; do")->toContain("rm -rf -- '/proc/1/root/var/run'")
        ->and($files->buildRenameCommand('/a', '/b/c'))->toContain("for path in '/proc/1/root/b'; do")->toContain("mv -- '/proc/1/root/a' '/proc/1/root/b/c'");
    mkdir("$this->folder/real");
    symlink("$this->folder/real", "$this->folder/link");
    // The same check, run against a folder of this machine.
    $check = fn (string $name) => Process::run(['sh', '-c', str_replace(['/proc/1/root/ ]', '/proc/1/root'], ['/ ]', $this->folder], $files->buildListCommand("/$name"))]);
    expect($check('real')->exitCode())->toBe(0)->and($check('link')->exitCode())->toBe(1)->and($check('link')->errorOutput())->toContain('is a link. Open its target instead.');
});

it('downloads a file and a folder exactly, once and for this user', function () {
    $bytes = random_bytes(30_000);
    File::put("$this->folder/a.bin", $bytes);
    File::makeDirectory("$this->folder/dir");
    File::put("$this->folder/dir/b", 'x');
    $page = ($this->opened)();
    $url = fn (string $name) => $page->call('download', $name)->effects['redirect'];
    $link = $url('a.bin');
    $response = $this->get($link)->assertOk()->assertHeader('Content-Length', '30000');
    expect($response->streamedContent())->toBe($bytes);
    $this->get($link)->assertNotFound();
    $response = $this->get($url('dir'))->assertOk()->assertDownload('dir.tar.gz');
    File::put("$this->folder/out.tgz", $response->streamedContent());
    expect(Process::run(['tar', 'tzf', "$this->folder/out.tgz"])->output())->toContain('./b')
        ->and(($this->events)())->toBe(['kubernetes.file.download', 'kubernetes.file.download']);
    $link = $url('a.bin');
    $this->be(AccessWorld::user($this->cluster->team, 'owner'));
    session(['currentTeam' => $this->cluster->team]);
    $this->get($link)->assertNotFound();
});

it('asks for the permission again when the download starts', function (Closure $change, int $status) {
    File::put("$this->folder/a", 'x');
    $link = ($this->opened)()->call('download', 'a')->effects['redirect'];
    $change->call($this);
    $this->get($link)->assertStatus($status);
    expect(($this->events)())->toBe([]);
})->with([
    'terminals off' => [fn () => $this->namespace->update(['is_terminal_enabled' => false]), 403],
    'file gone' => [fn () => File::delete("$this->folder/a"), 409],
    'pod gone' => [fn () => $this->pod->delete(), 404],
    'another team' => [function () {
        $team = Team::factory()->create();
        $team->members()->attach($this->user, ['role' => 'owner']);
        $this->be($this->user->fresh());
        session(['currentTeam' => $team]);
    }, 403],
]);

it('refuses a download that cannot start, and breaks one off that does not end', function () {
    $target = TerminalTarget::find($this->user, $this->cluster->team_id, $this->cluster->uuid, $this->target);
    expect(fn () => (new KubernetesFilesystemService($target))->download('/nowhere', false))->toThrow(KubernetesException::class, 'nowhere');
    $this->gateway->answer = fn () => new CommandResult(1, 'half', '', false);
    $got = '';
    expect(function () use ($target, &$got) {
        (new KubernetesFilesystemService($target))->streamDownload('/a', false, function (string $part) use (&$got) {
            $got .= $part;
        });
    })->toThrow(KubernetesException::class)->and($got)->toBe('half');
});

it('puts a download in the storage, after it asked again', function () {
    File::put("$this->folder/a", 'content');
    $body = null;
    Http::fake(function ($request) use (&$body) {
        $body = $request->body();

        return Http::response('', 200);
    });
    ($this->files)()->uploadToS3("$this->folder/a", false, 'https://s3.test/key?sig=1', ['Content-Type' => 'text/plain', 'x-amz-acl' => 'private']);
    expect($body)->toBe('content');
    Http::assertSent(fn ($request) => $request->method() === 'PUT' && $request->hasHeader('Content-Length', '7') && $request->hasHeader('x-amz-acl', 'private') && $request->hasHeader('Content-Type', 'text/plain'));
    $this->gateway->answer = fn () => new CommandResult(1, 'half', '', false);
    expect(fn () => ($this->files)()->uploadToS3('/a', false, 'https://s3.test/key', []))->toThrow(KubernetesException::class);
    Http::assertSentCount(1);
    $this->namespace->update(['is_terminal_enabled' => false]);
    $job = new PrepareKubernetesFileDownloadJob('id', $this->user->id, $this->cluster->team_id, $this->cluster->uuid, $this->target, '/a', false, 'a', 1);
    expect(fn () => (fn () => $this->upload('https://s3.test/key', []))->call($job))->toThrow(KubernetesException::class);
    Http::assertSentCount(1);
});

it('does not put a file where a redirect points', function () {
    File::put("$this->folder/a", 'content');
    Http::fake(['s3.test/*' => Http::response('', 307, ['Location' => 'http://169.254.169.254/']), '*' => Http::response('')]);
    rescue(fn () => ($this->files)()->uploadToS3("$this->folder/a", false, 'https://s3.test/key', []), report: false);
    Http::assertSentCount(1);
});

it('refuses a path that could be a command', function (string $path) {
    expect(fn () => ($this->files)()->buildListCommand($path))->toThrow(Exception::class);
})->with(['$(id)', '/a;id', "/a\nid", '`id`']);
