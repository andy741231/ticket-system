<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetAppContext;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class NewsletterMediaPageRouteTest extends TestCase
{
    public function test_media_page_route_requires_login_and_newsletter_manage(): void
    {
        $route = Route::getRoutes()->getByName('newsletter.media.page');

        $this->assertNotNull($route, 'Route newsletter.media.page is not registered.');
        $this->assertSame('newsletter/media', $route->uri());

        $middleware = $route->gatherMiddleware();
        $this->assertContains('auth', $middleware);
        $this->assertContains('verified', $middleware);
        $this->assertContains('perm:newsletter.manage', $middleware);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        // Both middleware query RBAC tables the in-memory test database lacks.
        $this->withoutMiddleware([SetAppContext::class, HandleInertiaRequests::class])
            ->get('/newsletter/media')
            ->assertRedirect(route('login'));
    }
}
