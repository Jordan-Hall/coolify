<div class="flex flex-col gap-6">
    @if ($ingress === null)
        <x-callout type="warning" title="The cluster does not serve domains yet">Choose the ingress on the page of the cluster first.</x-callout>
    @endif
    <form wire:submit="save">
        @can('update', $workload)
            <x-unsaved-bar action="save" targets="routes" />
        @endcan
        <x-application.settings-section id="kubernetes-application-domains" title="Domains" helper="The next deployment serves them. A path prefix is optional.">
            @can('update', $workload)
                <x-slot:actions>
                    <x-modal-input title="Add domain" :closeOutside="false" :wireIgnore="false">
                        <x-slot:content>
                            <button type="button" class="button button-highlighted"><x-reicon name="plus" class="size-3.5" />Add domain</button>
                        </x-slot:content>
                        <div class="application-settings-form flex flex-col gap-4">
                            <x-forms.listbox id="new.scheme" label="Protocol" :options="[['value' => 'https', 'label' => 'https'], ['value' => 'http', 'label' => 'http']]" portal />
                            <x-forms.input id="new.host" label="Host" placeholder="app.example.com" />
                            <x-forms.input id="new.path" label="Path" placeholder="/" />
                            <x-forms.input id="new.port" type="number" label="Port" helper="Empty uses the first port of the container." />
                            <x-forms.checkbox id="new.noindex" label="Keep out of search engines" />
                            <div class="flex justify-end pt-2"><x-forms.button wire:click="add" isHighlighted>Save</x-forms.button></div>
                        </div>
                    </x-modal-input>
                </x-slot:actions>
            @endcan
            @forelse ($routes as $index => $route)
                <div wire:key="route-{{ md5(($workload->domain_routes[$index]['host'] ?? '').'|'.($workload->domain_routes[$index]['path'] ?? '')) }}" class="flex flex-wrap items-end gap-3">
                    <div class="w-24"><x-forms.listbox id="routes.{{ $index }}.scheme" label="Protocol" :disabled="! auth()->user()->can('update', $workload)" :options="[['value' => 'https', 'label' => 'https'], ['value' => 'http', 'label' => 'http']]" /></div>
                    <div class="min-w-48 flex-1"><x-forms.input id="routes.{{ $index }}.host" label="Host" canGate="update" :canResource="$workload" /></div>
                    <div class="w-28"><x-forms.input id="routes.{{ $index }}.path" label="Path" canGate="update" :canResource="$workload" /></div>
                    <div class="w-24"><x-forms.input id="routes.{{ $index }}.port" type="number" label="Port" canGate="update" :canResource="$workload" /></div>
                    <x-forms.checkbox id="routes.{{ $index }}.noindex" label="Keep out of search engines" canGate="update" :canResource="$workload" />
                    @can('update', $workload)
                        @if (isset($workload->domain_routes[$index]))
                            <x-forms.button isError wire:confirm="Remove this domain?"
                                wire:click="remove({{ Js::from($workload->domain_routes[$index]['host']) }}, {{ Js::from($workload->domain_routes[$index]['path']) }})">Remove</x-forms.button>
                        @endif
                    @endcan
                </div>
            @empty
                <x-empty size="sm" title="No domains" description="Pods of the same environment can still reach the application." />
            @endforelse
        </x-application.settings-section>
    </form>
</div>
