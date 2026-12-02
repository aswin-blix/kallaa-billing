<?php

namespace App\Support\Gst;

use App\Models\Store;
use App\Support\BusinessTime;
use Carbon\CarbonImmutable;

/**
 * The return period being prepared: one month, or for a quarterly (QRMP) filer the quarter
 * that month falls in (Apr–Jun, Jul–Sep, Oct–Dec, Jan–Mar).
 */
final readonly class GstPeriod
{
    public const FIRST_MONTH = '2017-07'; // GST began on 1 July 2017

    /** @param list<string> $months YYYY-MM, in order */
    private function __construct(
        public string $month,
        public bool $quarterly,
        public string $from,
        public string $to,
        public array $months,
    ) {}

    /** $month is YYYY-MM; anything else (or a future month) falls back to last month. */
    public static function for(Store $store, ?string $month): self
    {
        $thisMonth = CarbonImmutable::instance(BusinessTime::local(now()))->startOfMonth();
        $default = $thisMonth->subMonth();

        $chosen = is_string($month) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) && $month >= self::FIRST_MONTH
            ? CarbonImmutable::createFromFormat('!Y-m', $month, BusinessTime::ZONE)
            : $default;
        if ($chosen->greaterThan($thisMonth)) {
            $chosen = $thisMonth;
        }

        if ($store->gst_filing !== 'quarterly' && $store->gstStatus() !== Store::GST_COMPOSITION) {
            return new self($chosen->format('Y-m'), false, $chosen->toDateString(), $chosen->endOfMonth()->toDateString(), [$chosen->format('Y-m')]);
        }

        // Quarter of the financial year: months 4-6, 7-9, 10-12, 1-3.
        $first = $chosen->subMonths(($chosen->month + 8) % 3);
        $last = $first->addMonths(2);

        return new self(
            $last->format('Y-m'),
            true,
            $first->toDateString(),
            $last->endOfMonth()->toDateString(),
            [$first->format('Y-m'), $first->addMonth()->format('Y-m'), $last->format('Y-m')],
        );
    }

    /** "MMYYYY" as the GST portal writes a return period (the last month for a quarter). */
    public function portalCode(): string
    {
        return substr($this->month, 5, 2).substr($this->month, 0, 4);
    }

    /** "November 2026" or "Oct–Dec 2026". */
    public function label(): string
    {
        $last = CarbonImmutable::createFromFormat('!Y-m', $this->month);
        if (! $this->quarterly) {
            return $last->format('F Y');
        }

        return $last->subMonths(2)->format('M').'–'.$last->format('M Y');
    }

    /** Whether the period has ended (a return can only be filed after that). */
    public function isOver(): bool
    {
        return $this->to < BusinessTime::local(now())->format('Y-m-d');
    }

    /**
     * The last 18 periods to choose from, newest first.
     *
     * @return list<array{month: string, label: string}>
     */
    public static function choices(Store $store): array
    {
        $choices = [];
        $cursor = CarbonImmutable::instance(BusinessTime::local(now()))->startOfMonth();
        while (count($choices) < 18 && $cursor->format('Y-m') >= self::FIRST_MONTH) {
            $period = self::for($store, $cursor->format('Y-m'));
            if (! in_array($period->month, array_column($choices, 'month'), true)) {
                $choices[] = ['month' => $period->month, 'label' => $period->label()];
            }
            $cursor = $cursor->subMonth();
        }

        return $choices;
    }

    /** @return array{month: string, label: string, from: string, to: string, quarterly: bool, over: bool} */
    public function toArray(): array
    {
        return ['month' => $this->month, 'label' => $this->label(), 'from' => $this->from, 'to' => $this->to, 'quarterly' => $this->quarterly, 'over' => $this->isOver()];
    }
}
