<div class="w-full">
    <x-slot:title>Adopt {{ str($object->name)->limit(24) }} | {{ $object->kind }} | Coolify</x-slot>
    <header class="mb-5">
        <x-back-link :href="$object->link($cluster)">{{ $object->name }}</x-back-link>
        <div class="flex flex-wrap items-center gap-2">
            <h1 class="text-[24px]! leading-7! font-semibold! tracking-tight!">Adopt {{ $object->name }}</h1>
            <x-status-badge :status="$object->statusLabel()" :type="$object->health->badge()" />
        </div>
    </header>
    <div class="application-settings-form flex flex-col gap-6">
        @if ($problem)
            <x-callout type="warning" title="This cannot be adopted">{{ $problem }}</x-callout>
        @endif
        @if ($plan)
            <x-callout type="info" title="No pod restarts">Coolify takes over only what you choose here, with the values that it has now. Everything else stays as it is, and you can release it again.</x-callout>
            <form class="flex flex-col gap-6" wire:submit="adopt">
                <x-application.settings-section title="Ownership">
                    @if (count($plan->containers) > 1)
                        <label class="flex flex-col gap-1 text-[13px]">
                            <span class="font-medium text-black dark:text-fg">Container</span>
                            <select class="select" wire:model.live="container">
                                @foreach ($plan->containers as $one)
                                    <option value="{{ $one }}">{{ $one }}</option>
                                @endforeach
                            </select>
                        </label>
                    @endif
                    @foreach (['image' => 'Image', 'replicas' => 'Replicas', 'resources' => 'CPU and memory', 'env' => 'Environment variables'] as $field => $label)
                        @if ($row = $plan->fields[$field] ?? null)
                            <label wire:key="adopt-{{ $plan->container }}-{{ $field }}" class="flex items-start gap-3 text-[13px]">
                                <input type="checkbox" class="mt-0.5" value="{{ $field }}" wire:model.live="fields" @disabled($row['refusal'] !== null)>
                                <span class="flex min-w-0 flex-col">
                                    <span class="font-medium text-black dark:text-fg">{{ $label }}</span>
                                    <span class="break-all text-neutral-500 dark:text-fg-dim">{{ $row['value'] }}</span>
                                    @if ($row['managers'] !== [])
                                        <span class="text-neutral-500 dark:text-fg-dim">Written by {{ implode(', ', $row['managers']) }}</span>
                                    @endif
                                    @if ($row['refusal'] !== null)
                                        <span class="text-warning">{{ $row['refusal'] }}</span>
                                    @endif
                                </span>
                            </label>
                        @endif
                    @endforeach
                    @if ($plan->skipped !== [])
                        <p class="text-[13px] text-neutral-500 dark:text-fg-dim">These variables come from elsewhere and stay as they are: {{ implode(', ', $plan->skipped) }}</p>
                    @endif
                    @error('fields')
                        <p class="text-[13px] text-error">{{ $message }}</p>
                    @enderror
                </x-application.settings-section>
                <x-application.settings-section title="Application">
                    @if ($environments->isEmpty())
                        <x-callout type="warning" title="No environment">There is no environment where you may add applications.</x-callout>
                    @else
                        <div class="grid gap-4 sm:grid-cols-2">
                            <x-forms.input id="name" label="Name" required />
                            <label class="flex flex-col gap-1 text-[13px]">
                                <span class="font-medium text-black dark:text-fg">Environment</span>
                                <select class="select" wire:model="environment" required>
                                <option value="">Choose an environment</option>
                                @foreach ($environments as $one)
                                    <option value="{{ $one->uuid }}">{{ $one->project->name }} / {{ $one->name }}</option>
                                @endforeach
                                </select>
                                @error('environment')
                                    <span class="text-error">{{ $message }}</span>
                                @enderror
                            </label>
                        </div>
                    @endif
                </x-application.settings-section>
                @if ($isReviewed)
                    <x-callout type="success" title="Nothing would change">The cluster checked it. What runs stays as it is, and only the labels of Coolify are added.</x-callout>
                @endif
                <div class="flex gap-2">
                    <x-forms.button type="button" wire:click="review">Review</x-forms.button>
                    @if ($isReviewed && $environments->isNotEmpty())
                        <x-forms.button type="submit" isHighlighted>Adopt</x-forms.button>
                    @endif
                </div>
            </form>
        @endif
    </div>
</div>
