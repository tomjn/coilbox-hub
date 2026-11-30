<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class ErrorPagesTest extends TestCase
{
    public function test_an_unknown_address_shows_the_hub_404_page(): void
    {
        $this->get('/no-such-page')
            ->assertNotFound()
            ->assertSee('Page not found')
            ->assertSee('Skip to content')
            ->assertSee('href="/gallery"', false)
            ->assertSee('<meta name="robots" content="noindex">', false);
    }

    public function test_the_404_page_keeps_the_visitor_signed_in(): void
    {
        $this->withSession(['nav' => ['id' => 'user-1', 'name' => 'Test reviewer', 'moderation' => 'none']])
            ->get('/no-such-page')
            ->assertNotFound()
            ->assertSee('Test reviewer');
    }

    public function test_the_sign_in_button_on_the_404_page_carries_a_csrf_token(): void
    {
        $html = $this->get('/no-such-page')->getContent();

        $this->assertMatchesRegularExpression('#<input type="hidden" name="_token" value="[^"]+"#', $html);
    }

    public function test_a_post_to_an_unknown_address_is_still_a_404(): void
    {
        // The CSRF check skips itself under the testing environment, so this turns it on.
        $this->app['env'] = 'production';

        $this->post('/no-such-page')->assertNotFound();
    }

    public function test_a_wrong_method_on_a_known_address_is_still_a_405(): void
    {
        $this->get('/auth/signout')->assertStatus(405)->assertHeader('Allow', 'POST');
    }

    public function test_an_options_request_on_a_known_address_still_lists_its_methods(): void
    {
        $this->call('OPTIONS', '/auth/signout')->assertOk()->assertHeader('Allow', 'POST');
    }

    public function test_an_unknown_api_address_keeps_its_json_404(): void
    {
        $this->getJson('/api/v1/no-such-thing')
            ->assertNotFound()
            ->assertExactJson(['error' => 'Not found.']);
    }

    public function test_a_server_error_shows_the_hub_page_without_the_error_message(): void
    {
        config(['app.debug' => false]);
        Route::middleware('web')->get('/test-broken', fn () => throw new RuntimeException('secret database detail'));

        $this->get('/test-broken')
            ->assertStatus(500)
            ->assertSee('Something went wrong')
            ->assertSee('Coilbox Hub')
            ->assertDontSee('secret database detail')
            ->assertDontSee('action="/auth/signin"', false);
    }

    public function test_a_server_error_from_abort_shows_its_message(): void
    {
        config(['app.debug' => false]);
        Route::middleware('web')->get('/test-abort', fn () => abort(500, 'Could not read your account. Reload the page to try again.'));

        $this->get('/test-abort')
            ->assertStatus(500)
            ->assertSee('Could not read your account. Reload the page to try again.');
    }

    public function test_an_expired_form_says_so_and_links_back(): void
    {
        config(['app.debug' => false]);
        Route::middleware('web')->post('/test-form', fn () => abort(419));

        $this->from('/account')->post('/test-form')
            ->assertStatus(419)
            ->assertSee('This form has expired')
            ->assertSee('href="http://localhost/account"', false);
    }

    public function test_an_expired_form_never_links_back_to_another_site(): void
    {
        config(['app.debug' => false]);
        Route::middleware('web')->post('/test-form', fn () => abort(419));

        foreach (['https://evil.example/phish', '//evil.example/phish', 'javascript:alert(1)', 'http://localhost.evil.example/'] as $referer) {
            $html = $this->withHeader('referer', $referer)->post('/test-form')->assertStatus(419)->getContent();

            // Laravel reads a referer that is not a URL as a path on the hub, which is safe to link.
            $this->assertMatchesRegularExpression('#<a href="(/|http://localhost/[^"]*)" class="[^"]*">Go back to the form</a>#', $html, $referer);
            $this->assertStringNotContainsString('evil.example', $html, $referer);
            $this->assertStringNotContainsString('href="javascript:', $html, $referer);
        }
    }

    public function test_a_wrong_method_on_an_api_address_keeps_its_json_405(): void
    {
        $this->getJson('/api/v1/auth/token')
            ->assertStatus(405)
            ->assertExactJson(['error' => 'The GET method is not supported for route api/v1/auth/token. Supported methods: POST, OPTIONS.']);
    }
}
