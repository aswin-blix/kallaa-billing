<?php

namespace App\Support\Gst;

use App\Support\Reports\Column;

/**
 * The GST figures as plain tables (a key, a title, columns and rows), used for the screen and for
 * the Excel workbook alike.
 */
class GstSheets
{
    /**
     * @param  array<string, mixed>  $g1
     * @return list<GstSheet>
     */
    public function gstr1(array $g1): array
    {
        $documentRows = function (array $documents): array {
            $rows = [];
            foreach ($documents as $d) {
                foreach ($d['rates'] === [] ? [['rate' => '0.00', 'taxable' => $d['exempt'], 'igst' => '0.00', 'cgst' => '0.00', 'sgst' => '0.00']] : $d['rates'] as $i => $r) {
                    $rows[] = [
                        'gstin' => $d['gstin'], 'customer' => $d['customer'], 'number' => $d['number'], 'date' => $d['date'],
                        'bill' => $d['bill_number'], 'value' => $i === 0 ? $d['value'] : null, 'pos' => $d['pos'],
                        'rate' => $r['rate'], 'taxable' => $r['taxable'], 'igst' => $r['igst'], 'cgst' => $r['cgst'], 'sgst' => $r['sgst'],
                    ];
                }
            }

            return $rows;
        };
        $taxColumns = [Column::pct('rate', 'GST %'), Column::money('taxable', 'Taxable'), Column::money('igst', 'IGST'), Column::money('cgst', 'CGST'), Column::money('sgst', 'SGST')];
        $hsnColumns = [Column::text('hsn', 'HSN'), Column::text('uqc', 'Unit'), Column::pct('rate', 'GST %'), Column::qty('qty', 'Qty', false), Column::money('taxable', 'Taxable'), Column::money('igst', 'IGST'), Column::money('cgst', 'CGST'), Column::money('sgst', 'SGST'), Column::money('total', 'Total value')];

        $exempt = [];
        foreach (['b2b_inter' => 'To GST customers in other states', 'b2b_intra' => 'To GST customers in your state', 'b2c_intra' => 'To other customers'] as $key => $label) {
            $exempt[] = ['type' => __($label), 'value' => $g1['exempt'][$key]];
        }

        $docs = [];
        foreach ($g1['docs'] as $d) {
            $docs[] = [...$d, 'nature' => __($d['nature'] === 'invoice' ? 'Tax invoices' : 'Credit notes')];
        }

        return [
            new GstSheet('b2b', 'Bills to GST customers (B2B)', 'GSTR-1 table 4A. One line for each GST rate on a bill.',
                [Column::text('gstin', 'GSTIN'), Column::text('customer', 'Customer'), Column::text('number', 'Bill no'), Column::date('date', 'Date'), Column::money('value', 'Bill value'), Column::text('pos', 'State code'), ...$taxColumns],
                $documentRows($g1['b2b'])),
            new GstSheet('b2cs', 'Other sales by GST rate (B2C)', 'GSTR-1 table 7. Sales to customers without a GSTIN, less this period\'s credit notes for such bills.',
                [Column::text('pos', 'State code'), Column::pct('rate', 'GST %'), Column::money('taxable', 'Taxable'), Column::money('cgst', 'CGST'), Column::money('sgst', 'SGST')],
                $g1['b2cs']),
            new GstSheet('cdnr', 'Credit notes to GST customers', 'GSTR-1 table 9B. Bills cancelled after their month.',
                [Column::text('gstin', 'GSTIN'), Column::text('customer', 'Customer'), Column::text('number', 'Credit note no'), Column::date('date', 'Date'), Column::text('bill', 'Against bill'), Column::money('value', 'Bill value'), Column::text('pos', 'State code'), ...$taxColumns],
                $documentRows($g1['cdnr'])),
            new GstSheet('exempt', 'Sales without GST (0%)', 'GSTR-1 table 8. Shown as exempt; if some of these goods are "nil rated", move that part on the portal (the tax is nil either way).',
                [Column::text('type', 'Type'), Column::money('value', 'Value')],
                $exempt),
            new GstSheet('hsn_b2b', 'HSN summary: GST customers', 'GSTR-1 table 12 (B2B).', $hsnColumns, $g1['hsn_b2b']),
            new GstSheet('hsn_b2c', 'HSN summary: other customers', 'GSTR-1 table 12 (B2C).', $hsnColumns, $g1['hsn_b2c']),
            new GstSheet('docs', 'Documents issued', 'GSTR-1 table 13. "Cancelled" counts bills cancelled in the same month and numbers never used.',
                [Column::text('nature', 'Document'), Column::text('from', 'From no'), Column::text('to', 'To no'), Column::int('total', 'Numbers'), Column::int('cancelled', 'Cancelled'), Column::int('net', 'Issued')],
                $docs),
        ];
    }

