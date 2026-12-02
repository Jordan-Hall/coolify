@php
    use App\Enums\KubernetesDeploymentStage as Stage;
    use App\Enums\ApplicationDeploymentStatus as Status;
    $labels = ['build' => 'Build', 'checks' => 'Checks', 'migrate' => 'Migrate', 'start' => 'Start new', 'switch' => 'Switch traffic', 'drain' => 'Drain old', 'done' => 'Done'];
    $isOver = ! in_array($deployment->status, [Status::QUEUED, Status::IN_PROGRESS], true);
    $canDeploy = auth()->user()->can('deploy', $workload);
@endphp
<x-application.settings-section id="kubernetes-application-deployment" title="Deployment">
    <x-slot:badges>
        <span><x-status-badge :label="str($deployment->status->value)->replace(['_', '-'], ' ')->ucfirst()"
            :type="match ($deployment->status) { Status::FINISHED => 'success', Status::FAILED => 'error', Status::IN_PROGRESS => 'warning', default => 'neutral' }" /></span>
    </x-slot:badges>
    <x-slot:actions>
        <a {{ wireNavigate() }} class="button" href="{{ route('project.kubernetes-application.deployments', $parameters) }}">All deployments</a>
        @if ($canDeploy && ! $isOver)
            <x-forms.button isError wire:click="cancel('{{ $deployment->uuid }}')" :disabled="$deployment->is_cancel_requested">Stop</x-forms.button>
        @endif
        @if ($canDeploy && $current !== null && $current->id !== $deployment->id && ($isOver ? $deployment->status === Status::FINISHED && $deployment->spec !== null : true))
            <x-forms.button wire:click="rollback('{{ $isOver ? $deployment->uuid : $current->uuid }}')" wire:confirm="Deploy the image and the settings of that deployment again?">Roll back</x-forms.button>
        @endif
    </x-slot:actions>

    <ol class="flex flex-wrap items-center gap-2" aria-label="Stages">
        @foreach (Stage::cases() as $stage)
            @php
                $isPast = $stage->isBefore($deployment->stage) || $deployment->status === Status::FINISHED;
                $isNow = ! $isPast && $stage === $deployment->stage && $deployment->status !== Status::QUEUED;
            @endphp
            <li wire:key="stage-{{ $stage->value }}" @if ($isNow) aria-current="step" @endif @class([
                'rounded-full px-3 py-1 text-[12px] ring-1',
                'bg-success/10 text-success ring-success/20' => $isPast,
                'bg-error/10 text-error ring-error/20' => $isNow && $deployment->status === Status::FAILED,
                'bg-warning/10 text-warning ring-warning/20' => $isNow && $deployment->status !== Status::FAILED,
                'text-neutral-500 ring-neutral-200 dark:text-fg-dim dark:ring-white/[0.08]' => ! $isPast && ! $isNow,
            ])>{{ $labels[$stage->value] }}</li>
        @endforeach
    </ol>

    @if ($deployment->message)
        <x-callout :type="$deployment->status === Status::FAILED ? 'danger' : 'info'" title="{{ $deployment->status === Status::FAILED ? 'The deployment failed' : 'Message' }}">{{ $deployment->message }}</x-callout>
    @endif

    <dl class="grid gap-4 text-[13px] sm:grid-cols-3">
        @foreach (array_filter([
            'Old pods serving' => (string) $deployment->old_pods, 'New pods serving' => (string) $deployment->new_pods,
            'Runtime' => $workload->cluster->name.' (Kubernetes)', 'Image' => $deployment->image, 'Commit' => $deployment->commit,
            'Started by' => $deployment->user?->name ?? ucfirst($deployment->trigger),
            'Started' => $deployment->started_at?->diffForHumans(), 'Duration' => $deployment->started_at !== null ? $deployment->started_at->diffForHumans($deployment->finished_at ?? now(), true) : null,
            'Rollback to' => $deployment->rollbackOf?->created_at?->diffForHumans(),
        ], fn ($value) => $value !== null && $value !== '') as $term => $value)
            <div wire:key="fact-{{ $term }}" class="min-w-0">
                <dt class="text-neutral-500 dark:text-fg-dim">{{ $term }}</dt>
                <dd class="break-words text-black dark:text-fg">{{ $value }}</dd>
            </div>
        @endforeach
    </dl>
</x-application.settings-section>

<x-application.settings-section id="kubernetes-application-deployment-log" title="Log">
    @if (! $this->canViewSensitive())
        <x-callout type="info" title="Hidden (only admins can view)">Deployment logs can contain secrets.</x-callout>
    @else
        <div class="max-h-[60vh] overflow-auto rounded-md bg-neutral-950 p-3 font-mono text-[12px] leading-5 text-neutral-200" role="log" tabindex="0" aria-label="Deployment log">
            @forelse ($deployment->log ?? [] as $line)
                <div wire:key="line-{{ $loop->index }}" @class(['whitespace-pre-wrap break-words', 'text-error' => $line['type'] === 'stderr'])><span class="text-neutral-500">{{ \Illuminate\Support\Carbon::parse($line['at'])->format('H:i:s') }}</span> {{ $line['text'] }}</div>
            @empty
                <div class="text-neutral-500">Nothing yet.</div>
            @endforelse
        </div>
    @endif
</x-application.settings-section>
