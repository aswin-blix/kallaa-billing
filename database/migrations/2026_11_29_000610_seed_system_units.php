<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The shared unit list shops can switch on. Reference data, so it ships with the schema. */
return new class extends Migration
{
    public function up(): void
    {
        $units = [
            ['Pieces', 'எண்ணிக்கை', 'pcs', 'PCS', 0],
            ['Kilogram', 'கிலோ', 'kg', 'KG', 3],
            ['Gram', 'கிராம்', 'g', 'G', 0],
            ['Litre', 'லிட்டர்', 'L', 'LTR', 3],
            ['Millilitre', 'மில்லி', 'ml', 'ML', 0],
            ['Box', 'பெட்டி', 'box', 'BOX', 0],
            ['Packet', 'பாக்கெட்', 'pkt', 'PKT', 0],
            ['Dozen', 'டஜன்', 'dz', 'DZ', 0],
            ['Bag', 'மூட்டை', 'bag', 'BAG', 0],
            ['Bottle', 'பாட்டில்', 'btl', 'BTL', 0],
            ['Bundle', 'கட்டு', 'bdl', 'BDL', 0],
            ['Metre', 'மீட்டர்', 'm', 'MTR', 2],
            ['Tin', 'டின்', 'tin', 'TIN', 0],
            ['Strip', 'ஸ்ட்ரிப்', 'strip', 'STRIP', 0],
        ];

        foreach ($units as $sort => [$name, $nameTa, $short, $code, $decimals]) {
            DB::table('system_units')->insert([
                'name' => $name,
                'name_ta' => $nameTa,
                'short_name' => $short,
                'code' => $code,
                'decimals' => $decimals,
                'sort' => $sort,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('system_units')->delete();
    }
};
