<?php

namespace App\Services\Kubernetes\Edit;

/** One thing that a person can edit without writing YAML. */
final readonly class Field
{
    /**
     * @param  list<string|int>  $path
     * @param  'text'|'number'|'decimal'|'toggle'|'secret'|'area'|'select'  $type
     * @param  list<string>  $options
     */
    public function __construct(public string $label, public array $path, public string $type, public mixed $value, public string $group = '', public ?string $help = null, public array $options = []) {}

    /** The same for the same place, whatever else changes. */
    public function id(): string
    {
        return 'f'.substr(hash('sha256', json_encode($this->path, JSON_THROW_ON_ERROR)), 0, 16);
    }

    /** What the input shows. */
    public function shown(): string|bool
    {
        return match (true) {
            $this->type === 'secret' => '',
            $this->type === 'toggle' => $this->value === true,
            is_scalar($this->value) => (string) $this->value,
            default => '',
        };
    }
}
