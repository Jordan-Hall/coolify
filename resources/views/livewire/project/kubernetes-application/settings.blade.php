<form wire:submit="save" class="flex flex-col gap-6">
    @if ($canUpdate)
        <x-unsaved-bar action="save" targets="values" />
    @endif
    <x-application.settings-section id="kubernetes-application-{{ $card }}" :title="$title" :helper="$help">
        @error('settings')
            <x-callout type="danger" title="These settings cannot be deployed">{{ $message }}</x-callout>
        @enderror
        <div class="grid gap-4 sm:grid-cols-2">
            @foreach ($fields as $key => $field)
                @php([$kind, $label, $helper] = $field)
                <div wire:key="field-{{ $key }}" @class(['sm:col-span-2' => in_array($kind, ['lines', 'numbers', 'pairs', 'headers', 'area'], true) || in_array($key, ['name', 'description', 'image'], true)])>
                    @if ($kind === 'bool')
                        <x-forms.checkbox id="values.{{ $key }}" :label="$label" :disabled="! $canUpdate" />
                    @elseif ($kind === 'choice')
                        <x-forms.listbox id="values.{{ $key }}" :label="$label" :helper="$helper" :disabled="! $canUpdate"
                            :options="collect($field[3])->map(fn ($text, $value) => ['value' => $value, 'label' => $text])->values()->all()" />
                    @elseif ($kind === 'credential')
                        <x-forms.listbox id="values.{{ $key }}" :label="$label" :helper="$helper" :disabled="! $canUpdate"
                            :options="collect([['value' => '', 'label' => 'None']])->concat($credentials->map(fn ($one) => ['value' => $one->uuid, 'label' => $one->name.' ('.$one->registry.')']))->all()" />
                    @elseif ($kind === 'github_app')
                        <x-forms.listbox id="values.{{ $key }}" :label="$label" :helper="$helper" :disabled="! $canUpdate"
                            :options="collect([['value' => '', 'label' => 'None']])->concat($githubApps->map(fn ($one) => ['value' => $one->uuid, 'label' => $one->name]))->all()" />
                    @elseif ($kind === 'private_key')
                        <x-forms.listbox id="values.{{ $key }}" :label="$label" :helper="$helper" :disabled="! $canUpdate"
                            :options="collect([['value' => '', 'label' => 'None']])->concat($privateKeys->map(fn ($one) => ['value' => $one->uuid, 'label' => $one->name]))->all()" />
                    @elseif (in_array($kind, ['lines', 'numbers', 'pairs', 'headers', 'area'], true))
                        <x-forms.textarea id="values.{{ $key }}" :label="$label" :helper="$helper" rows="3" monospace :disabled="! $canUpdate" />
                        @if ($key === 'custom_nginx_configuration' && $canUpdate)
                            <div class="mt-2">
                                <x-forms.button type="button" wire:click="generateNginxConfiguration">Generate default Nginx configuration</x-forms.button>
                            </div>
                        @endif
                    @else
                        <x-forms.input id="values.{{ $key }}" :label="$label" :helper="$helper" :disabled="! $canUpdate"
                            :type="$kind === 'text' ? 'text' : $kind" :autocomplete="$kind === 'password' ? 'new-password' : 'off'" />
                    @endif
                </div>
            @endforeach
        </div>
    </x-application.settings-section>
</form>
