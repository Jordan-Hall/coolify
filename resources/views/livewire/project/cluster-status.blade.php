@php
    $title = match (true) {
        $resource instanceof \App\Models\NodeStack, $resource instanceof \App\Models\KubernetesStack => 'Stack status',
        $resource instanceof \App\Models\KubernetesDatabase => 'Database status',
        default => 'Application status',
    };
@endphp
<div wire:poll.10000ms class="flex items-center gap-1">
    <x-status-summary :status="$status" :title="$title" />
</div>
