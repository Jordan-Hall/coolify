@php([$status, $statusType] = $cluster->statusBadge())
<div class="w-full">
    <x-slot:title>{{ str($cluster->name)->limit(24) }} | Cluster | Coolify</x-slot>
    <header class="mb-5">
        <x-back-link :href="route('server.index')">Servers & Clusters</x-back-link>
        <div class="flex flex-wrap items-center gap-2">
            <h1 class="text-[24px]! leading-7! font-semibold! tracking-tight!">{{ $cluster->name }}</h1>
            <span wire:poll.30s="$refresh"><x-status-badge :status="$status" :type="$statusType" /></span>
        </div>
    </header>

    <div class="application-settings-form flex flex-col gap-6">
        @if ($cluster->is_connected === false)
            <x-callout type="warning" title="Coolify cannot reach the cluster">
                {{ $cluster->last_error }} What runs in the cluster is not affected.
            </x-callout>
        @endif
        <x-application.settings-section title="Cluster">
            <x-slot:actions>
                <x-forms.button type="button" wire:click="sync">Sync</x-forms.button>
                <x-forms.button type="button" wire:click="refreshStatus">Check now</x-forms.button>
                @can('update', $cluster)
                    <a class="button" href="{{ route('kubernetes-cluster.access', ['cluster_uuid' => $cluster->uuid]) }}" {{ wireNavigate() }}>Access</a>
                @endcan
                <a class="button" href="{{ route('kubernetes-cluster.pods', ['cluster_uuid' => $cluster->uuid]) }}" {{ wireNavigate() }}>All pods</a>
            </x-slot:actions>
            <dl class="grid gap-4 text-[13px] sm:grid-cols-2 lg:grid-cols-4">
                @foreach (['Kubernetes' => $cluster->version, 'Platform' => $cluster->platform, 'API endpoint' => $cluster->endpoint, 'Last seen' => $cluster->last_seen_at?->diffForHumans(),
                    'Servers ready' => $nodes->isEmpty() ? null : $nodes->where('health', App\Services\Kubernetes\ObjectHealth::Healthy)->count().' / '.$nodes->count(),
                    'Pods running' => $cluster->inventory_at ? $runningPods.' / '.$podCount : null,
                    'Pods with a problem' => $cluster->inventory_at ? $badPods : null,
                    'Inventory' => $cluster->inventory_at?->diffForHumans()] as $label => $value)
                    <div class="min-w-0">
                        <dt class="text-neutral-500 dark:text-fg-dim">{{ $label }}</dt>
                        <dd class="truncate text-black dark:text-fg">{{ $value ?? 'Unknown' }}</dd>
                    </div>
                @endforeach
            </dl>
        </x-application.settings-section>

        @if ($nodes->isNotEmpty())
            <x-application.settings-section title="Servers" flush>
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[640px] text-left text-[13px]">
                        <thead class="text-[11px] text-neutral-500 dark:text-fg-dim">
                            <tr>
                                @foreach (['Server', 'Roles', 'Address', 'Version', 'Status'] as $column)
                                    <th class="px-4 py-2 font-medium">{{ $column }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($nodes as $node)
                                <tr wire:key="node-{{ $node->uid }}" class="border-t border-neutral-200 dark:border-white/[0.08]">
                                    <td class="px-4 py-2"><a class="font-medium text-black hover:underline dark:text-fg" href="{{ $node->link($cluster) }}" {{ wireNavigate() }}>{{ $node->name }}</a></td>
                                    <td class="px-4 py-2">{{ implode(', ', $node->status['roles'] ?? []) ?: 'worker' }}</td>
                                    <td class="px-4 py-2">{{ $node->status['ip'] ?? '' }}</td>
                                    <td class="px-4 py-2">{{ $node->status['version'] ?? '' }}</td>
                                    <td class="px-4 py-2">
                                        <x-status-badge :status="$node->statusLabel()" :type="$node->health->badge()" />
                                        @if ($node->status['cordoned'] ?? false)
                                            <x-status-badge status="Cordoned" type="warning" />
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-application.settings-section>
        @endif
        @if ($blind->isNotEmpty())
            <x-application.settings-section title="Lists that are not live" collapsible
                helper="Coolify keeps what it saw last. Nothing of these is shown as stopped or deleted.">
                <ul class="flex flex-col gap-1 text-[13px]">
                    @foreach ($blind as $resource)
                        <li wire:key="resource-{{ $resource->id }}"><span class="font-medium text-black dark:text-fg">{{ $resource->plural }}</span> {{ $resource->api_version }}: {{ $resource->staleness() }}</li>
                    @endforeach
                </ul>
            </x-application.settings-section>
        @endif

        @can('update', $cluster)
            <form wire:submit="save">
                <x-application.settings-section title="General">
                    <x-slot:actions><x-forms.button type="submit">Save</x-forms.button></x-slot:actions>
                    <div class="flex flex-col gap-4">
                        <x-forms.input id="name" label="Name" required />
                        <x-forms.input id="description" label="Description" />
                    </div>
                </x-application.settings-section>
            </form>
            <form wire:submit="saveSettings">
                <x-application.settings-section id="kubernetes-cluster-applications" title="Applications"
                    helper="How the applications in this cluster serve domains and keep data. Each one takes a change at its next deployment.">
                    <x-slot:actions><x-forms.button type="submit">Save</x-forms.button></x-slot:actions>
                    <div class="grid gap-4 sm:grid-cols-2">
                        @foreach ([
                            'ingress_class' => ['Ingress class', 'What serves the domains, for example traefik. Empty means no domains.'],
                            'ingress_namespace' => ['Namespace of the ingress', 'Only pods of this namespace reach the ports of applications from outside. Empty means kube-system.'],
                            'cluster_issuer' => ['Certificate issuer', 'A ClusterIssuer of cert-manager. Empty means that the ingress has its own certificates.'],
                            'storage_class' => ['Storage class', 'Empty means the default of the cluster.'],
                            'shared_storage_class' => ['Shared storage class', 'For storage that pods on several servers write at the same time.'],
                        ] as $field => [$label, $helper])
                            <div>
                                <x-forms.input id="settings.{{ $field }}" :label="$label" :helper="$helper" list="cluster-{{ $field }}" />
                                <datalist id="cluster-{{ $field }}">
                                    @foreach ($choices[$field] as $choice)
                                        <option value="{{ $choice }}"></option>
                                    @endforeach
                                </datalist>
                            </div>
                        @endforeach
                    </div>
                </x-application.settings-section>
            </form>
            <form wire:submit="saveBuildSettings">
                <x-application.settings-section id="kubernetes-cluster-builds" title="Image Builds"
                    helper="Where and how this cluster builds images from Git repositories and Dockerfiles.">
                    <x-slot:actions><x-forms.button type="submit">Save</x-forms.button></x-slot:actions>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <x-forms.input id="builds.build_namespace" label="Build namespace"
                                helper="Existing namespace where BuildKit Jobs run. Empty disables builds on this cluster." list="cluster-build_namespace" />
                            <datalist id="cluster-build_namespace">
                                @foreach ($choices['build_namespace'] ?? [] as $choice)
                                    <option value="{{ $choice }}"></option>
                                @endforeach
                            </datalist>
                        </div>
                        <x-forms.input id="builds.build_repository" label="Build image repository"
                            helper="Registry and repository where built images are pushed, such as ghcr.io/acme/apps." />
                        <x-forms.listbox id="builds.build_registry_credential_uuid" label="Registry credential"
                            helper="Credentials to push and pull built images."
                            :options="collect([['value' => '', 'label' => 'None']])->concat($credentials->map(fn ($one) => ['value' => $one->uuid, 'label' => $one->name.' ('.$one->registry.')']))->all()" />
                        <x-forms.listbox id="builds.build_cluster_uuid" label="Build cluster"
                            helper="Delegate image builds to another Kubernetes cluster of this team."
                            :options="collect([['value' => '', 'label' => 'This cluster']])->concat($buildClusters->map(fn ($one) => ['value' => $one->uuid, 'label' => $one->name]))->all()" />
                        <x-forms.input id="builds.build_cpu_limit" label="CPU limit" helper="For example 2 or 1500m." />
                        <x-forms.input id="builds.build_memory_limit" label="Memory limit" helper="For example 4Gi." />
                        <x-forms.input id="builds.build_disk_limit" label="Disk limit" helper="For example 20Gi." />
                        <x-forms.input id="builds.build_timeout" type="number" label="Build timeout (seconds)" />
                        <x-forms.input id="builds.concurrent_builds" type="number" label="Concurrent builds" />
                        <div class="flex flex-col gap-2 pt-2">
                            <x-forms.checkbox id="builds.is_build_registry_insecure" label="Allow insecure HTTP registry" />
                            <x-forms.checkbox id="builds.is_build_network_private" label="Allow builds to reach private cluster networks" />
                        </div>
                        <div class="sm:col-span-2">
                            <x-forms.textarea id="builds.build_node_selector" label="Build server labels"
                                helper="One on each line, such as role=builder" rows="2" monospace />
                        </div>
                        <div class="sm:col-span-2">
                            <x-forms.textarea id="builds.build_networks" label="Additional allowed build CIDRs"
                                helper="One CIDR per line, such as 10.20.0.0/16." rows="2" monospace />
                        </div>
                    </div>
                </x-application.settings-section>
            </form>
            <form wire:submit="saveObservabilitySettings">
                <x-application.settings-section id="kubernetes-cluster-observability" title="Observability & Image Security" collapsible
                    helper="Prometheus metrics, Grype/Syft deploy gate policy, kubelet GC thresholds, and host collectors.">
                    <x-slot:actions>
                        <x-forms.button type="button" wire:click="deployHostMetrics">Deploy Host Metrics</x-forms.button>
                        <x-forms.button type="button" wire:click="deploySecurityCollector">Deploy Security Collector</x-forms.button>
                        <x-forms.button type="submit">Save</x-forms.button>
                    </x-slot:actions>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <x-forms.input id="observability.prometheus_url" label="Prometheus URL" helper="Optional Prometheus server endpoint for cluster metrics." />
                        <div class="flex items-center pt-6">
                            <x-forms.checkbox id="observability.block_deploy" label="Block deploys when image scan exceeds policy thresholds" />
                        </div>
                        <x-forms.input id="observability.max_critical" type="number" label="Max allowed Critical CVEs" />
                        <x-forms.input id="observability.max_high" type="number" label="Max allowed High CVEs" />
                        <x-forms.input id="observability.image_gc_high_threshold_percent" type="number" label="Kubelet Image GC High Threshold (%)" />
                        <x-forms.input id="observability.image_gc_low_threshold_percent" type="number" label="Kubelet Image GC Low Threshold (%)" />
                    </div>
                </x-application.settings-section>
            </form>
            <form wire:submit="saveFailoverSettings">
                <x-application.settings-section id="kubernetes-cluster-failover" title="Failover, Layers & Cluster Servers" collapsible
                    helper="Pod disruption budgets, node eviction timeouts, cluster layers ({{ $clusterLayersCount }}), and attached SSH servers ({{ $clusterServersCount }}).">
                    <x-slot:actions>
                        <x-forms.button type="button" wire:click="reconcileLayers">Reconcile Layers</x-forms.button>
                        <x-forms.button type="submit">Save</x-forms.button>
                    </x-slot:actions>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <x-forms.checkbox id="failover.enabled" label="Enable cluster failover policy" />
                        <x-forms.checkbox id="failover.ha_control_plane" label="High-availability control plane" />
                        <x-forms.input id="failover.node_unhealthy_timeout_seconds" type="number" label="Node unhealthy timeout (seconds)" />
                        <x-forms.input id="failover.pod_eviction_timeout_seconds" type="number" label="Pod eviction timeout (seconds)" />
                        <x-forms.input id="failover.min_available_percent" type="number" label="Minimum available pods (%)" />
                    </div>
                </x-application.settings-section>
            </form>
            <form wire:submit="changeCredential">
                <x-application.settings-section title="Access" collapsible
                    helper="Another address or login for this cluster. The current one stays until the new one works.">
                    <div class="flex flex-col gap-4">
                        @include('livewire.kubernetes-cluster.partials.credential')
                        <div class="flex justify-end"><x-forms.button type="submit" isHighlighted>Change access</x-forms.button></div>
                    </div>
                </x-application.settings-section>
            </form>
        @endcan
        @can('delete', $cluster)
            <x-application.settings-section id="kubernetes-cluster-danger-section" title="Disconnect cluster">
                <x-danger-zone title="Coolify forgets this cluster">
                    <p>Nothing in the cluster changes: everything that runs there continues to run.</p>
                    <x-slot:action>
                        <x-modal-confirmation title="Disconnect this cluster?" isErrorButton buttonTitle="Disconnect cluster"
                            submitAction="disconnect" :actions="['Coolify forgets this cluster and its login.', 'Nothing in the cluster changes.']"
                            confirmationText="{{ $cluster->name }}"
                            confirmationLabel="Please confirm by entering the Cluster Name below"
                            shortConfirmationLabel="Cluster Name" />
                    </x-slot:action>
                </x-danger-zone>
            </x-application.settings-section>
        @endcan
    </div>
</div>