    /**
     * @param  array<string, mixed>  $g3b
     */
    public function gstr3b(array $g3b): GstSheet
    {
        $row = fn (string $label, array $v, ?string $taxable = null) => ['line' => __($label), 'taxable' => $taxable, 'igst' => $v['igst'], 'cgst' => $v['cgst'], 'sgst' => $v['sgst'], 'total' => $v['total']];

        return new GstSheet('gstr3b', 'GSTR-3B worksheet', null,
            [Column::text('line', 'Line'), Column::money('taxable', 'Taxable', false), Column::money('igst', 'IGST', false), Column::money('cgst', 'CGST', false), Column::money('sgst', 'SGST', false), Column::money('total', 'Total', false)],
            [
                $row('3.1(a) Tax on sales', $g3b['outward'], $g3b['outward']['taxable']),
                ['line' => __('3.1(c) Sales without GST'), 'taxable' => $g3b['exempt'], 'igst' => null, 'cgst' => null, 'sgst' => null, 'total' => null],
                $row($g3b['credit']['source'] === '2b' ? '4(A)(5) Input tax credit as per GSTR-2B' : '4(A)(5) Input tax credit as per purchase entries (GSTR-2B not uploaded)', $g3b['credit']),
                $row('6.1 Tax to pay in cash', $g3b['payable']),
                $row('Credit left over for next month', $g3b['credit_left']),
            ],
            false,
        );
    }

    /**
     * @param  array<string, mixed>  $itc  from ItcMatcher::forPeriod()
     * @return list<GstSheet>
     */
    public function itc(array $itc): array
    {
        $labels = ['matched' => 'Matched', 'differs' => 'Tax differs', 'only_2b' => 'Not in purchases', 'only_books' => 'Not in GSTR-2B', 'no_gstin' => 'Supplier has no GSTIN', 'note' => 'Credit / debit note'];
        $documents = ['I' => 'Invoice', 'C' => 'Credit note', 'D' => 'Debit note'];
        $rows = [];
        foreach ($itc['rows'] as $r) {
            $rows[] = [...$r, 'status' => __($labels[$r['status']] ?? 'Matched'), 'doc' => __($documents[$r['doc_type']] ?? 'Invoice'), 'claim' => __(! $r['no_itc'] && $r['itc_available'] ? 'Yes' : 'No')];
        }

        return [
            new GstSheet('itc', 'Input credit match', null,
                [Column::text('status', 'Status'), Column::text('supplier', 'Supplier'), Column::text('gstin', 'GSTIN'), Column::text('doc', 'Document'), Column::text('number', 'Number'), Column::date('date', 'Date'), Column::money('taxable', 'Taxable'), Column::money('tax_2b', 'Tax in GSTR-2B'), Column::money('tax_books', 'Tax in purchases'), Column::text('claim', 'Credit'), Column::text('purchase_number', 'Purchase no')],
                $rows),
            new GstSheet('unpaid', 'Supplier bills unpaid near 180 days', null,
                [Column::text('supplier', 'Supplier'), Column::text('invoice_no', 'Supplier bill no'), Column::text('number', 'Purchase no'), Column::date('date', 'Date'), Column::int('days', 'Days', false), Column::money('unpaid', 'Unpaid'), Column::money('credit_at_risk', 'Credit to pay back')],
                $itc['unpaid']),
        ];
    }
}
