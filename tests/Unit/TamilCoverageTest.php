<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Every literal string passed to t() / __() in a shop-facing file must have a Tamil entry in lang/ta.json,
 * so a Tamil-speaking cashier never meets English halfway through a screen. The platform admin area is
 * English-only by design and is skipped, as are generated route helpers.
 */
class TamilCoverageTest extends TestCase
{
    public function test_every_shop_facing_string_has_a_tamil_translation(): void
    {
        $root = dirname(__DIR__, 2);
        /** @var array<string, string> $tamil */
        $tamil = json_decode((string) file_get_contents($root.'/lang/ta.json'), true, flags: JSON_THROW_ON_ERROR);

        $pattern = '/(?<![\w$.])(?:t|__|trans)\(\s*([\'"])((?:\\\\.|(?!\1).)*)\1/s';
        $missing = [];

        foreach (['resources/js', 'resources/views', 'app'] as $base) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$base, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($files as $file) {
                $path = str_replace('\\', '/', substr((string) $file, strlen($root) + 1));
                if (! preg_match('/\.(vue|ts|php)$/', $path) || str_ends_with($path, '.test.ts')
                    || preg_match('#/(admin|Admin|routes|actions|wayfinder)/#', $path)) {
                    continue;
                }

                preg_match_all($pattern, (string) file_get_contents((string) $file), $matches, PREG_SET_ORDER);
                foreach ($matches as $match) {
                    $key = str_replace(['\\\'', '\\"'], ['\'', '"'], $match[2]);
                    if (trim($key) !== '' && ! array_key_exists($key, $tamil)) {
                        $missing[] = $path.': '.$key;
                    }
                }
            }
        }

        $this->assertSame([], array_values(array_unique($missing)), 'Add these to lang/ta.json');
    }
}
