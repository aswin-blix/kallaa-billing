<?php

namespace App\Support\Numbering;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Short readable codes per account: P-0001, CAT-001, C-0001. Users may type
 * their own code; generated codes skip any number already taken.
 */
class AccountCodes
{
    /** @var array<string, array{prefix: string, pad: int}> */
    public const KINDS = [
        'product' => ['prefix' => 'P-', 'pad' => 4],
        'category' => ['prefix' => 'CAT-', 'pad' => 3],
        'brand' => ['prefix' => 'BR-', 'pad' => 3],
        'customer' => ['prefix' => 'C-', 'pad' => 4],
        'supplier' => ['prefix' => 'S-', 'pad' => 4],
    ];

    /** @param class-string<Model> $modelClass */
    public function next(string $kind, string $accountId, string $modelClass): string
    {
        ['prefix' => $prefix, 'pad' => $pad] = self::KINDS[$kind];

        for ($attempt = 0; $attempt < 1000; $attempt++) {
            $number = (int) DB::selectOne(
                <<<'SQL'
INSERT INTO code_sequences (account_id, kind, next_number) VALUES (?, ?, 2)
ON CONFLICT (account_id, kind) DO UPDATE SET next_number = code_sequences.next_number + 1
RETURNING next_number - 1 AS issued
SQL,
                [$accountId, $kind],
            )->issued;

            $code = $prefix.str_pad((string) $number, $pad, '0', STR_PAD_LEFT);

            if (! $modelClass::query()->where('account_id', $accountId)->where('code', $code)->exists()) {
                return $code;
            }
        }

        return $prefix.strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
    }

    /** What the next generated code will probably be, for form placeholders. */
    public function peek(string $kind, string $accountId): string
    {
        ['prefix' => $prefix, 'pad' => $pad] = self::KINDS[$kind];
        $next = (int) (DB::table('code_sequences')->where('account_id', $accountId)->where('kind', $kind)->value('next_number') ?? 1);

        return $prefix.str_pad((string) $next, $pad, '0', STR_PAD_LEFT);
    }
}
