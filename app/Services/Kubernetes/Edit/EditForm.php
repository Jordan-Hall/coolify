<?php

namespace App\Services\Kubernetes\Edit;

use App\Models\KubernetesObject;
use App\Services\Kubernetes\Data\Manifest;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\OwnerResolver;
use Illuminate\Support\Str;
use stdClass;

/** The parts of an object that people edit most, as a form. Everything else is in the YAML. */
final class EditForm
{
    private const int MOST_FIELDS = 80;

    private const int MOST_DEPTH = 4;

    /** @return ?array What an operator says about its resource: the OpenAPI schema of the kind. */
    public static function schema(KubernetesObject $object): ?array
    {
        $group = OwnerResolver::group($object->api_version);
        if (OwnerResolver::isBuiltIn($group)) {
            return null;
        }
        try {
            $definition = app(KubernetesGateway::class)->read($object->cluster, new ObjectRef('apiextensions.k8s.io/v1', 'CustomResourceDefinition', "{$object->plural}.$group"));
        } catch (KubernetesException) {
            // The login may not read it. The form then offers what is set already.
            return null;
        }
        $version = array_find($definition['spec']['versions'] ?? [], fn (array $one): bool => "$group/{$one['name']}" === $object->api_version);

        return $version['schema']['openAPIV3Schema'] ?? null;
    }

    /** @return array<string, Field> By id. */
    public static function fields(Manifest $manifest, ?array $schema = null): array
    {
        $fields = match (true) {
            $manifest->object->kind === 'ConfigMap' && $manifest->object->apiVersion === 'v1' => self::values($manifest, 'area'),
            $manifest->object->kind === 'Secret' && $manifest->object->apiVersion === 'v1' => self::values($manifest, 'secret'),
            $manifest->object->kind === 'HorizontalPodAutoscaler' => [
                new Field('Smallest number of replicas', ['spec', 'minReplicas'], 'number', $manifest->get(['spec', 'minReplicas'])),
                new Field('Largest number of replicas', ['spec', 'maxReplicas'], 'number', $manifest->get(['spec', 'maxReplicas'])),
            ],
            $manifest->object->kind === 'PersistentVolumeClaim' && $manifest->object->apiVersion === 'v1' => [
                new Field('Size', ['spec', 'resources', 'requests', 'storage'], 'text', $manifest->get(['spec', 'resources', 'requests', 'storage']), help: 'A volume can only grow.'),
            ],
            PodTemplate::path($manifest) !== null => self::workload($manifest),
            OwnerResolver::isBuiltIn(OwnerResolver::group($manifest->object->apiVersion)) => [],
            default => self::custom($manifest, $schema),
        };
        $byId = [];
        foreach (array_slice($fields, 0, self::MOST_FIELDS) as $field) {
            $byId[$field->id()] = $field;
        }

        return $byId;
    }

    /** @param array<string, mixed> $input By id. What is not in it stays. */
    public static function apply(Manifest $manifest, array $input, ?array $schema = null): Manifest
    {
        foreach (self::fields($manifest, $schema) as $id => $field) {
            if (! array_key_exists($id, $input) || $input[$id] === $field->shown()) {
                continue;
            }
            $value = self::value($field, $input[$id]);
            $manifest = match (true) {
                $field->type === 'secret' => $manifest->with($field->path, base64_encode((string) $value)),
                array_last($field->path) === 'path' && array_slice($field->path, -3, 2) === ['readinessProbe', 'httpGet'] => self::readiness($manifest, $field, $value),
                default => $manifest->with($field->path, $value),
            };
        }

        return $manifest;
    }

    private static function value(Field $field, mixed $input): mixed
    {
        $wrong = fn (string $what) => throw new KubernetesException(ErrorCode::Invalid, "$field->label is $what.");
        if ($field->type === 'toggle') {
            return filter_var($input, FILTER_VALIDATE_BOOL);
        }
        if (! is_scalar($input) && $input !== null) {
            $wrong('not a text');
        }
        $text = (string) $input;
        if ($field->type === 'area' || $field->type === 'secret') {
            return $text;
        }
        $text = trim($text);
        if ($text === '') {
            return null;
        }

        return match ($field->type) {
            'number' => ($number = filter_var($text, FILTER_VALIDATE_INT)) === false ? $wrong('a whole number') : $number,
            'decimal' => is_numeric($text) ? $text + 0 : $wrong('a number'),
            'select' => in_array($text, $field->options, true) ? $text : $wrong('one of '.implode(', ', $field->options)),
            // A field that takes both keeps a number as a number.
            default => $text,
        };
    }

    /** A check needs a port too. */
    private static function readiness(Manifest $manifest, Field $field, ?string $path): Manifest
    {
        $probe = array_slice($field->path, 0, -2);
        if ($path === null) {
            return $manifest->with($probe, null);
        }
        if (! str_starts_with($path, '/')) {
            throw new KubernetesException(ErrorCode::Invalid, 'A path starts with a slash.');
        }
        if ($manifest->get([...$probe, 'httpGet', 'port']) === null) {
            $manifest = $manifest->with([...$probe, 'httpGet', 'port'], $manifest->get([...array_slice($probe, 0, -1), 'ports', 0, 'containerPort']));
        }

        return $manifest->with($field->path, $path);
    }

