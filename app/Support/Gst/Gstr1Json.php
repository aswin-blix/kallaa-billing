<?php

namespace App\Support\Gst;

/**
 * GSTR-1 in the JSON layout the GST portal takes under Returns → "Prepare offline" → upload
 * (the same file the department's Returns Offline Tool writes).
 *
 * Layout followed: gstin, fp (MMYYYY), b2b, b2cs, cdnr, nil, hsn (hsn_b2b / hsn_b2c, as required since
 * the May 2025 return period) and doc_issue. The portal checks the file when it is uploaded and shows
 * an error report if a field is not accepted.
 */
class Gstr1Json
{
    public const VERSION = 'GST3.2.2';

    /**
     * @param  array<string, mixed>  $g1  from Gstr1Builder::build()
     * @return array<string, mixed>
     */
    public function make(array $g1, GstScope $scope, GstPeriod $period): array
    {
        $json = [
            'gstin' => Gstin::normalise($scope->store->gstin),
            'fp' => $period->portalCode(),
            'version' => self::VERSION,
            'hash' => 'hash',
        ];

        if ($g1['b2b'] !== []) {
            $json['b2b'] = $this->byCustomer($g1['b2b'], 'inv', fn (array $d) => [
                'inum' => $d['number'],
                'idt' => self::date($d['date']),
                'val' => self::n($d['value']),
                'pos' => $d['pos'],
                'rchrg' => 'N',
                'inv_typ' => 'R',
                'itms' => self::items($d['rates'], $d['interstate']),
            ]);
        }

        if ($g1['b2cs'] !== []) {
            $json['b2cs'] = array_map(fn (array $r) => [
                'sply_ty' => 'INTRA',
                'rt' => self::n($r['rate']),
                'typ' => 'OE',
                'pos' => $r['pos'],
                'txval' => self::n($r['taxable']),
                'camt' => self::n($r['cgst']),
                'samt' => self::n($r['sgst']),
                'csamt' => 0,
            ], $g1['b2cs']);
        }

        if ($g1['cdnr'] !== []) {
            $json['cdnr'] = $this->byCustomer($g1['cdnr'], 'nt', fn (array $d) => [
                'ntty' => 'C',
                'nt_num' => $d['number'],
                'nt_dt' => self::date($d['date']),
                'val' => self::n($d['value']),
                'pos' => $d['pos'],
                'rchrg' => 'N',
                'inv_typ' => 'R',
                'itms' => self::items($d['rates'], $d['interstate']),
            ]);
        }

        $nil = [];
        foreach (['INTRB2B' => 'b2b_inter', 'INTRAB2B' => 'b2b_intra', 'INTRAB2C' => 'b2c_intra'] as $type => $key) {
            if (bccomp($g1['exempt'][$key], '0', 2) !== 0) {
                $nil[] = ['sply_ty' => $type, 'expt_amt' => self::n($g1['exempt'][$key]), 'nil_amt' => 0, 'ngsup_amt' => 0];
            }
        }
        if ($nil !== []) {
            $json['nil'] = ['inv' => $nil];
        }

        $hsn = [];
        foreach (['hsn_b2b', 'hsn_b2c'] as $side) {
            foreach (array_values($g1[$side]) as $i => $r) {
                $hsn[$side][] = [
                    'num' => $i + 1,
                    'hsn_sc' => $r['hsn'],
                    'uqc' => $r['uqc'],
                    'qty' => (float) $r['qty'],
                    'rt' => self::n($r['rate']),
                    'txval' => self::n($r['taxable']),
                    'iamt' => self::n($r['igst']),
                    'camt' => self::n($r['cgst']),
                    'samt' => self::n($r['sgst']),
                    'csamt' => 0,
                ];
            }
        }
        if ($hsn !== []) {
            $json['hsn'] = $hsn;
        }

        // Nature of document: 1 = invoices for outward supply, 5 = credit notes.
        $docs = [];
        foreach (['invoice' => 1, 'credit_note' => 5] as $nature => $code) {
            $rows = array_values(array_filter($g1['docs'], fn (array $d) => $d['nature'] === $nature));
            if ($rows !== []) {
                $docs[] = ['doc_num' => $code, 'docs' => array_map(fn (array $d, int $i) => [
                    'num' => $i + 1,
                    'from' => $d['from'],
                    'to' => $d['to'],
                    'totnum' => $d['total'],
                    'cancel' => $d['cancelled'],
                    'net_issue' => $d['net'],
                ], $rows, array_keys($rows))];
            }
        }
        if ($docs !== []) {
            $json['doc_issue'] = ['doc_det' => $docs];
        }

        return $json;
    }

    /**
     * @param  list<array<string, mixed>>  $documents
     * @param  callable(array<string, mixed>): array<string, mixed>  $map
     * @return list<array<string, mixed>>
     */
    private function byCustomer(array $documents, string $listKey, callable $map): array
    {
        $grouped = [];
        foreach ($documents as $document) {
            if ($document['rates'] === []) {
                continue; // only 0% lines: reported under exempt supplies instead
            }
            $grouped[$document['gstin']][] = $map($document);
        }

        $out = [];
        foreach ($grouped as $gstin => $list) {
            $out[] = ['ctin' => (string) $gstin, $listKey => $list];
        }

        return $out;
    }

    /**
     * @param  list<array<string, string>>  $rates
     * @return list<array<string, mixed>>
     */
    private static function items(array $rates, bool $interstate): array
    {
        return array_map(function (array $r) use ($interstate): array {
            $detail = ['txval' => self::n($r['taxable']), 'rt' => self::n($r['rate'])];
            $detail += $interstate ? ['iamt' => self::n($r['igst'])] : ['camt' => self::n($r['cgst']), 'samt' => self::n($r['sgst'])];
            $detail['csamt'] = 0;

            // Item number as the offline tool writes it: rate × 100 + 1 (5% → 501).
            return ['num' => (int) round((float) $r['rate'] * 100) + 1, 'itm_det' => $detail];
        }, $rates);
    }

    private static function n(string $value): float|int
    {
        $float = (float) $value;

        return $float == (int) $float ? (int) $float : $float;
    }

    private static function date(string $ymd): string
    {
        return date('d-m-Y', (int) strtotime(substr($ymd, 0, 10)));
    }
}
