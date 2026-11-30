<?php

namespace Tests\Feature\Tenancy;

use App\Models\Store;
use App\Support\Numbering\DocumentNumber;
use App\Support\Numbering\FiscalYear;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class DocumentNumberTest extends TestCase
{
    use RefreshDatabase;

    public function test_fiscal_year_runs_april_to_march(): void
    {
        $this->assertSame('2627', FiscalYear::code(CarbonImmutable::parse('2026-11-29')));
        $this->assertSame('2627', FiscalYear::code(CarbonImmutable::parse('2027-03-31')));
        $this->assertSame('2728', FiscalYear::code(CarbonImmutable::parse('2027-04-01')));
        $this->assertSame('9900', FiscalYear::code(CarbonImmutable::parse('2099-06-01')));
        $this->assertSame('2026-27', FiscalYear::label(CarbonImmutable::parse('2026-04-01')));
    }

    public function test_numbers_never_exceed_the_gst_limit_of_16_characters(): void
    {
        $this->assertSame('SK1A/2627/0001', DocumentNumber::format('SK1', 'A', '2627', 1));
        $this->assertSame('SK1A/2627/999999', DocumentNumber::format('sk1', 'a', '2627', 999_999));
        $this->assertSame(16, strlen(DocumentNumber::format('SK1', 'A', '2627', 999_999)));

        $this->expectException(InvalidArgumentException::class);
        DocumentNumber::format('SK1', 'A', '2627', 1_000_000);
    }

    public function test_a_mark_letter_goes_before_the_number(): void
    {
        $this->assertSame('SK10/2627/R0001', DocumentNumber::format('SK1', '0', '2627', 1, 'R'));
        $this->assertSame(16, strlen(DocumentNumber::format('SK1', '0', '2627', 99_999, 'R')));
        // Marked documents are not invoices, so they may use a 17th character rather than run out (audit L7).
        $this->assertSame('SK10/2627/R999999', DocumentNumber::format('SK1', '0', '2627', 999_999, 'R'));

        $this->expectException(InvalidArgumentException::class);
        DocumentNumber::format('SK1', '0', '2627', 1_000_000, 'R');
    }

    public function test_numbers_are_consecutive_per_store_series_and_year(): void
    {
        $first = Store::factory()->create(['invoice_prefix' => 'SK1']);
        $second = Store::factory()->create(['account_id' => $first->account_id, 'invoice_prefix' => 'SK2']);
        $context = app(TenantContext::class);
        $numbers = app(DocumentNumber::class);
        $date = CarbonImmutable::parse('2026-11-29');

        $context->set($first->account_id, [$first->id, $second->id], $first->id);
        $this->assertSame('SK1A/2627/0001', $numbers->next('sale', 'A', $date));
        $this->assertSame('SK1A/2627/0002', $numbers->next('sale', 'A', $date));
        $this->assertSame('SK1B/2627/0001', $numbers->next('sale', 'B', $date), 'Each counter has its own series.');
        $this->assertSame('SK1A/2728/0001', $numbers->next('sale', 'A', $date->setDate(2027, 4, 1)), 'Numbering restarts each financial year.');

        $context->switchStore($second->id);
        $this->assertSame('SK2A/2627/0001', $numbers->next('sale', 'A', $date), 'Each store has its own numbers.');
    }
}
