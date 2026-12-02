<x-application.settings-section id="kubernetes-application-zero-downtime" title="Zero-downtime deployments" flush>
    <x-slot:badges>
        <span><x-status-badge :label="$verdict->isReady() ? 'Ready' : 'At risk'" :type="$verdict->isReady() ? 'success' : 'warning'" /></span>
    </x-slot:badges>
    <div class="data-table w-full">
        @foreach ($verdict->checks as $check)
            <div wire:key="check-{{ $check['title'] }}" class="data-table-row grid-cols-[1.5rem_minmax(0,12rem)_minmax(0,1fr)] py-2!">
                <x-reicon :name="$check['isGood'] ? 'check' : 'shield-alert'" @class(['size-4', 'text-success' => $check['isGood'], 'text-warning' => ! $check['isGood']]) />
                <span class="text-[13px] text-black dark:text-fg">{{ $check['title'] }}</span>
                <span class="text-[13px] text-neutral-500 dark:text-fg-dim">{{ $check['text'] }}</span>
            </div>
        @endforeach
    </div>
</x-application.settings-section>
