<section data-testid="server-index-kubernetes" class="w-full" wire:poll.30s>
    <x-section-heading title="Kubernetes clusters" subtitle="Clusters that Coolify is attached to." />
    @if ($clusters->isEmpty())
        <x-empty title="No Kubernetes clusters yet" description="Attach a K3s or Kubernetes cluster that already runs." icon-name="cluster" />
    @endif
    <div class="flex flex-col gap-4">
        @foreach ($clusters as $cluster)
            @php([$status, $statusType] = $cluster->statusBadge())
            <a wire:key="kubernetes-cluster-{{ $cluster->uuid }}" href="{{ route('kubernetes-cluster.show', ['cluster_uuid' => $cluster->uuid]) }}" {{ wireNavigate() }}
                class="flex items-center gap-3 overflow-hidden rounded-xl border border-neutral-200 bg-white px-4 py-3 shadow-sm hover:no-underline dark:border-white/[0.08] dark:bg-white/[0.05]">
                <div class="resource-glyph flex size-8 shrink-0 items-center justify-center rounded-lg border border-neutral-200 bg-neutral-50 text-neutral-500">
                    <x-reicon name="cluster" class="size-4" />
                </div>
                <div class="min-w-0">
                    <div class="flex min-w-0 flex-wrap items-center gap-2">
                        <span class="truncate text-[13px] font-semibold text-black dark:text-fg">{{ $cluster->name }}</span>
                        <x-status-badge :status="$status" :type="$statusType" />
                    </div>
                    <p class="mt-0.5 truncate text-[11px] text-neutral-500 dark:text-fg-faint">
                        {{ collect([$cluster->version, $cluster->platform, $cluster->description])->filter()->join(' · ') }}
                    </p>
                </div>
            </a>
        @endforeach
    </div>
</section>
