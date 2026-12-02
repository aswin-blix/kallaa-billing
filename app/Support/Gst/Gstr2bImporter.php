<?php

namespace App\Support\Gst;

use App\Models\Gstr2bEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reads the GSTR-2B JSON file downloaded from the GST portal (Returns → GSTR-2B → Download → JSON)
 * and stores its supplier invoices, credit notes and debit notes for matching with purchases.
 * Uploading a period again replaces what was stored for it.
 */
class Gstr2bImporter
{
    public const MAX_ROWS = 20000;

    /**
     * @return array{period: string, rows: int}
     */
    public function import(GstScope $scope, string $contents, ?int $userId): array
    {
        $json = json_decode($contents, true);
        $data = is_array($json) ? $this->statement($json) : null;
        if ($data === null) {
            throw ValidationException::withMessages(['file' => __('This is not a GSTR-2B JSON file from the GST portal.')]);
        }

        $gstin = Gstin::normalise($data['gstin'] ?? '');
        if ($gstin !== Gstin::normalise($scope->store->gstin)) {
            throw ValidationException::withMessages(['file' => __('This GSTR-2B is for GSTIN :gstin, not this store\'s.', ['gstin' => $gstin ?: '?'])]);
        }
        $code = (string) ($data['rtnprd'] ?? '');
        if (! preg_match('/^(0[1-9]|1[0-2])(20\d{2})$/', $code, $m)) {
            throw ValidationException::withMessages(['file' => __('The file does not say which month it is for.')]);
        }
        $period = $m[2].'-'.$m[1];

        $rows = $this->rows(is_array($data['docdata'] ?? null) ? $data['docdata'] : []);
        if (count($rows) > self::MAX_ROWS) {
            throw ValidationException::withMessages(['file' => __('This file has too many lines to load.')]);
        }

        DB::transaction(function () use ($scope, $period, $rows, $userId): void {
            Gstr2bEntry::query()->whereIn('store_id', $scope->storeIds)->where('period', $period)->delete();
            $now = now();
            foreach (array_chunk($rows, 500) as $chunk) {
                Gstr2bEntry::query()->insert(array_map(fn (array $row) => [
                    'id' => (string) str()->uuid7(),
                    'account_id' => $scope->store->account_id,
                    'store_id' => $scope->store->id,
                    'period' => $period,
                    'uploaded_by' => $userId,
                    'created_at' => $now,
                    'updated_at' => $now,
                    ...$row,
                ], $chunk));
            }
        });

        return ['period' => $period, 'rows' => count($rows)];
    }

    /**
     * A document number reduced to what matters for matching: capitals, no punctuation, and no zeros
     * in front of a number, so "INV-0012", "inv/12" and "INV 12" are the same bill.
     */
    public static function key(?string $number): string
    {
        // Zeros go first, while "/" and "-" still keep the parts apart: SMT/2627/0412 → SMT/2627/412.
        $key = (string) preg_replace('/(?<![0-9])0+(?=[0-9])/', '', strtoupper((string) $number));
        $key = (string) preg_replace('/[^A-Z0-9]/', '', $key);

        return substr($key === '' ? '0' : $key, 0, 40);
    }

    /**
     * The part of the file that holds gstin / rtnprd / docdata, whatever wrapper it came in.
     *
     * @param  array<mixed>  $json
     * @return array<string, mixed>|null
     */
    private function statement(array $json): ?array
    {
        for ($depth = 0; $depth < 4; $depth++) {
            if (isset($json['docdata']) || isset($json['rtnprd'])) {
                /** @var array<string, mixed> $json */
                return $json;
            }
            if (! isset($json['data']) || ! is_array($json['data'])) {
                return null;
            }
            $json = $json['data'];
        }

        return null;
    }

