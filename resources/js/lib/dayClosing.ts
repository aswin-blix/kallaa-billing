/** The cash lines of a day closing, in drawer order, with their sign. */
export const cashLines = [
    { key: 'opening_cash', label: 'Opening float', sign: 1 },
    { key: 'cash_sales', label: 'Cash bills', sign: 1 },
    { key: 'cash_received', label: 'Cash received (credit paid)', sign: 1 },
    {
        key: 'cash_refunds',
        label: 'Cash given back (cancelled bills, returns)',
        sign: -1,
    },
    { key: 'cash_expenses', label: 'Cash expenses', sign: -1 },
    {
        key: 'cash_supplier_payments',
        label: 'Cash paid to suppliers',
        sign: -1,
    },
] as const;

export type CashFigures = Record<(typeof cashLines)[number]['key'], string> & {
    expected_cash: string;
};

export type DaySummary = {
    bills: number;
    cancelled_bills: number;
    /** Returns of items that day (Phase 12D; missing on older closings). */
    returns?: number;
    returns_total?: string;
    sales: string;
    sales_by_kind: Record<string, string>;
    credit_given: string;
    received_by_kind: Record<string, string>;
    /** Days nobody closed before this one: their cash is part of the opening cash. */
    carried?: { from: string; to: string; float: string; cash: string } | null;
};

/** Payment kinds (translation keys). */
export const kindLabels: Record<string, string> = {
    cash: 'Cash',
    upi: 'UPI',
    card: 'Card',
    bank: 'Bank',
    wallet: 'Wallet',
    other: 'Other',
};
