/**
 * Quotations, sales orders and delivery challans (Phase 12C). Mirrors App\Models\SaleDocument:
 * what each kind is called and what it can be turned into.
 */
export type DocumentKind = 'quotation' | 'order' | 'challan';
export type FormKind = DocumentKind | 'invoice';
export type DocumentStatus = 'open' | 'done' | 'cancelled';

export const DOCUMENT_KINDS: DocumentKind[] = ['quotation', 'order', 'challan'];

const LABELS: Record<FormKind, string> = {
    quotation: 'Quotation',
    order: 'Sales order',
    challan: 'Delivery challan',
    invoice: 'Invoice',
};

const PLURALS: Record<DocumentKind, string> = {
    quotation: 'Quotations',
    order: 'Sales orders',
    challan: 'Delivery challans',
};

/** What each kind can become, as SaleDocument::NEXT. */
const NEXT: Record<DocumentKind, FormKind[]> = {
    quotation: ['order', 'challan', 'invoice'],
    order: ['challan', 'invoice'],
    challan: ['invoice'],
};

/** English name (translate with t()). */
export function documentLabel(kind: FormKind): string {
    return LABELS[kind];
}

export function documentPlural(kind: DocumentKind): string {
    return PLURALS[kind];
}

/** Button text for turning a document into the next one. */
export function makeLabel(kind: FormKind): string {
    return {
        quotation: 'Make quotation',
        order: 'Make order',
        challan: 'Make delivery challan',
        invoice: 'Make bill',
    }[kind];
}

/** Follow-on documents allowed for a document in this state. */
export function nextKinds(
    kind: DocumentKind,
    status: DocumentStatus,
): FormKind[] {
    return status === 'open' ? NEXT[kind] : [];
}

/** Status shown on lists: an open quotation past its date reads "Expired". */
export function statusLabel(
    status: DocumentStatus,
    validUntil: string | null,
    today: string,
): string {
    if (status === 'open' && validUntil !== null && validUntil < today) {
        return 'Expired';
    }
    return { open: 'Open', done: 'Done', cancelled: 'Cancelled' }[status];
}

/** A date `days` after `from` (YYYY-MM-DD), for due dates and quotation validity. */
export function addDays(from: string, days: number): string {
    const [y, m, d] = from.split('-').map(Number);
    const date = new Date(Date.UTC(y, m - 1, d + days));
    return date.toISOString().slice(0, 10);
}
