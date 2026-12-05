<?php

namespace App\Support\Stock;

use App\Models\Product;
use Illuminate\Validation\ValidationException;

/**
 * Quantities typed in a product's pack (strips) and kept in stock units (tablets), decision #111.
 *
 * A line may be typed in packs: the server multiplies it by the product's pack size, keeps the line in
 * stock units like every other, and records the pack size it used as the line's unit_factor (1 when typed
 * in stock units). Stock, costs, returns, reports and GST read stock units only. A part pack must come to
 * whole stock units for a unit counted whole: it is refused, never rounded.
 */
final class PackQty
{
    /**
     * The line with its quantities in stock units and its unit_factor.
     *
     * @param  array<string, mixed>  $line  qty (and the other $fields) as typed, unit: 'pack' or 'base'
     * @param  list<string>  $fields  the quantities to convert (qty, free_qty)
     * @param  numeric-string  $max  the most stock units one line may hold
     * @return array<string, mixed>
     */
    public static function toStock(array $line, ?Product $product, int $i, string $max, array $fields = ['qty']): array
    {
        $factor = $product?->secondary_unit_factor;
        if (($line['unit'] ?? 'base') !== 'pack' || $product === null || $factor === null) {
            return [...$line, 'unit_factor' => '1.0000'];
        }
        $factor = StockLedger::dec($factor, 4);
        $decimals = min((int) ($product->unit->decimals ?? 0), 3);
        foreach ($fields as $field) {
            $typed = StockLedger::dec(self::scalar($line[$field] ?? 0), 3);
            $units = bcmul($typed, $factor, 7);
            if (bccomp($units, $max, 7) > 0) {
                throw ValidationException::withMessages(["items.{$i}.{$field}" => __('One line can hold at most :max :unit.', ['max' => $max, 'unit' => $product->unit->short_name])]);
            }
            if (bccomp($units, bcround($units, $decimals), 7) !== 0) {
                throw ValidationException::withMessages(["items.{$i}.{$field}" => __(':qty :pack of :product is :units :unit; :unit are counted whole. Type it in :unit instead.', [
                    'qty' => self::trimmed($typed), 'pack' => $product->secondaryUnit->short_name,
                    'product' => $product->name, 'units' => self::trimmed($units), 'unit' => $product->unit->short_name,
                ])]);
            }
            $line[$field] = bcround($units, 3);
        }

        return [...$line, 'unit_factor' => $factor];
    }

    /**
     * How a line's quantity reads: "2 strip + 5 pcs" when it was typed in packs, otherwise "5 pcs".
     *
     * @param  numeric-string  $qty  in stock units
     * @param  numeric-string  $factor  the line's unit_factor
     */
    public static function label(string $qty, string $factor, ?string $unit, ?string $packUnit): string
    {
        $unit = (string) $unit;
        if (bccomp($factor, '1', 4) === 0 || $packUnit === null || $packUnit === '') {
            return trim(self::trimmed(StockLedger::dec($qty, 3)).' '.$unit);
        }
        $packs = bcdiv($qty, $factor, 0); // whole packs (truncates)
        $rest = bcsub(StockLedger::dec($qty, 3), bcmul($packs, $factor, 3), 3);
        $parts = [];
        if (bccomp($packs, '0', 0) > 0) {
            $parts[] = $packs.' '.$packUnit;
        }
        if (bccomp($rest, '0', 3) > 0 || $parts === []) {
            $parts[] = trim(self::trimmed($rest).' '.$unit);
        }

        return implode(' + ', $parts);
    }

    /** "22.5000000" → "22.5", "150.000" → "150", "10" → "10". */
    public static function trimmed(string $decimal): string
    {
        return str_contains($decimal, '.') ? rtrim(rtrim($decimal, '0'), '.') : $decimal;
    }

    private static function scalar(mixed $value): string|int|float|null
    {
        return is_string($value) || is_int($value) || is_float($value) ? $value : null;
    }
}
