<?php

namespace Tests\Feature;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * How bootstrap/app.php answers Inertia requests that fail: saves and partial
 * reloads with an expired session get a real 401/419 (the frontend shows a
 * session-expired notice and keeps the page); page visits still go to the login
 * page; other errors on PUT/PATCH/DELETE redirect back with 303, not 302.
 */
class InertiaErrorResponseTest extends TestCase
{
    private const INERTIA = ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'];

    protected function setUp(): void
    {
        parent::setUp();
        // Throwaway routes without middleware: only the exception rendering is under test
        foreach (['get', 'post', 'put', 'patch', 'delete'] as $verb) {
            Route::{$verb}('/_test/csrf', fn () => throw new TokenMismatchException('CSRF token mismatch.'));
            Route::{$verb}('/_test/auth', fn () => throw new AuthenticationException);
            Route::{$verb}('/_test/boom', fn () => abort(403));
        }
    }

    public function test_expired_csrf_token_on_inertia_save_returns_419_not_a_redirect(): void
    {
        foreach (['post', 'put', 'patch', 'delete'] as $verb) {
            $this->{$verb}('/_test/csrf', [], self::INERTIA + ['Referer' => url('/newsletter/campaigns/9/edit')])
                ->assertStatus(419)
                ->assertJsonPath('type', 'session_expired');
        }
    }

    public function test_expired_login_on_inertia_save_returns_401(): void
    {
        foreach (['post', 'put', 'patch', 'delete'] as $verb) {
            $this->{$verb}('/_test/auth', [], self::INERTIA)->assertStatus(401)->assertJsonPath('type', 'authentication');
        }
    }

    public function test_expired_login_on_inertia_partial_reload_returns_401(): void
    {
        $this->get('/_test/auth', self::INERTIA + ['X-Inertia-Partial-Data' => 'campaign', 'X-Inertia-Partial-Component' => 'X'])
            ->assertStatus(401);
        $this->get('/_test/auth', self::INERTIA + ['X-Inertia-Partial-Except' => 'campaign', 'X-Inertia-Partial-Component' => 'X'])
            ->assertStatus(401);
    }

    public function test_expired_login_on_inertia_page_visit_still_redirects_to_login(): void
    {
        $this->get('/_test/auth', self::INERTIA)->assertRedirect(route('login'));
    }

    public function test_other_errors_redirect_back_with_303_after_put_patch_delete(): void
    {
        $back = url('/newsletter/campaigns/9/edit');
        foreach (['put', 'patch', 'delete'] as $verb) {
            $this->{$verb}('/_test/boom', [], self::INERTIA + ['Referer' => $back])
                ->assertStatus(303)->assertRedirect($back);
        }
        $this->post('/_test/boom', [], self::INERTIA + ['Referer' => $back])->assertStatus(302)->assertRedirect($back);
    }

    public function test_non_inertia_json_requests_get_419_with_session_message(): void
    {
        $this->postJson('/_test/csrf')->assertStatus(419)->assertJsonPath('type', 'session_expired');
    }
}
