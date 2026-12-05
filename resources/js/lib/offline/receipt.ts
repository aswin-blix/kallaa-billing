import type { CatalogueStore } from '@/lib/offline/catalogue';

/**
 * Printable receipt for a bill made offline, drawn in the browser (the server's receipt page
 * can't be reached). Same layout as resources/views/receipts/bill.blade.php, without the UPI QR.
 */
export type OfflineReceipt = {
    store: CatalogueStore;
    number: string;
    soldAt: Date;
    counter: string;
    cashier: string | null;
    customer: {
        name: string | null;
        phone: string | null;
        gstin: string | null;
    };
    isInterstate: boolean;
    lines: {
        name: string;
        name_ta: string | null;
        qty: number;
        /** "2 strip + 5 pcs" for a line typed in strips (decision #111). */
        qtyText?: string;
        rate: number;
        /** The pack the rate is for ("strip"), decision #108. */
        rateUnit?: string | null;
        mrp: number | null;
        total: number;
        discount: number;
        discountPct: number;
        gst: number;
        taxable: number;
        tax: number;
    }[];
    totals: {
        items: number;
        qty: number;
        gross: number;
        discount: number;
        roundOff: number;
        grandTotal: number;
    };
    payments: { name: string; amount: number }[];
    tendered: number;
    change: number;
    balance: number;
};

