<?php

namespace App\Support\Reports;

/**
 * One column of a report table.
 *
 * type: text | date | money | qty | int | pct
 * total: add up this column in the totals row (money, qty, int only).
 */
final readonly class Column
{
    public function __construct(
        public string $key,
        public string $label,
        public string $type = 'text',
        public bool $total = false,
    ) {}

    public static function text(string $key, string $label): self
    {
        return new self($key, $label);
    }

    public static function date(string $key, string $label): self
    {
        return new self($key, $label, 'date');
    }

    public static function money(string $key, string $label, bool $total = true): self
    {
        return new self($key, $label, 'money', $total);
    }

    public static function qty(string $key, string $label, bool $total = true): self
    {
        return new self($key, $label, 'qty', $total);
    }

    public static function int(string $key, string $label, bool $total = true): self
    {
        return new self($key, $label, 'int', $total);
    }

    public static function pct(string $key, string $label): self
    {
        return new self($key, $label, 'pct');
    }

    public function isNumeric(): bool
    {
        return in_array($this->type, ['money', 'qty', 'int', 'pct'], true);
    }

    /** @return array{key: string, label: string, type: string, total: bool} */
    public function toArray(): array
    {
        return ['key' => $this->key, 'label' => $this->label, 'type' => $this->type, 'total' => $this->total];
    }
}
