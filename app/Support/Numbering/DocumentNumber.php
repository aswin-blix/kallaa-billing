<?php

namespace App\Support\Numbering;

use App\Models\Store;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Consecutive document numbers per store, document type, series and financial year.
 *
 * Format: {store prefix}{series}/{FY}/{number}, e.g. SK1A/2627/0123
 *   - store prefix: 1-3 characters (stores.invoice_prefix)
 *   - series: the counter code for sales (A, B, ...), "0" for back-office documents
 *   - number: at least 4 digits, never more than 6, so the total is at most 16 characters (GST Rule 46)
 *   - mark (optional): one letter before the number for documents that share the back-office series,
 *     so they can't be mistaken for each other, e.g. receipts SK10/2627/R0001 vs purchases SK10/2627/0001
 *
 * The increment is a single atomic upsert, so two counters can never receive the same number.
 */
class DocumentNumber
{
    public const MAX_LENGTH = 16;

    public function __construct(private readonly TenantContext $context) {}

    public function next(string $docType, string $series = '0', ?DateTimeInterface $date = null, string $mark = ''): string
    {
        $store = Store::query()->findOrFail($this->context->requireCurrentStoreId());
        $date ??= CarbonImmutable::now();
        $fiscalYear = FiscalYear::code($date);

        $this->guard($docType, $series, $mark);

        $row = DB::selectOne(
            <<<'SQL'
INSERT INTO document_sequences (id, account_id, store_id, doc_type, series, fiscal_year, next_number, created_at, updated_at)
VALUES (?, ?, ?, ?, ?, ?, 2, now(), now())
ON CONFLICT (store_id, doc_type, series, fiscal_year)
DO UPDATE SET next_number = document_sequences.next_number + 1, updated_at = now()
RETURNING next_number - 1 AS issued
SQL,
            [(string) Str::uuid7(), $store->account_id, $store->id, $docType, $series, $fiscalYear],
        );

        return self::format($store->invoice_prefix, $series, $fiscalYear, (int) $row->issued, $mark);
    }

    public static function format(string $prefix, string $series, string $fiscalYear, int $number, string $mark = ''): string
    {
        if ($number < 1 || $number > 999_999) {
            throw new InvalidArgumentException('Document number out of range for this financial year.');
        }

        $value = strtoupper($prefix).strtoupper($series).'/'.$fiscalYear.'/'.strtoupper($mark).str_pad((string) $number, 4, '0', STR_PAD_LEFT);

        if (strlen($value) > self::MAX_LENGTH) {
            throw new InvalidArgumentException("Document number {$value} is longer than ".self::MAX_LENGTH.' characters.');
        }

        return $value;
    }

    private function guard(string $docType, string $series, string $mark = ''): void
    {
        if (! preg_match('/^[a-z_]{2,20}$/', $docType)) {
            throw new InvalidArgumentException('Invalid document type.');
        }

        if (! preg_match('/^[A-Z0-9]$/', $series)) {
            throw new InvalidArgumentException('Series must be one letter or digit.');
        }

        if (! preg_match('/^[A-Z]?$/', $mark)) {
            throw new InvalidArgumentException('Mark must be empty or one capital letter.');
        }
    }
}
