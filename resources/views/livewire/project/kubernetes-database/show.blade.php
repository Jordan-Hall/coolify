<div class="space-y-6">
    <div class="flex items-center justify-between">
        <div>
            <h1 class="text-xl font-bold">{{ $database->name }}</h1>
            <div class="mt-1 flex items-center gap-2 text-sm text-neutral-400">
                <x-status-summary :status="$database->statusSummary()" title="Database status" />
                <span>{{ strtoupper($database->engine) }} · {{ $database->cluster?->name }} / {{ $database->namespace }}</span>
            </div>
        </div>
        <div class="flex gap-2">
            <x-forms.button wire:click="deploy">Deploy</x-forms.button>
            <x-forms.button wire:click="stop">Stop</x-forms.button>
        </div>
    </div>

    <form wire:submit="save" class="space-y-4">
        <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
            <x-forms.input id="name" label="Name" wire:model="name" />
            <x-forms.input id="image" label="Image" wire:model="image" />
            <x-forms.input id="storageSize" label="Storage Size" wire:model="storageSize" />
            <x-forms.input id="publicPort" label="Public Port" type="number" wire:model="publicPort" />
        </div>
        <div class="flex gap-4">
            <x-forms.checkbox id="sslEnabled" label="Enable TLS / SSL" wire:model="sslEnabled" />
            <x-forms.checkbox id="isPublic" label="Public Access" wire:model="isPublic" />
        </div>
        <x-forms.textarea id="engineConfig" label="Engine Configuration" wire:model="engineConfig" rows="6" />
        <x-forms.button type="submit">Save</x-forms.button>
    </form>

    <div class="space-y-2">
        <h2 class="font-semibold">Backups ({{ $backups->count() }})</h2>
        @foreach ($backups as $backup)
            <div class="rounded border border-neutral-800 p-3 text-sm">
                <div class="font-medium">{{ $backup->name ?? $backup->description }} ({{ $backup->strategy }}) — {{ $backup->frequency }}</div>
                <div class="text-xs text-neutral-400">Executions: {{ $backup->executions->count() }}</div>
            </div>
        @endforeach
    </div>

    <div class="space-y-2">
        <h2 class="font-semibold">Imports ({{ $imports->count() }})</h2>
        @foreach ($imports as $import)
            <div class="flex items-center justify-between rounded border border-neutral-800 p-3 text-sm">
                <span>{{ $import->target_database }} ← {{ $import->source_path }}</span>
                <x-status-badge :status="ucfirst((string) $import->status)" :type="match ($import->status) { 'success' => 'success', 'failed' => 'error', 'running' => 'warning', default => 'neutral' }" />
            </div>
        @endforeach
    </div>
</div>
