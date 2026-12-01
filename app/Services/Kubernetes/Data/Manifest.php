<?php

namespace App\Services\Kubernetes\Data;

use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use JsonException;
use stdClass;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/** A whole object that can be sent back: an empty map stays a map, where an array of PHP would make a list of it. */
final readonly class Manifest
{
    public const int MOST_BYTES = 1024 * 1024;

    /** An alias of YAML repeats a part, so a short text can be a huge object. */
    private const int MOST_VALUES = 100_000;

    private const int MOST_DEPTH = 100;

    private function __construct(private string $json, public stdClass $object) {}

    public static function fromJson(string $json): self
    {
        try {
            $object = json_decode($json, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            self::invalid('This is not valid JSON.');
        }

        return $object instanceof stdClass ? self::of($object) : self::invalid('An object was expected.');
    }

    public static function fromYaml(string $yaml): self
    {
        if (strlen($yaml) > self::MOST_BYTES) {
            self::invalid('This is more than 1 MiB.');
        }
        try {
            $object = Yaml::parse($yaml, Yaml::PARSE_OBJECT_FOR_MAP | Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
        } catch (ParseException $exception) {
            self::invalid('This is not valid YAML. '.$exception->getMessage());
        }

        return $object instanceof stdClass ? self::of($object) : self::invalid('An object was expected.');
    }

    private static function of(stdClass $object): self
    {
        $left = self::MOST_VALUES;
        self::measure($object, $left, 0);

        // A copy, so that nothing is the same part in two places.
        $json = json_encode($object, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        $copy = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        if (! is_string($copy->apiVersion ?? null) || ! is_string($copy->kind ?? null) || ! ($copy->metadata ?? null) instanceof stdClass || ! is_string($copy->metadata->name ?? null)) {
            self::invalid('An object needs an apiVersion, a kind and a name.');
        }

        return new self($json, $copy);
    }

    private static function measure(mixed $value, int &$left, int $depth): void
    {
        if (--$left < 0 || $depth > self::MOST_DEPTH) {
            self::invalid('This object is too big.');
        }
        if (is_array($value) || $value instanceof stdClass) {
            foreach ((array) $value as $one) {
                self::measure($one, $left, $depth + 1);
            }
        } elseif (is_string($value) && strlen($value) > self::MOST_BYTES) {
            self::invalid('This object is too big.');
        }
    }

    public function json(): string
    {
        return $this->json;
    }

    public function yaml(): string
    {
        $object = json_decode($this->json, false, 512, JSON_THROW_ON_ERROR);
        // It is not for a person to change.
        unset($object->status);
        foreach (['uid', 'resourceVersion', 'generation', 'creationTimestamp', 'managedFields', 'selfLink', 'ownerReferences', 'finalizers'] as $field) {
            unset($object->metadata->$field);
        }

        return Yaml::dump($object, 20, 2, Yaml::DUMP_OBJECT_AS_MAP | Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK | Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);
    }

    public function ref(): ObjectRef
    {
        return new ObjectRef($this->object->apiVersion, $this->object->kind, $this->object->metadata->name, $this->object->metadata->namespace ?? null);
    }

    public function uid(): string
    {
        return (string) ($this->object->metadata->uid ?? '');
    }

    public function version(): string
    {
        return (string) ($this->object->metadata->resourceVersion ?? '');
    }

    public function array(): array
    {
        return json_decode($this->json, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param list<string|int> $path */
    public function get(array $path): mixed
    {
        $value = $this->object;
        foreach ($path as $key) {
            $value = match (true) {
                $value instanceof stdClass => $value->{$key} ?? null,
                is_array($value) => $value[$key] ?? null,
                default => null,
            };
        }

        return $value;
    }

    /**
     * With another value at a place. Null takes it away, with the maps above it that are then empty.
     *
     * @param  list<string|int>  $path
     */
    public function with(array $path, mixed $value): self
    {
        $object = json_decode($this->json, false, 512, JSON_THROW_ON_ERROR);
        $set = function (mixed $at, array $path) use (&$set, $value): mixed {
            if ($path === []) {
                return $value;
            }
            $key = array_shift($path);
            if (is_array($at)) {
                isset($at[$key]) ?: self::invalid('There is no such place in the object.');
                $at[$key] = $set($at[$key], $path);

                return $at;
            }
            $at = $at instanceof stdClass ? $at : ($value === null ? null : new stdClass);
            if ($at === null) {
                return null;
            }
            $new = $set($at->{$key} ?? null, $path);
            if ($new !== null && ! ($value === null && $path !== [] && $new instanceof stdClass && (array) $new === [])) {
                $at->{$key} = $new;
            } else {
                unset($at->{$key});
            }

            return $at;
        };

        return self::of($set($object, $path));
    }

    /** The part that people decide about: two objects with the same one are the same to them. */
    public function essence(): string
    {
        $object = $this->array();
        unset($object['status'], $object['metadata']['resourceVersion'], $object['metadata']['generation'], $object['metadata']['managedFields'],
            $object['metadata']['annotations']['deployment.kubernetes.io/revision'], $object['metadata']['annotations']['kubectl.kubernetes.io/last-applied-configuration']);
        if (($object['metadata']['annotations'] ?? null) === []) {
            unset($object['metadata']['annotations']);
        }
        $sort = function (array &$value) use (&$sort): void {
            array_is_list($value) ?: ksort($value);
            foreach ($value as &$one) {
                is_array($one) && $sort($one);
            }
        };
        $sort($object);

        return hash('sha256', json_encode($object, JSON_THROW_ON_ERROR));
    }

    private static function invalid(string $message): never
    {
        throw new KubernetesException(ErrorCode::Invalid, $message);
    }
}