const esc = (v: string | number | null | undefined) =>
    String(v ?? '').replace(
        /[&<>"']/g,
        (c) =>
            ({
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#39;',
            })[c] ?? c,
    );
const money = (v: number) => v.toFixed(2);
const qty = (v: number) => String(Math.round(v * 1000) / 1000);
const two = (n: number) => String(n).padStart(2, '0');

export function receiptHtml(r: OfflineReceipt): string {
    const width = r.store.receipt_width === 58 ? '48mm' : '72mm';
    const date = `${two(r.soldAt.getDate())}-${two(r.soldAt.getMonth() + 1)}-${String(r.soldAt.getFullYear()).slice(2)}`;
    const hours = r.soldAt.getHours();
    const time = `${two(hours % 12 || 12)}:${two(r.soldAt.getMinutes())} ${hours < 12 ? 'AM' : 'PM'}`;

    const taxRows = new Map<number, { taxable: number; tax: number }>();
    for (const l of r.lines) {
        if (!r.store.is_tax_invoice || l.gst <= 0) continue;
        const row = taxRows.get(l.gst) ?? { taxable: 0, tax: 0 };
        row.taxable += l.taxable;
        row.tax += l.tax;
        taxRows.set(l.gst, row);
    }

    const lines = r.lines
        .map(
            (
                l,
            ) => `<tr><td colspan="4">${esc(l.name)}${l.name_ta ? `<br><span class="muted">${esc(l.name_ta)}</span>` : ''}</td></tr>
<tr><td class="muted">${l.mrp && l.mrp > l.rate ? `MRP ${money(l.mrp)}` : ''}</td><td class="r">${l.qtyText ? esc(l.qtyText) : qty(l.qty)}</td><td class="r">${money(l.rate)}${l.rateUnit ? `/${esc(l.rateUnit)}` : ''}</td><td class="r">${money(l.total)}</td></tr>
${l.discount > 0 ? `<tr><td colspan="4" class="muted r">disc ${qty(l.discountPct)}% −${money(l.discount)}</td></tr>` : ''}`,
        )
        .join('');

    const tax = taxRows.size
        ? `<hr><table><tr><th>GST%</th><th class="r">Taxable</th>${r.isInterstate ? '<th class="r">IGST</th>' : '<th class="r">CGST</th><th class="r">SGST</th>'}</tr>${[
              ...taxRows.entries(),
          ]
              .map(([rate, row]) => {
                  // Halve in paise so it rounds like PHP's round(tax / 2, 2) on the server receipt.
                  const half = Math.round(Math.round(row.tax * 100) / 2) / 100;
                  return `<tr><td>${rate}%</td><td class="r">${money(row.taxable)}</td>${r.isInterstate ? `<td class="r">${money(row.tax)}</td>` : `<td class="r">${money(half)}</td><td class="r">${money(row.tax - half)}</td>`}</tr>`;
              })
              .join('')}</table>`
        : '';

    return `<!DOCTYPE html><html><head><meta charset="utf-8"><title>${esc(r.number)}</title>
<style>
@page { size: ${width} auto; margin: 2mm; }
body { margin: 0; color: #111; font: ${r.store.receipt_width === 58 ? '11px' : '12px'}/1.35 ui-monospace, Menlo, Consolas, "Noto Sans Tamil", monospace; }
.paper { width: ${width}; margin: 0 auto; padding: 3mm; }
h1 { font-size: 1.35em; margin: 0; text-align: center; } .c { text-align: center; } .r { text-align: right; } .muted { color: #555; } .b { font-weight: 700; }
hr { border: 0; border-top: 1px dashed #000; margin: 4px 0; } table { width: 100%; border-collapse: collapse; } td, th { padding: 1px 0; vertical-align: top; }
th { text-align: left; border-bottom: 1px dashed #000; } .grand { font-size: 1.4em; font-weight: 800; }
.doc { display: inline-block; border: 1px solid #000; padding: 0 4px; margin: 3px 0; font-weight: 700; }
</style></head><body><div class="paper">
<h1>${esc(r.store.name)}</h1>${r.store.name_ta ? `<div class="c">${esc(r.store.name_ta)}</div>` : ''}
<div class="c muted">${esc(r.store.address)}${r.store.phone ? `<br>Ph: ${esc(r.store.phone)}` : ''}${r.store.gstin ? `<br>GSTIN: ${esc(r.store.gstin)}` : ''}</div>
${r.store.is_composition ? '<div class="c" style="font-size:.85em">Composition taxable person, not eligible to collect tax on supplies</div>' : ''}<div class="c"><span class="doc">${r.store.is_tax_invoice ? 'TAX INVOICE' : 'BILL OF SUPPLY'}</span></div>
<table><tr><td>Bill <span class="b">${esc(r.number)}</span></td><td class="r">${date}</td></tr>
<tr><td class="muted">Counter ${esc(r.counter)}${r.cashier ? ` · ${esc(r.cashier)}` : ''}</td><td class="r muted">${time}</td></tr>
${r.customer.name || r.customer.phone ? `<tr><td colspan="2">To: ${esc(r.customer.name ?? '')} ${esc(r.customer.phone ?? '')}</td></tr>` : ''}
${r.customer.gstin ? `<tr><td colspan="2">GSTIN: ${esc(r.customer.gstin)}</td></tr>` : ''}</table>
<table style="margin-top:4px"><thead><tr><th>Item</th><th class="r">Qty</th><th class="r">Rate</th><th class="r">Amt</th></tr></thead><tbody>${lines}</tbody></table>
<hr><table><tr><td>Items ${r.totals.items} · Qty ${qty(r.totals.qty)}</td><td class="r">${money(r.totals.gross)}</td></tr>
${r.totals.discount > 0 ? `<tr><td>Discount</td><td class="r">−${money(r.totals.discount)}</td></tr>` : ''}
${r.totals.roundOff !== 0 ? `<tr><td>Round off</td><td class="r">${money(r.totals.roundOff)}</td></tr>` : ''}
<tr class="grand"><td>TOTAL</td><td class="r">₹${money(r.totals.grandTotal)}</td></tr></table>${tax}
<hr><table>${r.payments.map((p) => `<tr><td>${esc(p.name)}</td><td class="r">${money(p.amount)}</td></tr>`).join('')}
${r.change > 0 ? `<tr><td>Cash given</td><td class="r">${money(r.tendered)}</td></tr><tr><td>Change</td><td class="r">${money(r.change)}</td></tr>` : ''}
${r.balance > 0 ? `<tr class="b"><td>BALANCE DUE</td><td class="r">₹${money(r.balance)}</td></tr>` : ''}</table>
<hr><div class="c">${esc(r.store.receipt_footer || 'Thank you! Visit again.')}</div><div class="c muted" style="font-size:.85em">Kallaa Billing</div>
</div><script>window.addEventListener('load', () => setTimeout(() => window.print(), 150));</script></body></html>`;
}

export function printReceipt(r: OfflineReceipt): void {
    const win = window.open('', '_blank', 'width=420,height=640');
    if (!win) return;
    win.document.open();
    win.document.write(receiptHtml(r));
    win.document.close();
}