    /**
     * @param  array<mixed>  $docdata
     * @return list<array<string, mixed>>
     */
    private function rows(array $docdata): array
    {
        $rows = [];
        // Invoices (b2b) and amended invoices (b2ba); credit / debit notes (cdnr) and their amendments (cdnra).
        foreach (['b2b' => ['inv', 'inum'], 'b2ba' => ['inv', 'inum'], 'cdnr' => ['nt', 'ntnum'], 'cdnra' => ['nt', 'ntnum']] as $section => [$list, $numberKey]) {
            foreach ($this->arr($docdata[$section] ?? null) as $supplier) {
                $supplier = $this->arr($supplier);
                $gstin = Gstin::normalise(is_scalar($supplier['ctin'] ?? null) ? (string) $supplier['ctin'] : '');
                if ($gstin === '') {
                    continue;
                }
                foreach ($this->arr($supplier[$list] ?? null) as $doc) {
                    $doc = $this->arr($doc);
                    $number = trim($this->text($doc[$numberKey] ?? $doc['nt_num'] ?? ''));
                    if ($number === '') {
                        continue;
                    }
                    $amounts = $this->amounts($doc);
                    $type = $list === 'inv' ? 'I' : (strtoupper($this->text($doc['typ'] ?? $doc['ntty'] ?? 'C')) === 'D' ? 'D' : 'C');
                    $rows[] = [
                        'supplier_gstin' => substr($gstin, 0, 15),
                        'supplier_name' => mb_substr($this->text($supplier['trdnm'] ?? ''), 0, 160) ?: null,
                        'doc_type' => $type,
                        'doc_number' => mb_substr($number, 0, 40),
                        'doc_key' => self::key($number),
                        'doc_date' => $this->date($this->text($doc['dt'] ?? $doc['idt'] ?? $doc['nt_dt'] ?? '')),
                        'doc_value' => $this->money($doc['val'] ?? 0),
                        ...$amounts,
                        'itc_available' => strtoupper($this->text($doc['itcavl'] ?? $doc['itc_avl'] ?? 'Y')) !== 'N',
                        'reason' => mb_substr($this->text($doc['rsn'] ?? ''), 0, 200) ?: null,
                    ];
                }
            }
        }

        return $rows;
    }

    /**
     * Tax amounts, either on the document itself or summed over its items.
     *
     * @param  array<mixed>  $doc
     * @return array{taxable_amount: string, igst_amount: string, cgst_amount: string, sgst_amount: string, cess_amount: string}
     */
    private function amounts(array $doc): array
    {
        $sum = ['taxable_amount' => '0.00', 'igst_amount' => '0.00', 'cgst_amount' => '0.00', 'sgst_amount' => '0.00', 'cess_amount' => '0.00'];
        $keys = ['taxable_amount' => ['txval'], 'igst_amount' => ['igst', 'iamt'], 'cgst_amount' => ['cgst', 'camt'], 'sgst_amount' => ['sgst', 'samt'], 'cess_amount' => ['cess', 'csamt']];

        $items = $this->arr($doc['items'] ?? $doc['itms'] ?? null);
        $sources = $items === [] ? [$doc] : array_map(function (mixed $item): array {
            $item = $this->arr($item);

            return isset($item['itm_det']) ? $this->arr($item['itm_det']) : $item;
        }, $items);

        foreach ($sources as $source) {
            foreach ($keys as $column => $names) {
                foreach ($names as $name) {
                    if (isset($source[$name])) {
                        $sum[$column] = Num::add($sum[$column], $this->money($source[$name]), 2);
                        break;
                    }
                }
            }
        }

        return $sum;
    }

    /** @return array<mixed> */
    private function arr(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private function money(mixed $value): string
    {
        return is_numeric($value) ? number_format((float) $value, 2, '.', '') : '0.00';
    }

    private function date(string $value): ?string
    {
        return preg_match('/^(\d{2})-(\d{2})-(\d{4})$/', $value, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])
            ? "{$m[3]}-{$m[2]}-{$m[1]}"
            : null;
    }
}
