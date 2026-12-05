<?php

namespace App\Support\Catalogue;

use Illuminate\Validation\Rule;

/**
 * What a medicine is, for the drug rules (Phase 12G): its schedule under the Drugs Rules, 1945, who
 * made it, what it is made of, and whether it is a narcotic (NDPS). Kept on a product, or on the
 * group when the product is one of several sizes (the database copies them onto every size).
 *
 * Schedules: H, H1 and X are sold only on a prescription; C (injections, vaccines, insulin and the
 * like) needs the buyer's details when sold without one. Anything else has no schedule here.
 */
final class DrugDetails
{
    public const SCHEDULES = ['H', 'H1', 'X', 'C'];

    /** Sold only on a doctor's prescription (rule 65(9)). */
    public const PRESCRIPTION_ONLY = ['H', 'H1', 'X'];

    public const FIELDS = ['drug_schedule', 'manufacturer', 'composition', 'is_narcotic'];

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'drug_schedule' => ['nullable', Rule::in(self::SCHEDULES)],
            'manufacturer' => ['nullable', 'string', 'max:120'],
            'composition' => ['nullable', 'string', 'max:200'],
            'is_narcotic' => ['boolean'],
        ];
    }

    /**
     * The four fields, tidied, from validated input. Fields not sent are left out, so a form that
     * doesn't show them (a grocery shop's) changes nothing.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function from(array $input): array
    {
        $out = [];
        foreach (['drug_schedule', 'manufacturer', 'composition'] as $field) {
            if (array_key_exists($field, $input)) {
                $out[$field] = trim((string) $input[$field]) ?: null;
            }
        }
        if (array_key_exists('is_narcotic', $input)) {
            $out['is_narcotic'] = filter_var($input['is_narcotic'], FILTER_VALIDATE_BOOLEAN);
        }

        return $out;
    }

    /** @return array{drug_schedule: null, manufacturer: null, composition: null, is_narcotic: false} */
    public static function none(): array
    {
        return ['drug_schedule' => null, 'manufacturer' => null, 'composition' => null, 'is_narcotic' => false];
    }
}
