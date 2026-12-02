<?php

namespace App\Services\Kubernetes\Deploy;

/** What Coolify took over of an object that others made. Everything else of it is never sent. */
final readonly class Adopted
{
    public const array KINDS = ['Deployment', 'StatefulSet', 'DaemonSet'];

    public const array FIELDS = ['image', 'replicas', 'resources', 'env'];

    /**
     * @param  list<string>  $fields
     * @param  list<string>  $variables  The variables that were there. They cannot be taken away again, only changed.
     */
    public function __construct(
        public string $kind,
        public string $uid,
        public string $container,
        public array $fields,
        public array $variables = [],
    ) {}

    public function has(string $field): bool
    {
        return in_array($field, $this->fields, true);
    }

    /** Is this path of the API server one of the taken fields? */
    public function covers(string $path): bool
    {
        $container = '.spec.template.spec.containers[name="'.$this->container.'"]';
        $variables = array_map(fn (string $name): string => $container.'.env[name="'.$name.'"].value', $this->variables);

        return match (true) {
            $path === '.spec.replicas' => $this->has('replicas'),
            $path === "$container.image" => $this->has('image'),
            in_array($path, array_merge(...array_map(fn (string $of): array => ["$container.resources.$of.cpu", "$container.resources.$of.memory"], ['requests', 'limits'])), true) => $this->has('resources'),
            default => $this->has('env') && in_array($path, $variables, true),
        };
    }
}
