{{-- The address and the login of a cluster (AsksForCredential). --}}
<x-forms.listbox id="source" label="Access with" wire:model.live="source" :options="[
    ['value' => 'token', 'label' => 'Endpoint and token'],
    ['value' => 'kubeconfig', 'label' => 'Kubeconfig'],
]" />
@if ($source === 'kubeconfig')
    <x-forms.textarea id="kubeconfig" label="Kubeconfig" rows="10" monospace wire:model.live.debounce.500ms="kubeconfig" required
        helper="Only the endpoint, the CA certificate and the login are kept. A kubeconfig that runs a program or reads a file is refused." />
    @if (count($contexts) > 1)
        <x-forms.listbox id="context" label="Context" wire:model.live="context"
            :options="collect($contexts)->map(fn ($item) => ['value' => $item, 'label' => $item])->all()" />
    @endif
@else
    <x-forms.input id="endpoint" label="API endpoint" placeholder="https://10.0.0.10:6443" helper="Private or VPN address."
        wire:model.live.debounce.500ms="endpoint" required />
    <x-forms.textarea id="ca" label="CA certificate" rows="5" monospace wire:model.live.debounce.500ms="ca"
        helper="Leave empty when a public authority signed the certificate of the cluster." />
    <x-forms.input id="token" type="password" label="Token" helper="From a short manifest you apply once."
        wire:model.live.debounce.500ms="token" required />
@endif
<div class="flex flex-wrap items-center gap-3">
    <x-forms.button type="button" wire:click="discover">Discover</x-forms.button>
    @if ($found)
        <x-status-badge :status="'Kubernetes '.$found['version'].' on '.$found['platform']" type="success" />
    @endif
</div>
