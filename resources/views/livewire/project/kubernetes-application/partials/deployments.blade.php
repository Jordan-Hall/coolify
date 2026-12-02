@php
    $grid = 'grid-cols-[7rem_minmax(0,1fr)_7rem_9rem_8rem]';
    $types = ['finished' => 'success', 'failed' => 'error', 'in_progress' => 'warning'];
@endphp
<x-application.settings-section id="kubernetes-application-deployments" title="Deployment history" :flush="$deployments->isNotEmpty()"
    helper="Open a deployment to see its stages and its log. A rollback deploys the image and the settings of an earlier one again.">
    <x-slot:actions>
        <select class="select w-44" aria-label="Status" wire:model.live="deploymentStatus">
            <option value="">Every status</option>
            @foreach (\App\Enums\ApplicationDeploymentStatus::cases() as $case)
                <option value="{{ $case->value }}">{{ str($case->value)->replace(['_', '-'], ' ')->ucfirst() }}</option>
            @endforeach
        </select>
    </x-slot:actions>
    @if ($deployments->isEmpty())
        <x-empty size="sm" title="No deployments" description="Deploy the application to see it here." />
    @else
        <div class="data-table-header {{ $grid }}">
            <span>Started</span><span>Image</span><span>By</span><span>Status</span><span class="text-right">Actions</span>
        </div>
        <div class="data-table w-full">
            @foreach ($deployments as $row)
                <div wire:key="deployment-{{ $row->uuid }}" class="data-table-row {{ $grid }} py-2!">
                    <a {{ wireNavigate() }} class="text-[13px] underline" href="{{ route('project.kubernetes-application.deployment.show', [...$parameters, 'deployment_uuid' => $row->uuid]) }}"
                        title="{{ $row->created_at }}">{{ $row->created_at->diffForHumans(short: true) }}</a>
                    <span class="truncate font-mono text-[12px]" title="{{ $row->image }}">{{ $row->image }}</span>
                    <span class="truncate text-[13px]">{{ $row->user?->name ?? ucfirst($row->trigger) }}</span>
                    <span><x-status-badge :label="str($row->status->value)->replace(['_', '-'], ' ')->ucfirst()" :type="$types[$row->status->value] ?? 'neutral'" /></span>
                    <span class="flex justify-end">
                        @if ($row->status === \App\Enums\ApplicationDeploymentStatus::FINISHED && $row->id !== $current?->id && $row->spec !== null)
                            @can('deploy', $workload)
                                <x-forms.button wire:click="rollback('{{ $row->uuid }}')" wire:confirm="Deploy the image and the settings of this deployment again?">Roll back</x-forms.button>
                            @endcan
                        @endif
                    </span>
                </div>
            @endforeach
        </div>
        <div class="p-3">{{ $deployments->links() }}</div>
    @endif
</x-application.settings-section>
