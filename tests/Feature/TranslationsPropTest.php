<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class TranslationsPropTest extends TestCase
{
    use BuildsStores, RefreshDatabase;

    public function test_the_tamil_list_is_sent_once_and_again_only_for_another_language(): void
    {
        $store = $this->storeWithLicence();
        $manager = $this->staffMember($store, User::ROLE_MANAGER, ['locale' => 'ta']);

        // First (full) page load: the list comes with a once-key the client keeps.
        $first = $this->actingAs($manager)->get(route('dashboard'));
        $page = $first->viewData('page');
        $this->assertSame('அளவு', $page['props']['translations']['Unit']);
        $key = array_key_first($page['onceProps']);
        $this->assertStringStartsWith('translations-ta-', $key);

        // Next visit from the app, which says it already has that list: not sent again.
        $headers = [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
            'X-Inertia-Except-Once-Props' => $key,
        ];
        $next = $this->withHeaders($headers)->get(route('dashboard'))->assertOk();
        $this->assertArrayNotHasKey('translations', $next->json('props'));

        // After switching to English the key no longer matches, so the (empty) English list is sent.
        $this->asSystem(fn () => $manager->update(['locale' => 'en']));
        $english = $this->withHeaders($headers)->get(route('dashboard'))->assertOk();
        $this->assertSame([], $english->json('props.translations'));
    }
}
