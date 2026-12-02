<?php

namespace App\Services\Kubernetes\Edit;

use App\Services\Kubernetes\Data\Manifest;
use stdClass;

/** What a change may not be, because the cluster does not know for which team Coolify makes it. */
final class EditRules
{
    /** The cluster, Coolify or another tool decides with these what an object is, and may delete it. */
    public const string LABELS = '~^(kubernetes\.io/|coolify\.io/|pod-security\.kubernetes\.io/|app\.kubernetes\.io/(managed-by|instance)$|argocd\.argoproj\.io/|(kustomize|helm)\.toolkit\.fluxcd\.io/|olm\.)~';

    public const string ANNOTATIONS = '~^(meta\.helm\.sh/|objectset\.rio\.cattle\.io/|kubernetes\.io/(config\.|service-account|limit-ranger)|argocd\.argoproj\.io/(tracking-id|installation-id)|coolify\.io/|openshift\.io/)~';

    /** What a team may edit in a namespace that it only got from another team. */
    private const array KINDS_OF_GUESTS = [
        'apps/v1' => ['Deployment', 'StatefulSet', 'DaemonSet', 'ReplicaSet'], 'batch/v1' => ['Job', 'CronJob'], 'v1' => ['Pod', 'ConfigMap', 'Secret'],
        'autoscaling/v2' => ['HorizontalPodAutoscaler'], 'policy/v1' => ['PodDisruptionBudget'],
    ];

    /** Can a team that does not own the cluster edit this at all? */
    public static function guestMayEdit(Manifest $manifest): bool
    {
        return in_array($manifest->object->kind, self::KINDS_OF_GUESTS[$manifest->object->apiVersion] ?? [], true)
            && ! ($manifest->object->kind === 'Secret' && ($manifest->object->type ?? null) === 'kubernetes.io/service-account-token');
    }

    /** @return list<string> Why nobody may make this change. */
    public static function forbidden(Manifest $before, Manifest $after): array
    {
        $why = [];
        foreach (['labels' => [self::LABELS, 'label'], 'annotations' => [self::ANNOTATIONS, 'annotation']] as $field => [$pattern, $word]) {
            [$old, $new] = [(array) ($before->object->metadata->$field ?? new stdClass), (array) ($after->object->metadata->$field ?? new stdClass)];
            foreach (array_keys($old + $new) as $key) {
                if (preg_match($pattern, (string) $key) && ($old[$key] ?? null) !== ($new[$key] ?? null)) {
                    $why[] = "The $word $key cannot be changed: a tool decides with it who owns the object.";
                }
            }
        }
        if (! Change::same($before->object->metadata->ownerReferences ?? null, $after->object->metadata->ownerReferences ?? null)) {
            $why[] = 'The owners of an object cannot be changed.';
        }

        return $why;
    }

    /** @return list<string> What the change lets the pods reach that they did not before. */
    public static function reaches(Manifest $before, Manifest $after): array
    {
        $added = PodSecurity::added(PodTemplate::spec($before), PodTemplate::spec($after));
        $path = PodTemplate::path($after);
        if ($path !== null && $path !== []) {
            foreach (['labels' => self::LABELS, 'annotations' => '~apparmor|seccomp|coolify\.io/~'] as $field => $pattern) {
                [$old, $new] = [(array) $before->get([...$path, 'metadata', $field]), (array) $after->get([...$path, 'metadata', $field])];
                foreach (array_keys($old + $new) as $key) {
                    if (preg_match($pattern, (string) $key) && ($old[$key] ?? null) !== ($new[$key] ?? null)) {
                        $added[] = "Its pods get another $key.";
                    }
                }
            }
        }
        foreach ($after->get(['spec', 'volumeClaimTemplates']) ?? [] as $index => $claim) {
            if (! Change::same($before->get(['spec', 'volumeClaimTemplates', $index]), $claim)) {
                $added[] = 'It asks for other volumes.';
            }
        }

        return $added;
    }
}
