@php $isOn = $workload->is_maintenance_enabled; @endphp
<form wire:submit="saveMaintenancePage">
    <x-application.settings-section id="maintenance-section" title="Maintenance mode"
        helper="Show a maintenance page with a 503 status on all domains of this application. The pods run on, and the change applies without a deployment.">
        <x-slot:badges>
            <span><x-status-badge :label="$isOn ? 'On' : 'Off'" :type="$isOn ? 'success' : 'neutral'" /></span>
        </x-slot:badges>
        @if (auth()->user()->can('update', $workload) && auth()->user()->can('deploy', $workload))
            <x-slot:actions>
                <x-modal-confirmation wire:key="maintenance-toggle-{{ $isOn ? 'on' : 'off' }}" :ignoreWire="false" submitAction="toggleMaintenance"
                    :confirmWithText="false" :confirmWithPassword="false" :isErrorButton="! $isOn"
                    :title="$isOn ? 'Disable maintenance mode?' : 'Enable maintenance mode?'"
                    :buttonTitle="$isOn ? 'Disable maintenance' : 'Enable maintenance'"
                    :step2ButtonText="$isOn ? 'Disable maintenance' : 'Enable maintenance'"
                    :warningMessage="$isOn ? 'Visitors can reach this application again right away.' : 'Visitors cannot reach this application until you disable maintenance mode.'"
                    :actions="$isOn ? ['All domains of this application serve it again.'] : ['All domains of this application serve the maintenance page.']" />
            </x-slot:actions>
        @endif
        @if ($this->canViewSensitive())
            @can('update', $workload)
                <x-unsaved-bar action="saveMaintenancePage" targets="maintenancePage" />
            @endcan
            <x-forms.textarea id="maintenancePage" label="HTML of the page" rows="10" monospace helper="Empty shows the page of Coolify."
                :disabled="! auth()->user()->can('update', $workload)" />
        @else
            <p class="text-[13px] text-neutral-500 dark:text-fg-dim">Only admins see the HTML of the page.</p>
        @endif
    </x-application.settings-section>
</form>
