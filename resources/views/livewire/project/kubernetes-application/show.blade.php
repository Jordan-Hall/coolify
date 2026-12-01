@php
    $title = \App\Livewire\Project\KubernetesApplication\Show::SECTIONS[$section];
    $isRunning = str_starts_with($status, 'running') || str_starts_with($status, 'starting') || str_starts_with($status, 'degraded');
    $isDeploying = $deployment !== null && $deployment->active_workload_id !== null;
    $pollInterval = match (true) {
        $isDeploying => '2000ms',
        in_array($section, ['general', 'deployments', 'servers', 'scaling'], true) => '10000ms',
        default => null,
    };
@endphp

<div>
    <livewire:project.shared.configuration-checker :resource="$workload" wire:key="kubernetes-application-configuration-checker-{{ $workload->uuid }}" />

    <x-slot:title>{{ str($workload->name)->limit(10) }} > {{ $title }} | Coolify</x-slot>

    <nav wire:key="kubernetes-application-header-{{ $pollInterval ?? 'static' }}" class="w-full max-w-none pb-4 md:pb-6 lg:pb-0"
        @if ($pollInterval) wire:poll.{{ $pollInterval }}="refresh" @endif>
        <div class="mb-3 flex min-w-0 flex-col items-start gap-2 xl:hidden">
            <h1 class="min-w-0 max-w-full truncate text-[24px]! leading-7! font-semibold! tracking-tight!">{{ $workload->name }}</h1>
            <div class="relative flex w-full min-w-0 items-center gap-2">
                <x-status-summary :status="$status" />
                <x-kubernetes-application.links :workload="$workload" />
                @if ($this->runningDeploymentUrl)
                    <x-deploying-indicator :href="$this->runningDeploymentUrl" />
                @endif
            </div>
        </div>
        <div class="w-full xl:hidden">
            @can('deploy', $workload)
                <x-cluster-applications.deployment-actions id="kubernetes-application-mobile-actions" trigger-prefix="kubernetes-application"
                    :is-running="$isRunning" class="mb-3 flex w-full" />
            @endcan
            {{-- Keyed by state: the wire:ignore confirmations must render again when the state changes. --}}
            <div class="hidden" aria-hidden="true" wire:key="kubernetes-application-confirmations-{{ $isRunning ? 'running' : 'exited' }}">
                <x-modal-confirmation canGate="deploy" :canResource="$workload" title="Confirm Application Stopping?" buttonTitle="Stop" submitAction="stop"
                    :actions="['All pods of this application end.', 'Its volumes and their data stay.']"
                    :confirmWithText="false" :confirmWithPassword="false" step1ButtonText="Continue" step2ButtonText="Confirm">
                    <x-slot:trigger><button id="kubernetes-application-stop-trigger" type="button">Stop</button></x-slot:trigger>
                </x-modal-confirmation>
                <x-modal-confirmation canGate="deploy" :canResource="$workload" title="Confirm Application Restart?" buttonTitle="Restart" submitAction="restart"
                    :actions="['New pods start with the same image, and the old ones end when they are ready.']"
                    :confirmWithText="false" :confirmWithPassword="false" step2ButtonText="Confirm">
                    <x-slot:trigger><button id="kubernetes-application-restart-trigger" type="button">Restart</button></x-slot:trigger>
                </x-modal-confirmation>
            </div>
        </div>
        @teleport('#resource-action-hud-slot')
            <div class="hidden w-full items-center xl:flex xl:w-auto">
                <div class="resource-heading-navbar application-heading-actions flex w-full min-w-0 items-center justify-start gap-1 overflow-visible xl:w-auto xl:justify-end">
                    <div class="resource-heading-actions flex shrink-0 items-center gap-0.5">
                        @if ($this->runningDeploymentUrl)
                            <x-deploying-indicator :href="$this->runningDeploymentUrl" class="mr-1" />
                        @endif
                        <div class="resource-heading-menus flex shrink-0 items-center gap-2">
                            <x-status-summary :status="$status" />
                            <x-kubernetes-application.links :workload="$workload" />
                        </div>
                        @can('deploy', $workload)
                            <x-cluster-applications.deployment-actions id="kubernetes-application-desktop-actions" trigger-prefix="kubernetes-application"
                                :is-running="$isRunning" />
                        @endcan
                    </div>
                </div>
            </div>
        @endteleport
    </nav>

    <section class="application-settings-workspace mt-4 w-full max-w-none lg:mt-0">
        <div class="grid min-w-0 gap-8 xl:grid-cols-[210px_minmax(0,1fr)] xl:gap-8">
            <x-kubernetes-application.sidebar :section="$section" :parameters="$parameters" :workload="$workload" />

            <div class="application-settings-form flex min-w-0 flex-col gap-6">
                @if ($workload->deletion_message !== null)
                    <x-callout type="danger" title="The application could not be deleted">{{ $workload->deletion_message }}</x-callout>
                @elseif ($workload->deleting_at !== null)
                    <x-callout type="warning" title="The application is being deleted">Coolify removes what it made in the cluster.</x-callout>
                @elseif ($workload->is_maintenance_enabled)
                    <x-callout type="warning" title="Maintenance mode is on">Visitors see the maintenance page. The pods run on.</x-callout>
                @endif
                @if ($workload->cluster->is_connected === false)
                    <x-callout type="warning" title="Coolify cannot reach the cluster">
                        This page shows what it saw last. The application is not affected.
                    </x-callout>
                @endif
                @if ($workload->isAdopted() && $section === 'general')
                    <x-callout type="info" title="Coolify adopted this application">
                        It runs as {{ $workload->object_kind }} {{ $workload->object_name }} in {{ $workload->namespace }}. Only what Coolify took over can be changed here.
                    </x-callout>
                @endif

                @if ($verdict !== null && $verdict->checks !== [])
                    @include('livewire.project.kubernetes-application.partials.zero-downtime')
                @endif

                @foreach ($cards as $card)
                    @if ($section === 'domains' && $loop->first)
                        <livewire:project.kubernetes-application.domains :workload="$workload" wire:key="kubernetes-application-domains-{{ $workload->uuid }}" />
                    @endif
                    <livewire:project.kubernetes-application.settings :workload="$workload" :card="$card" wire:key="kubernetes-application-{{ $card }}-{{ $workload->uuid }}" />
                @endforeach

                @switch($section)
                    @case('environment-variables')
                        <livewire:project.shared.environment-variable.all :resource="$workload" wire:key="kubernetes-application-env-{{ $workload->uuid }}" />
                        @break
                    @case('storage')
                        <livewire:project.kubernetes-application.storage :workload="$workload" wire:key="kubernetes-application-storage-{{ $workload->uuid }}" />
                        @break
                    @case('logs')
                    @case('terminal')
                    @case('files')
                        @if ($object === null)
                            <x-empty size="lg" title="No pod to show" description="Deploy the application first." icon-name="file-content" />
                        @else
                            <livewire:dynamic-component :is="'project.kubernetes-application.'.$section" :workload="$workload" wire:key="kubernetes-application-{{ $section }}-{{ $object->uid }}" />
                        @endif
                        @break
                    @case('deployments')
                        @include($deployment === null ? 'livewire.project.kubernetes-application.partials.deployments' : 'livewire.project.kubernetes-application.partials.deployment')
                        @break
                    @case('previews')
                        <livewire:project.kubernetes-application.previews :workload="$workload" wire:key="kubernetes-application-previews-{{ $workload->uuid }}" />
                        @break
                    @case('servers')
                    @case('scaling')
                        @include('livewire.project.kubernetes-application.partials.pods')
                        @break
                    @case('scheduled-tasks')
                        <livewire:project.shared.scheduled-task.all :resource="$workload" wire:key="kubernetes-application-scheduled-tasks-{{ $workload->uuid }}" />
                        @break
                    @case('webhooks')
                        <livewire:project.shared.webhooks :resource="$workload" :key="'kubernetes-application-webhooks-'.$workload->uuid" />
                        @break
                    @case('maintenance')
                        @include('livewire.project.kubernetes-application.partials.maintenance')
                        @break
                    @case('resource-limits')
                        @if ($object !== null && $cards !== [])
                            @can('deploy', $workload)
                                <x-application.settings-section id="kubernetes-application-resize" title="Resize the pods that run"
                                    helper="Kubernetes changes the amounts of the pods without a restart where it can. The next deployment uses them in any case.">
                                    <x-forms.button wire:click="resize" canGate="update" :canResource="$workload">Resize now</x-forms.button>
                                </x-application.settings-section>
                            @endcan
                        @endif
                        @break
                    @case('resource-operations')
                        <livewire:project.kubernetes-application.operations :workload="$workload" wire:key="kubernetes-application-operations-{{ $workload->uuid }}" />
                        @break
                    @case('tags')
                        <livewire:project.shared.tags :resource="$workload" wire:key="kubernetes-application-tags-{{ $workload->uuid }}" />
                        @break
                    @case('danger')
                        <livewire:project.shared.danger :resource="$workload" wire:key="kubernetes-application-danger-{{ $workload->uuid }}" />
                        @break
                @endswitch
            </div>
        </div>
    </section>
</div>
