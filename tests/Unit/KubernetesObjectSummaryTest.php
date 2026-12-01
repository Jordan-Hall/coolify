<?php

use App\Services\Kubernetes\ObjectHealth;
use App\Services\Kubernetes\ObjectSummary;

function summary(string $kind, array $status = [], array $spec = [], array $metadata = [], string $api = 'v1'): ObjectSummary
{
    return ObjectSummary::of(['apiVersion' => $api, 'kind' => $kind, 'metadata' => ['name' => 'x'] + $metadata, 'spec' => $spec, 'status' => $status]);
}

function podSummary(string $phase, array $state, bool $ready = false, array $extra = []): ObjectSummary
{
    return summary('Pod', $extra + ['phase' => $phase, 'conditions' => [['type' => 'Ready', 'status' => $ready ? 'True' : 'False']],
        'containerStatuses' => [['name' => 'main', 'ready' => $ready, 'restartCount' => 4, 'state' => $state]]], ['containers' => [['name' => 'main', 'image' => 'web']]]);
}

it('tells how a pod is', function (ObjectSummary $summary, ObjectHealth $health, ?string $reason = null) {
    expect($summary->health)->toBe($health)->and($summary->status['reason'] ?? null)->toBe($reason);
})->with([
    'ready' => [fn () => podSummary('Running', ['running' => []], true), ObjectHealth::Healthy],
    'not ready' => [fn () => podSummary('Running', ['running' => []]), ObjectHealth::Degraded],
    'starts' => [fn () => podSummary('Pending', ['waiting' => ['reason' => 'ContainerCreating']]), ObjectHealth::Progressing],
    'crashes' => [fn () => podSummary('Running', ['waiting' => ['reason' => 'CrashLoopBackOff']]), ObjectHealth::Failed, 'CrashLoopBackOff'],
    'has no image' => [fn () => podSummary('Pending', ['waiting' => ['reason' => 'ImagePullBackOff']]), ObjectHealth::Failed, 'ImagePullBackOff'],
    'ended badly' => [fn () => podSummary('Running', ['terminated' => ['reason' => 'OOMKilled', 'exitCode' => 137]]), ObjectHealth::Failed, 'OOMKilled'],
    'is complete' => [fn () => podSummary('Succeeded', ['terminated' => ['reason' => 'Completed', 'exitCode' => 0]]), ObjectHealth::Completed],
    'was evicted' => [fn () => summary('Pod', ['phase' => 'Failed', 'reason' => 'Evicted']), ObjectHealth::Failed, 'Evicted'],
    'has no place' => [fn () => summary('Pod', ['phase' => 'Pending', 'conditions' => [['type' => 'PodScheduled', 'status' => 'False', 'reason' => 'Unschedulable', 'message' => 'no nodes']]]), ObjectHealth::Degraded, 'Unschedulable'],
    'lost its node' => [fn () => podSummary('Running', ['running' => []], false, ['reason' => 'NodeLost']), ObjectHealth::Unknown, 'NodeLost'],
    'is unknown' => [fn () => summary('Pod'), ObjectHealth::Unknown],
    'ends' => [fn () => summary('Pod', ['phase' => 'Running'], [], ['deletionTimestamp' => '2026-12-01T00:00:00Z']), ObjectHealth::Progressing, 'Terminating'],
]);

it('lists every container of a pod, and counts those that stay', function () {
    $summary = summary('Pod', ['phase' => 'Running', 'conditions' => [['type' => 'Ready', 'status' => 'True']],
        'initContainerStatuses' => [['name' => 'init', 'ready' => true, 'restartCount' => 1, 'state' => ['terminated' => ['exitCode' => 0, 'reason' => 'Completed']]], ['name' => 'proxy', 'ready' => true, 'restartCount' => 2, 'state' => ['running' => []]]],
        'containerStatuses' => [['name' => 'main', 'ready' => true, 'restartCount' => 4, 'state' => ['running' => []]]],
        'ephemeralContainerStatuses' => [['name' => 'debug', 'state' => ['terminated' => ['exitCode' => 1, 'reason' => 'Error']]]],
    ], ['initContainers' => [['name' => 'init'], ['name' => 'proxy', 'restartPolicy' => 'Always']], 'containers' => [['name' => 'main', 'resources' => ['limits' => ['memory' => '1Gi']]]], 'ephemeralContainers' => [['name' => 'debug']]]);

    expect($summary->health)->toBe(ObjectHealth::Healthy)
        ->and(array_column($summary->status['containers'], 'type', 'name'))->toBe(['init' => 'init', 'proxy' => 'sidecar', 'main' => 'main', 'debug' => 'debug'])
        ->and($summary->status)->toMatchArray(['ready' => 2, 'wanted' => 2, 'restarts' => 7])
        ->and($summary->status['containers'][2]['limits'])->toBe(['memory' => '1Gi']);
});