    /** @return list<Field> */
    private static function values(Manifest $manifest, string $type): array
    {
        $fields = [];
        foreach ((array) ($manifest->object->data ?? new stdClass) as $key => $value) {
            $fields[] = new Field((string) $key, ['data', (string) $key], $type, $value, help: $type === 'secret' ? 'Leave it empty to keep the value.' : null);
        }

        return $fields;
    }

    /** @return list<Field> */
    private static function workload(Manifest $manifest): array
    {
        $fields = [];
        $field = function (string $label, array $path, string $type = 'text', string $group = '', ?string $help = null) use (&$fields, $manifest): void {
            $fields[] = new Field($label, $path, $type, $manifest->get($path), $group, $help);
        };
        $kind = $manifest->object->kind;
        $template = PodTemplate::path($manifest);
        in_array($kind, ['Deployment', 'StatefulSet', 'ReplicaSet', 'ReplicationController'], true) && $field('Replicas', ['spec', 'replicas'], 'number');
        $kind === 'CronJob' && $field('Schedule', ['spec', 'schedule'], help: 'Like a cron job: minute, hour, day, month, weekday.');
        $kind === 'Job' || $field('Shutdown time', [...$template, 'spec', 'terminationGracePeriodSeconds'], 'number', help: 'Seconds that a pod has to finish its requests.');
        foreach (['containers' => '', 'initContainers' => 'before the others'] as $list => $when) {
            foreach ($manifest->get([...$template, 'spec', $list]) ?? [] as $index => $container) {
                $group = trim("Container $container->name $when");
                $at = [...$template, 'spec', $list, $index];
                $field('Image', [...$at, 'image'], group: $group);
                if ($kind === 'Pod') {
                    // The rest of a pod cannot change while it runs.
                    continue;
                }
                $field('CPU limit', [...$at, 'resources', 'limits', 'cpu'], group: $group, help: 'Like 500m or 2.');
                $field('Memory limit', [...$at, 'resources', 'limits', 'memory'], group: $group, help: 'Like 512Mi or 2Gi.');
                $field('CPU that is kept free', [...$at, 'resources', 'requests', 'cpu'], group: $group);
                $field('Memory that is kept free', [...$at, 'resources', 'requests', 'memory'], group: $group);
                $probe = $container->readinessProbe ?? null;
                if ($list === 'containers' && (isset($probe->httpGet) || ($probe === null && isset($container->ports[0]->containerPort)))) {
                    $field('Readiness path', [...$at, 'readinessProbe', 'httpGet', 'path'], group: $group, help: 'A pod gets requests only while this answers.');
                }
            }
        }

        return $fields;
    }

    /** @return list<Field> */
    private static function custom(Manifest $manifest, ?array $schema): array
    {
        $fields = [];
        $spec = $manifest->get(['spec']);
        self::walk(['spec'], $spec instanceof stdClass ? $spec : new stdClass, $schema['properties']['spec']['properties'] ?? [], '', $fields, 1);
        // What everybody looks for comes first.
        usort($fields, fn (Field $a, Field $b): int => [count($a->path), $a->value === null] <=> [count($b->path), $b->value === null]);

        return $fields;
    }

    /** @param list<Field> $fields */
    private static function walk(array $path, stdClass $value, array $properties, string $group, array &$fields, int $depth): void
    {
        foreach (array_unique([...array_map(strval(...), array_keys((array) $value)), ...array_map(strval(...), array_keys($properties))]) as $key) {
            $known = $properties[$key] ?? [];
            $now = $value->{$key} ?? null;
            if ($now instanceof stdClass) {
                $depth < self::MOST_DEPTH && self::walk([...$path, $key], $now, $known['properties'] ?? [], trim($group === '' ? Str::headline($key) : "$group › ".Str::headline($key)), $fields, $depth + 1);

                continue;
            }
            // Below the top only what is set: a schema can have thousands of places.
            if (is_array($now) || ($now === null && $depth > 1)) {
                continue;
            }
            $type = self::type($known, $now);
            if ($type !== null) {
                $fields[] = new Field(Str::headline($key), [...$path, $key], $type, $now, $group, filled($known['description'] ?? null) ? Str::limit(Str::squish($known['description']), 160) : null, array_values(array_filter($known['enum'] ?? [], is_string(...))));
            }
        }
    }

    private static function type(array $known, mixed $now): ?string
    {
        return match (true) {
            ($known['x-kubernetes-int-or-string'] ?? false) === true => 'text',
            ($known['type'] ?? null) === 'string' => array_filter($known['enum'] ?? [], is_string(...)) === [] ? 'text' : 'select',
            ($known['type'] ?? null) === 'integer' => 'number',
            ($known['type'] ?? null) === 'number' => 'decimal',
            ($known['type'] ?? null) === 'boolean' => 'toggle',
            isset($known['type']) => null,
            is_bool($now) => 'toggle',
            is_int($now) => 'number',
            is_float($now) => 'decimal',
            is_string($now) => 'text',
            default => null,
        };
    }
}
