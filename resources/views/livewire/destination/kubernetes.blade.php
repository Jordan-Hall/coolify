<div class="application-settings-form w-full">
    <x-slot:title>{{ str($namespace->name)->limit(24) }} | Destinations | Coolify</x-slot>
    <header class="mb-5">
        <x-back-link :href="route('destination.index')">Destinations</x-back-link>
        <div class="flex flex-wrap items-center gap-2">
            <h1 class="text-[24px]! leading-7! font-semibold! tracking-tight!">{{ $namespace->name }}</h1>
            <x-status-badge label="Kubernetes" type="success" />
            <span class="ml-auto"></span>
            @can('update', $cluster)
                <a class="button" href="{{ route('kubernetes-cluster.access', ['cluster_uuid' => $cluster->uuid]) }}" {{ wireNavigate() }}>Access</a>
            @endcan
        </div>
    </header>
    <div class="flex flex-col gap-6">
        <x-application.settings-section title="Destination">
            <dl class="grid gap-2 text-[13px] sm:grid-cols-[8rem_minmax(0,1fr)]">
                <dt class="text-neutral-500 dark:text-fg-dim">Cluster</dt>
                <dd><a class="hover:underline" href="{{ $cluster->link(currentTeam()->id) }}" {{ wireNavigate() }}>{{ $cluster->name }}</a></dd>
                <dt class="text-neutral-500 dark:text-fg-dim">Namespace</dt>
                <dd class="break-all">{{ $namespace->name }}</dd>
            </dl>
        </x-application.settings-section>
        <x-application.settings-section title="Resources">
            @forelse ($workloads as $workload)
                <a wire:key="{{ $workload->uuid }}" class="flex flex-wrap items-center gap-2 text-[13px] hover:underline" href="{{ $workload->link() }}" {{ wireNavigate() }}>
                    <span class="font-medium text-black dark:text-fg">{{ $workload->name }}</span>
                    <span class="text-neutral-500 dark:text-fg-dim">{{ $workload->project->name }} / {{ $workload->environment->name }}</span>
                </a>
            @empty
                <p class="text-[13px] text-neutral-500 dark:text-fg-dim">No resources are in this namespace.</p>
            @endforelse
        </x-application.settings-section>
    </div>
</div>
