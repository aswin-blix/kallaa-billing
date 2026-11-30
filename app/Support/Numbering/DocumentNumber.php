<?php

namespace App\Support\Numbering;

use App\Models\Store;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Consecutive document numbers per store, document type, series and financial year.
 *
 * Format: {store prefix}{series}/{FY}/{number}, e.g. SK1A/2627/0123
 *   - store prefix: 1-3 characters (stores.invoice_prefix)
 *   - series: the counter code for sales (A, B, ...), "0" for back-office documents
 *   - number: at least 4 digits, never more than 6, so an invoice is at most 16 characters (GST Rule 46)
 *   - mark (optional): one letter before the number for documents that share the back-office series,
 *     so they can't be mistaken for each other, e.g. receipts SK10/2627/R0001 vs purchases SK10/2627/0001.
 *     Marked documents are never invoices and may use one more character (MAX_MARKED_LENGTH).
 *
 * The increment is a single atomic upsert, so two counters can never receive the same number.
 */
class DocumentNumber
{
    public const MAX_LENGTH = 16;

    public const MAX_MARKED_LENGTH = 17;

    public const MAX_NUMBER = 999_999;

    /**
     * How far ahead of the server an offline counter's printed number may be. Bills that never
     * arrived explain a small gap; a bigger jump is a broken or tampered counter, and honouring it
     * would burn the rest of the series for the year.
     */
    public const MAX_GAP = 500;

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

        if ((int) $row->issued > self::MAX_NUMBER) {
            // The surrounding transaction rolls the increment back.
            throw ValidationException::withMessages(['number' => __('This bill series has used every number for this financial year. Contact support.')]);
        }

        return self::format($store->invoice_prefix, $series, $fiscalYear, (int) $row->issued, $mark);
    }

    /**
     * Use a number an offline counter already printed, when the series allows it.
     *
     * The counter owns its series, so its next number normally equals the server's. If the
     * number is ahead (bills lost on the way) the series jumps past it; if it is behind and
     * already used by another document, the server gives a new number and says so.
     *
     * A number more than MAX_GAP ahead of the series is not honoured: the bill gets the next
     * number instead (renumbered, with too_far set so the review page can say why).
     *
     * @param  callable(string): bool  $taken  whether a document already has this number
     * @return array{number: string, renumbered: bool, gap: bool, too_far: bool}
     */
    public function claim(string $docType, string $series, DateTimeInterface $date, string $number, callable $taken): array
    {
        $store = Store::query()->findOrFail($this->context->requireCurrentStoreId());
        $fiscalYear = FiscalYear::code($date);
        $this->guard($docType, $series);

        $pattern = '#^'.preg_quote(strtoupper($store->invoice_prefix).strtoupper($series).'/'.$fiscalYear.'/', '#').'(\d{4,6})$#';
        if (! preg_match($pattern, strtoupper($number), $m)) {
            return ['number' => $this->next($docType, $series, $date), 'renumbered' => true, 'gap' => false, 'too_far' => false];
        }
        $n = (int) $m[1];

        DB::insert(
            'INSERT INTO document_sequences (id, account_id, store_id, doc_type, series, fiscal_year, next_number, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, 1, now(), now()) ON CONFLICT (store_id, doc_type, series, fiscal_year) DO NOTHING',
            [(string) Str::uuid7(), $store->account_id, $store->id, $docType, $series, $fiscalYear],
        );
        $next = (int) DB::selectOne(
            'SELECT next_number FROM document_sequences WHERE store_id = ? AND doc_type = ? AND series = ? AND fiscal_year = ? FOR UPDATE',
            [$store->id, $docType, $series, $fiscalYear],
        )->next_number;

        if ($n - $next > self::MAX_GAP || $n >= self::MAX_NUMBER) {
            return ['number' => $this->next($docType, $series, $date), 'renumbered' => true, 'gap' => false, 'too_far' => true];
        }

        $formatted = self::format($store->invoice_prefix, $series, $fiscalYear, $n);

        if ($n >= $next) {
            DB::update(
                'UPDATE document_sequences SET next_number = ?, updated_at = now() WHERE store_id = ? AND doc_type = ? AND series = ? AND fiscal_year = ?',
                [$n + 1, $store->id, $docType, $series, $fiscalYear],
            );

            return ['number' => $formatted, 'renumbered' => false, 'gap' => $n > $next, 'too_far' => false];
        }

        if ($taken($formatted)) {
            return ['number' => $this->next($docType, $series, $date), 'renumbered' => true, 'gap' => false, 'too_far' => false];
        }

        return ['number' => $formatted, 'renumbered' => false, 'gap' => false, 'too_far' => false];
    }

    /** Next number of a series without using it (what an offline counter should print next). */
    public function peek(string $docType, string $series, DateTimeInterface $date): int
    {
        $row = DB::selectOne(
            'SELECT next_number FROM document_sequences WHERE store_id = ? AND doc_type = ? AND series = ? AND fiscal_year = ?',
            [$this->context->requireCurrentStoreId(), $docType, $series, FiscalYear::code($date)],
        );

        return (int) ($row->next_number ?? 1);
    }

    public static function format(string $prefix, string $series, string $fiscalYear, int $number, string $mark = ''): string
    {
        if ($number < 1 || $number > 999_999) {
            throw new InvalidArgumentException('Document number out of range for this financial year.');
        }

        $value = strtoupper($prefix).strtoupper($series).'/'.$fiscalYear.'/'.strtoupper($mark).str_pad((string) $number, 4, '0', STR_PAD_LEFT);

        $max = $mark === '' ? self::MAX_LENGTH : self::MAX_MARKED_LENGTH;
        if (strlen($value) > $max) {
            throw new InvalidArgumentException("Document number {$value} is longer than {$max} characters.");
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
