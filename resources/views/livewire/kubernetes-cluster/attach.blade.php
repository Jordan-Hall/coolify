<div class="w-full">
    <x-slot:title>Attach existing | Coolify</x-slot>
    <header class="mb-5">
        <x-back-link :href="route('server.index')">Servers & Clusters</x-back-link>
        <h1 class="text-[24px]! leading-7! font-semibold! tracking-tight!">Attach existing</h1>
        <p class="mt-1 text-[13px] text-neutral-500 dark:text-fg-dim">Attach a running K3s or Kubernetes cluster. Nothing is reinstalled.</p>
    </header>

    <form wire:submit="connect" class="application-settings-form flex flex-col gap-6">
        <x-callout type="info" title="Attaching changes nothing that runs">
            No restart, reinstall, wipe or layer replacement.
        </x-callout>
        <x-application.settings-section title="Access">
            <div class="flex flex-col gap-4">
                <x-forms.input id="name" label="Name" placeholder="production" required />
                <x-forms.input id="description" label="Description" />
                @include('livewire.kubernetes-cluster.partials.credential')
            </div>
        </x-application.settings-section>
        <x-application.settings-section title="Read-only access" collapsible
            helper="A login that can read workloads, networking, storage and nodes, but no Secrets, and can change nothing. To show other kinds, add their groups to the role.">
            <div class="flex flex-col gap-4">
                <p class="text-[13px] text-neutral-500 dark:text-fg-dim">Apply this manifest once with <code>kubectl apply -f</code>, then read the token and the CA certificate.</p>
                <x-forms.copy-input label="Token" :text="$readToken" />
                <x-forms.copy-input label="CA certificate" :text="$readCertificate" />
                <pre data-testid="observer-manifest" class="max-h-96 overflow-auto rounded-lg border border-neutral-200 p-3 text-xs dark:border-white/[0.08]">{{ $manifest }}</pre>
            </div>
        </x-application.settings-section>
        <div class="flex justify-end">
            <x-forms.button type="submit" isHighlighted>Attach cluster</x-forms.button>
        </div>
    </form>
</div>
