<div class="flex flex-col gap-6">
    <x-application.settings-section id="kubernetes-preview-settings" title="Preview Deployments"
        helper="Deploy pull requests into isolated Kubernetes namespaces with ResourceQuota, LimitRange and automatic expiry.">
        <x-slot:actions>
            @if ($canUpdate)
                <x-forms.button type="button" wire:click="savePreviewSettings">Save</x-forms.button>
            @endif
        </x-slot:actions>
        <div class="flex flex-col gap-4">
            <x-forms.checkbox id="isPreviewDeploymentsEnabled" label="Enable preview deployments" :disabled="! $canUpdate" />
            <x-forms.checkbox id="isPrDeploymentsPublicEnabled" label="Allow previews for pull requests from forks (untrusted network, no production variables)" :disabled="! $canUpdate" />
            <x-forms.checkbox id="useProductionValuesInPreviews" label="Use production environment variables in same-repository previews" :disabled="! $canUpdate" />
            <div class="max-w-xs">
                <x-forms.input id="previewTtlHours" type="number" label="Preview expiry (hours)" helper="Empty disables automatic expiry." :disabled="! $canUpdate" />
            </div>
        </div>
    </x-application.settings-section>

    <x-application.settings-section id="kubernetes-preview-url-template" title="Preview URL Template"
        helper="Applied to each domain of the parent application when a new preview is created.">
        <x-slot:actions>
            @if ($canUpdate)
                <x-forms.button type="button" wire:click="resetUrlTemplate">Reset</x-forms.button>
                <x-forms.button type="button" wire:click="saveUrlTemplate">Save</x-forms.button>
            @endif
        </x-slot:actions>
        <x-forms.input id="previewUrlTemplate" label="Template" helper="Must include &#123;&#123;domain&#125;&#125; and &#123;&#123;pr_id&#125;&#125; or &#123;&#123;random&#125;&#125;." :disabled="! $canUpdate" />
    </x-application.settings-section>

    @if ($workload->is_preview_deployments_enabled && $canUpdate)
        <x-application.settings-section id="kubernetes-preview-manual" title="Deploy a Pull Request">
            <x-slot:actions>
                @if ($workload->github_app_id !== null)
                    <x-forms.button type="button" wire:click="loadPullRequests">Load open pull requests</x-forms.button>
                @endif
            </x-slot:actions>
            @if ($domainError)
                <x-callout type="warning" title="Preview domain">{{ $domainError }}</x-callout>
            @endif
            <form wire:submit="deployPullRequest" class="flex items-end gap-3">
                <div class="max-w-xs flex-1">
                    <x-forms.input id="pullRequestNumber" type="number" label="Pull request number" placeholder="42" />
                </div>
                <x-forms.button type="submit" isHighlighted>Deploy</x-forms.button>
            </form>
            @if ($pullRequests !== [])
                <div class="mt-4 flex flex-col gap-2">
                    @foreach ($pullRequests as $pr)
                        <div wire:key="open-pr-{{ $pr['number'] }}" class="flex items-center justify-between gap-2 rounded border border-neutral-200 px-3 py-2 text-sm dark:border-white/[0.08]">
                            <div>
                                <span class="font-medium">#{{ $pr['number'] }}</span> {{ $pr['title'] }}
                                @if ($pr['from_fork'])
                                    <span class="ml-1 text-xs text-amber-500">(fork)</span>
                                @endif
                            </div>
                            <x-forms.button type="button" wire:click="deployLoadedPullRequest({{ $pr['number'] }})">Deploy</x-forms.button>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-application.settings-section>
    @endif

    <x-application.settings-section id="kubernetes-preview-list" title="Active Previews">
        @if ($previews->isEmpty())
            <p class="text-sm text-neutral-500 dark:text-fg-dim">No previews deployed yet.</p>
        @else
            <div class="flex flex-col gap-4">
                @foreach ($previews as $preview)
                    <div wire:key="preview-{{ $preview->uuid }}" class="flex flex-col gap-3 rounded border border-neutral-200 p-4 dark:border-white/[0.08]">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="flex items-center gap-2">
                                <span class="font-medium">PR #{{ $preview->pull_request_id }}</span>
                                <x-status-summary :status="$preview->status()" />
                                <span class="text-xs text-neutral-500 dark:text-fg-dim">Namespace: {{ $preview->namespace }}</span>
                                @if ($preview->preview_expires_at)
                                    <span class="text-xs text-neutral-500 dark:text-fg-dim">Expires {{ $preview->preview_expires_at->diffForHumans() }}</span>
                                @endif
                            </div>
                            <div class="flex items-center gap-2">
                                @if ($canDeploy)
                                    <x-forms.button type="button" wire:click="redeploy('{{ $preview->uuid }}')">Redeploy</x-forms.button>
                                    <x-forms.button type="button" wire:click="stop('{{ $preview->uuid }}')">Stop</x-forms.button>
                                @endif
                                @if ($canDelete)
                                    <x-forms.button type="button" isError wire:click="delete('{{ $preview->uuid }}')">Delete</x-forms.button>
                                @endif
                            </div>
                        </div>
                        <div class="flex items-end gap-2">
                            <div class="flex-1">
                                <x-forms.input id="previewDomains.{{ $preview->uuid }}" label="Domains" :disabled="! $canUpdate" />
                            </div>
                            @if ($canUpdate)
                                <x-forms.button type="button" wire:click="saveDomains('{{ $preview->uuid }}')">Save domains</x-forms.button>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </x-application.settings-section>
</div>