it('tells how other things are', function (ObjectSummary $summary, ObjectHealth $health) {
    expect($summary->health)->toBe($health);
})->with([
    'deployment ready' => [fn () => summary('Deployment', ['replicas' => 2, 'updatedReplicas' => 2, 'readyReplicas' => 2, 'observedGeneration' => 3], ['replicas' => 2], ['generation' => 3], 'apps/v1'), ObjectHealth::Healthy],
    'deployment not seen yet' => [fn () => summary('Deployment', ['replicas' => 2, 'updatedReplicas' => 2, 'readyReplicas' => 2, 'observedGeneration' => 2], ['replicas' => 2], ['generation' => 3], 'apps/v1'), ObjectHealth::Progressing],
    'deployment updates' => [fn () => summary('Deployment', ['replicas' => 3, 'updatedReplicas' => 2, 'readyReplicas' => 3], ['replicas' => 2], [], 'apps/v1'), ObjectHealth::Progressing],
    'deployment lacks one' => [fn () => summary('Deployment', ['replicas' => 2, 'updatedReplicas' => 2, 'readyReplicas' => 1], ['replicas' => 2], [], 'apps/v1'), ObjectHealth::Degraded],
    'deployment too late' => [fn () => summary('Deployment', ['conditions' => [['type' => 'Progressing', 'status' => 'False', 'reason' => 'ProgressDeadlineExceeded']]], ['replicas' => 2], [], 'apps/v1'), ObjectHealth::Failed],
    'deployment off' => [fn () => summary('Deployment', [], ['replicas' => 0], [], 'apps/v1'), ObjectHealth::Stopped],
    'stateful set ready' => [fn () => summary('StatefulSet', ['readyReplicas' => 3, 'currentRevision' => 'a', 'updateRevision' => 'a'], ['replicas' => 3], [], 'apps/v1'), ObjectHealth::Healthy],
    'stateful set updates' => [fn () => summary('StatefulSet', ['readyReplicas' => 3, 'updatedReplicas' => 1, 'currentRevision' => 'a', 'updateRevision' => 'b'], ['replicas' => 3], [], 'apps/v1'), ObjectHealth::Progressing],
    'stateful set updates up to a partition' => [fn () => summary('StatefulSet', ['readyReplicas' => 3, 'updatedReplicas' => 1, 'currentRevision' => 'a', 'updateRevision' => 'b'], ['replicas' => 3, 'updateStrategy' => ['rollingUpdate' => ['partition' => 2]]], [], 'apps/v1'), ObjectHealth::Healthy],
    'stateful set that people update' => [fn () => summary('StatefulSet', ['readyReplicas' => 3, 'currentRevision' => 'a', 'updateRevision' => 'b'], ['replicas' => 3, 'updateStrategy' => ['type' => 'OnDelete']], [], 'apps/v1'), ObjectHealth::Healthy],
    'daemon set ready' => [fn () => summary('DaemonSet', ['desiredNumberScheduled' => 3, 'updatedNumberScheduled' => 3, 'numberReady' => 3], [], [], 'apps/v1'), ObjectHealth::Healthy],
    'daemon set lacks one' => [fn () => summary('DaemonSet', ['desiredNumberScheduled' => 3, 'updatedNumberScheduled' => 3, 'numberReady' => 2], [], [], 'apps/v1'), ObjectHealth::Degraded],
    'old replica set' => [fn () => summary('ReplicaSet', [], ['replicas' => 0], [], 'apps/v1'), ObjectHealth::Stopped],
    'job done' => [fn () => summary('Job', ['succeeded' => 1, 'conditions' => [['type' => 'Complete', 'status' => 'True']]], [], [], 'batch/v1'), ObjectHealth::Completed],
    'job failed' => [fn () => summary('Job', ['conditions' => [['type' => 'Failed', 'status' => 'True', 'reason' => 'BackoffLimitExceeded']]], [], [], 'batch/v1'), ObjectHealth::Failed],
    'job runs' => [fn () => summary('Job', ['active' => 1], [], [], 'batch/v1'), ObjectHealth::Progressing],
    'cron job off' => [fn () => summary('CronJob', [], ['suspend' => true, 'schedule' => '* * * * *'], [], 'batch/v1'), ObjectHealth::Stopped],
    'node ready' => [fn () => summary('Node', ['conditions' => [['type' => 'Ready', 'status' => 'True']]]), ObjectHealth::Healthy],
    'node that does not answer' => [fn () => summary('Node', ['conditions' => [['type' => 'Ready', 'status' => 'Unknown']]]), ObjectHealth::Unknown],
    'node with a full disk' => [fn () => summary('Node', ['conditions' => [['type' => 'Ready', 'status' => 'True'], ['type' => 'DiskPressure', 'status' => 'True']]]), ObjectHealth::Degraded],
    'volume claim waits' => [fn () => summary('PersistentVolumeClaim', ['phase' => 'Pending']), ObjectHealth::Progressing],
    'volume lost' => [fn () => summary('PersistentVolumeClaim', ['phase' => 'Lost']), ObjectHealth::Failed],
    'a kind of an extension' => [fn () => summary('Certificate', ['conditions' => [['type' => 'Ready', 'status' => 'False', 'reason' => 'Expired']]], [], [], 'cert-manager.io/v1'), ObjectHealth::Degraded],
    'a kind of an extension named like one of Kubernetes' => [fn () => summary('Service', ['conditions' => [['type' => 'Ready', 'status' => 'True']]], [], [], 'serving.knative.dev/v1'), ObjectHealth::Healthy],
    'conditions that are no list of conditions' => [fn () => summary('Thing', ['conditions' => ['Ready']], [], [], 'example.test/v1'), ObjectHealth::Unknown],
]);

it('describes a node', function () {
    $status = summary('Node', ['conditions' => [['type' => 'Ready', 'status' => 'True']], 'addresses' => [['type' => 'InternalIP', 'address' => '10.0.0.1']], 'nodeInfo' => ['kubeletVersion' => 'v1.37.2']],
        ['unschedulable' => true, 'taints' => [['key' => 'a', 'effect' => 'NoSchedule'], ['key' => 'b', 'value' => 'c', 'effect' => 'NoExecute']]], ['labels' => ['node-role.kubernetes.io/control-plane' => 'true', 'node-role.kubernetes.io/etcd' => 'true']])->status;
    expect($status)->toMatchArray(['roles' => ['control-plane', 'etcd'], 'cordoned' => true, 'ip' => '10.0.0.1', 'version' => 'v1.37.2', 'taints' => ['a:NoSchedule', 'b=c:NoExecute']]);
});
