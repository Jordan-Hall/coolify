<div class="flex flex-col gap-6">
    @if ($workload->isAdopted())
        <x-callout type="info" title="An adopted application cannot be cloned">Coolify knows only a part of it.</x-callout>
    @elsecan('viewSensitive', $workload)
        <form wire:submit="cloneTo">
            <x-application.settings-section id="kubernetes-application-clone" title="Clone"
                helper="A new application with the same settings, variables, files, storage, tags and tasks. It has no domain and no published port, and is not deployed.">
                <x-slot:actions><x-forms.button type="submit" :disabled="$destinations->isEmpty()">Clone</x-forms.button></x-slot:actions>
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-forms.input id="name" label="Name" required />
                    <div>
                        <label class="mb-1 block text-[13px]" for="clone-environment">Environment</label>
                        <select id="clone-environment" class="select" wire:model="cloneEnvironment">
                            @foreach ($environments as $environment)
                                <option value="{{ $environment->uuid }}">{{ $environment->project->name }} / {{ $environment->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="mb-1 block text-[13px]" for="clone-destination">Cluster and namespace</label>
                        <select id="clone-destination" class="select" wire:model.live="destination">
                            @foreach ($destinations as $namespace)
                                <option value="{{ $namespace->uid }}">{{ $namespace->cluster->name }} / {{ $namespace->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    @if ($destination === $workload->namespace_uid)
                        @can('update', $workload)
                            <x-forms.checkbox id="withVolumes" label="Clone volume data"
                                helper="The first deployment of the clone copies the data. This application runs on. If it writes meanwhile, as a database does, stop it first or the copy may be incomplete." />
                        @endcan
                    @else
                        <p class="text-[13px] text-neutral-500 dark:text-fg-dim">The volumes of the clone are empty. Data can be copied only to the same namespace.</p>
                    @endif
                </div>
            </x-application.settings-section>
        </form>
    @endif
    @can('update', $workload)
        <form wire:submit="moveTo">
            <x-application.settings-section id="kubernetes-application-move" title="Move" helper="Another environment or project. The pods stay where they are.">
                <x-slot:actions><x-forms.button type="submit">Move</x-forms.button></x-slot:actions>
                <select class="select" aria-label="Environment" wire:model="moveEnvironment">
                    <option value="">Choose an environment</option>
                    @foreach ($environments->where('id', '!=', $workload->environment_id) as $environment)
                        <option value="{{ $environment->uuid }}">{{ $environment->project->name }} / {{ $environment->name }}</option>
                    @endforeach
                </select>
            </x-application.settings-section>
        </form>
    @endcan
</div>
