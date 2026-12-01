<?php

namespace App\Services\Kubernetes\Data;

/** Lines of the containers of an object, in the order of their time. */
final readonly class ObjectLogs
{
    /**
     * @param  list<array{pod: string, line: LogLine}>  $rows
     * @param  bool  $truncated  True when earlier lines did not fit.
     * @param  array<string, string>  $errors  Why the lines of a pod are missing.
     */
    public function __construct(public array $rows, public bool $truncated, public array $errors) {}

    /** The last part of the lines that fits, each written by the caller. */
    public function text(callable $write, int $maxBytes): string
    {
        $lines = [];
        $size = 0;
        $truncated = $this->truncated;
        foreach (array_reverse($this->rows) as ['pod' => $pod, 'line' => $line]) {
            $text = $write($pod, $line);
            $size += strlen($text) + 1;
            if ($size > $maxBytes) {
                $truncated = true;
                break;
            }
            $lines[] = $text;
        }
        if ($truncated && $lines !== []) {
            $lines[] = '[... Earlier lines are not shown ...]';
        }

        return implode("\n", array_reverse($lines));
    }
}
