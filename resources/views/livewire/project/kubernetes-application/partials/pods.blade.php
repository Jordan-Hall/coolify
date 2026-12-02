@php $grid = 'grid-cols-[minmax(0,2fr)_minmax(0,1fr)_7rem_6rem]'; @endphp
<x-application.settings-section id="kubernetes-application-pods" title="Pods" :flush="$pods->isNotEmpty()"
    helper="Kubernetes places the pods on the servers of the cluster. Labels of servers under Resource Limits narrow that down.">
    @if ($pods->isEmpty())
        <x-empty size="sm" title="No pods" description="The application does not run." />
    @else
        <div class="data-table-header {{ $grid }}">
            <span>Pod</span><span>Server</span><span>Restarts</span><span class="text-right">Status</span>
        </div>
        <div class="data-table w-full">
            @foreach ($pods as $pod)
                <div wire:key="pod-{{ $pod->uid }}" class="data-table-row {{ $grid }} py-2!">
                    <span class="truncate font-mono text-[12px]" title="{{ $pod->name }}">{{ $pod->name }}</span>
                    <span class="truncate text-[13px]">{{ $pod->status['node'] ?? 'Not placed' }}</span>
                    <span class="text-[13px]">{{ collect($pod->status['containers'] ?? [])->sum('restarts') }}</span>
                    <span class="text-right text-[13px]">{{ ucfirst($pod->health->value) }}</span>
                </div>
            @endforeach
        </div>
    @endif
</x-application.settings-section>
