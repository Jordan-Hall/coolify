<div class="w-full">
    <x-slot:title>{{ str($stack->name)->limit(24) }} | Kubernetes Stack | Coolify</x-slot>
    <header class="mb-5 flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-[24px]! leading-7! font-semibold! tracking-tight!">{{ $stack->name }}</h1>
            <div class="mt-1 flex items-center gap-2 text-xs text-neutral-500 dark:text-fg-dim">
                <x-status-summary :status="$status" />
                <span>{{ $stack->cluster->name }} · {{ $stack->namespace }}</span>
            </div>
        </div>
        @if ($canDeploy)
            <div class="flex flex-wrap items-center gap-2">
                <x-forms.button type="button" isHighlighted wire:click="deploy">Deploy</x-forms.button>
                <x-forms.button type="button" wire:click="restart">Restart</x-forms.button>
                <x-forms.button type="button" wire:click="stop">Stop</x-forms.button>
            </div>
        @endif
    </header>

    <div class="flex flex-col gap-6">
        <x-application.settings-section title="Services">
            <div class="flex flex-col gap-3">
                @foreach ($services as $service)
                    <div wire:key="stack-service-{{ $service->uuid }}" class="flex flex-wrap items-center justify-between gap-2 rounded border border-neutral-200 p-3 dark:border-white/[0.08]">
                        <div>
                            <a class="font-medium hover:underline" href="{{ $service->link() }}">{{ $service->stack_service_name }}</a>
                            <span class="ml-2 text-xs text-neutral-500 dark:text-fg-dim">{{ $service->image }}</span>
                            <span class="ml-2"><x-status-summary :status="$service->status()" /></span>
                        </div>
                        @if ($canDeploy)
                            <div class="flex items-center gap-2">
                                <x-forms.button type="button" wire:click="restartService('{{ $service->uuid }}')">Restart</x-forms.button>
                                <x-forms.button type="button" wire:click="stopService('{{ $service->uuid }}')">Stop</x-forms.button>
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        </x-application.settings-section>

        @if ($canUpdate)
            <form wire:submit="save">
                <x-application.settings-section title="Stack Configuration">
                    <x-slot:actions><x-forms.button type="submit">Save</x-forms.button></x-slot:actions>
                    <div class="flex flex-col gap-4">
                        <x-forms.input id="name" label="Name" required />
                        <x-forms.input id="description" label="Description" />
                        <x-forms.checkbox id="isRawCompose" label="Raw Compose deployment" />
                        @if ($canViewSensitive)
                            <x-forms.textarea id="composeRaw" label="Docker Compose YAML" rows="14" monospace />
                        @endif
                    </div>
                </x-application.settings-section>
            </form>
        @endif

        @if ($canDelete)
            <x-application.settings-section title="Danger Zone">
                <x-forms.button type="button" isError wire:click="delete">Delete Stack</x-forms.button>
            </x-application.settings-section>
        @endif
    </div>
</div>
