<?php

namespace App\Services\Kubernetes\Deploy;

/** What Coolify could take over of an object, and why not the rest. */
final readonly class AdoptionPlan
{
    /**
     * @param  list<string>  $containers
     * @param  array<string, array{value: string, managers: list<string>, refusal: ?string}>  $fields
     * @param  list<string>  $skipped  Variables that come from elsewhere. They stay as they are.
     */
    public function __construct(
        public array $live,
        public string $container,
        public array $containers,
        public array $fields,
        public array $skipped,
    ) {}

    /** @return list<string> */
    public function available(): array
    {
        return array_keys(array_filter($this->fields, fn (array $field): bool => $field['refusal'] === null));
    }

    /** @return array<string, string> The plain variables of the container. */
    public function variables(): array
    {
        return self::plain(self::find($this->live, $this->container));
    }

    /** @return array<string, string> */
    public static function plain(array $container): array
    {
        $plain = array_filter($container['env'] ?? [], fn (array $one): bool => ! isset($one['valueFrom']));

        return array_column(array_map(fn (array $one): array => $one + ['value' => ''], $plain), 'value', 'name');
    }

    public static function find(array $live, string $name): array
    {
        return array_find($live['spec']['template']['spec']['containers'], fn (array $container): bool => $container['name'] === $name) ?? [];
    }
}
