@php
    $grid = 'grid-cols-[minmax(0,1fr)_minmax(0,1fr)_6rem_9rem_minmax(0,14rem)]';
    $fileGrid = 'grid-cols-[minmax(0,1fr)_6rem_minmax(0,10rem)]';
@endphp
<div class="flex flex-col gap-6">
    <x-application.settings-section id="kubernetes-application-volumes" title="Persistent storage" :flush="$volumes->isNotEmpty()"
        helper="A volume keeps its data when a pod is replaced.<br><br><span class='font-bold dark:text-warning'>With a volume that only one server can write, a deployment stops the old pod before the new one starts.</span>">
        @can('update', $workload)
            <x-slot:actions>
                <x-modal-input title="Add volume" :closeOutside="false" :wireIgnore="false">
                    <x-slot:content>
                        <button type="button" class="button button-highlighted"><x-reicon name="plus" class="size-3.5" />Add volume</button>
                    </x-slot:content>
                    <form wire:submit="addVolume" class="application-settings-form flex flex-col gap-4">
                        <x-forms.input id="newVolume.name" label="Name" placeholder="data" required />
                        <x-forms.input id="newVolume.mount_path" label="Mount path" placeholder="/data" required />
                        <x-forms.input id="newVolume.size" label="Size" placeholder="1Gi" />
                        <x-forms.input id="newVolume.storage_class" label="Storage class" helper="Empty uses the class that the cluster has for this." />
                        <x-forms.input id="newVolume.claim" label="Existing claim" helper="A PersistentVolumeClaim of the namespace that Coolify did not make. Coolify never deletes it." />
                        <x-forms.checkbox id="newVolume.is_shared" label="Several servers write it" />
                        <x-forms.checkbox id="newVolume.is_read_only" label="Read only" />
                        <div class="flex justify-end pt-2"><x-forms.button type="submit" isHighlighted>Save</x-forms.button></div>
                    </form>
                </x-modal-input>
            </x-slot:actions>
        @endcan
        @if ($volumes->isEmpty())
            <x-empty size="sm" title="No volumes" description="What the pods write is lost when they are replaced." />
        @else
            <div class="data-table-header {{ $grid }}"><span>Name</span><span>Mount path</span><span>Size</span><span>Kind</span><span class="text-right">Actions</span></div>
            <div class="data-table w-full">
                @foreach ($volumes as $one)
                    <div wire:key="volume-{{ $one->id }}" class="data-table-row {{ $grid }} py-2!">
                        <span class="truncate text-[13px]">{{ $one->name }}</span>
                        <span class="truncate font-mono text-[12px]">{{ $one->mount_path }}</span>
                        <span class="text-[13px]">{{ $one->size }}</span>
                        <span class="text-[13px]">{{ $one->detached_at !== null ? 'Detached' : ($one->is_shared ? 'Shared' : 'One server').($one->is_read_only ? ', read only' : '') }}</span>
                        <span class="flex flex-wrap justify-end gap-2">
                            @can('update', $workload)
                                <x-forms.button wire:click="editVolume({{ $one->id }})">Edit</x-forms.button>
                                <x-forms.button wire:click="{{ $one->detached_at === null ? 'detachVolume' : 'attachVolume' }}({{ $one->id }})">{{ $one->detached_at === null ? 'Detach' : 'Attach' }}</x-forms.button>
                            @endcan
                            @can('delete', $workload)
                                <x-forms.button isError wire:click="deleteVolume({{ $one->id }})"
                                    wire:confirm="{{ $one->claim === null ? 'Delete the volume and all its data? This cannot be undone.' : 'Remove the volume from this application? Its claim and data stay.' }}">Delete</x-forms.button>
                            @endcan
                        </span>
                        @if ($volumeId === $one->id)
                            <form wire:submit="saveVolume" class="col-span-full flex flex-wrap items-end gap-3 pt-2">
                                <x-forms.input id="volume.mount_path" label="Mount path" required />
                                @if ($one->claim === null)
                                    <x-forms.input id="volume.size" label="Size" required helper="Storage can only grow." />
                                @endif
                                <x-forms.checkbox id="volume.is_read_only" label="Read only" />
                                <x-forms.button type="submit" isHighlighted>Save</x-forms.button>
                                <x-forms.button wire:click="close">Cancel</x-forms.button>
                            </form>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
    </x-application.settings-section>

    <x-application.settings-section id="kubernetes-application-files" title="Files" :flush="$files->isNotEmpty()"
        helper="Every pod gets these files. A directory is the files in it. Coolify keeps their content encrypted, and the cluster as a secret.">
        @can('update', $workload)
            <x-slot:actions>
                <x-modal-input title="Add file" :closeOutside="false" :wireIgnore="false">
                    <x-slot:content>
                        <button type="button" class="button button-highlighted"><x-reicon name="plus" class="size-3.5" />Add file</button>
                    </x-slot:content>
                    <form wire:submit="addFile" class="application-settings-form flex flex-col gap-4">
                        <x-forms.input id="newFile.mount_path" label="Path" placeholder="/etc/app.conf" required />
                        <x-forms.input id="newFile.mode" label="Mode" placeholder="0444" />
                        <x-forms.textarea id="newFile.content" label="Content" rows="8" monospace />
                        <div class="flex justify-end pt-2"><x-forms.button type="submit" isHighlighted>Save</x-forms.button></div>
                    </form>
                </x-modal-input>
            </x-slot:actions>
        @endcan
        @if ($files->isEmpty())
            <x-empty size="sm" title="No files" description="Add a configuration file that the pods mount." />
        @else
            <div class="data-table-header {{ $fileGrid }}"><span>Path</span><span>Mode</span><span class="text-right">Actions</span></div>
            <div class="data-table w-full">
                @foreach ($files as $one)
                    <div wire:key="file-{{ $one->id }}" class="data-table-row {{ $fileGrid }} py-2!">
                        <span class="truncate font-mono text-[12px]">{{ $one->mount_path }}</span>
                        <span class="font-mono text-[12px]">{{ sprintf('%04o', $one->mode) }}</span>
                        <span class="flex justify-end gap-2">
                            @can('update', $workload)
                                <x-forms.button wire:click="editFile({{ $one->id }})">Edit</x-forms.button>
                                <x-forms.button isError wire:click="deleteFile({{ $one->id }})" wire:confirm="Delete this file?">Delete</x-forms.button>
                            @endcan
                        </span>
                        @if ($fileId === $one->id)
                            <form wire:submit="saveFile" class="col-span-full flex flex-col gap-3 pt-2">
                                <x-forms.input id="file.mount_path" label="Path" required />
                                <x-forms.input id="file.mode" label="Mode" />
                                @if ($seesContent)
                                    <x-forms.textarea id="file.content" label="Content" rows="8" monospace />
                                @endif
                                <div class="flex gap-2"><x-forms.button type="submit" isHighlighted>Save</x-forms.button><x-forms.button wire:click="close">Cancel</x-forms.button></div>
                            </form>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
    </x-application.settings-section>
</div>
