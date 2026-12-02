<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Services\PermissionService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\BuildsNewsletterMediaSchema;
use Tests\TestCase;

/**
 * Runs the real SetAppContext + RequirePermission chain against seeded RBAC
 * tables (only CSRF and Inertia sharing are disabled).
 */
class NewsletterMediaPermissionTest extends TestCase
{
    use BuildsNewsletterMediaSchema;

    private const NEWSLETTER = 4;

    private const TICKETS = 2;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->createNewsletterBaseTables();
        $this->createMediaTables();
        $this->createRbacTables();

        $now = now();
        DB::table('apps')->insert([
            ['id' => self::TICKETS, 'slug' => 'tickets', 'name' => 'Tickets', 'created_at' => $now, 'updated_at' => $now],
            ['id' => self::NEWSLETTER, 'slug' => 'newsletter', 'name' => 'Newsletter', 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('permissions')->insert(['id' => 1, 'name' => 'newsletter.manage', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('roles')->insert([
            ['id' => 1, 'team_id' => self::NEWSLETTER, 'name' => 'newsletter admin', 'slug' => 'admin', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'team_id' => self::TICKETS, 'name' => 'tickets admin', 'slug' => 'admin', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 3, 'team_id' => null, 'name' => 'super_admin', 'slug' => 'super_admin', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now],
        ]);
        // The tickets role also carries the permission: a cross-team leak check.
        DB::table('role_has_permissions')->insert([
            ['permission_id' => 1, 'role_id' => 1],
            ['permission_id' => 1, 'role_id' => 2],
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->withoutMiddleware([ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function userWithRole(int $userId, ?int $roleId, ?int $teamId): User
    {
        $user = $this->makeUser($userId);
        if ($roleId !== null) {
            DB::table('model_has_roles')->insert([
                'role_id' => $roleId, 'model_type' => User::class, 'model_id' => $userId, 'team_id' => $teamId,
            ]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    public function test_user_without_roles_is_forbidden(): void
    {
        $this->actingAs($this->userWithRole(10, null, null))
            ->getJson('/api/newsletter/media')->assertStatus(403)->assertJsonPath('message', 'Forbidden');
    }

    public function test_newsletter_admin_in_the_newsletter_team_is_allowed(): void
    {
        $this->actingAs($this->userWithRole(11, 1, self::NEWSLETTER))
            ->getJson('/api/newsletter/media')->assertOk()->assertJsonPath('data', []);
        $this->actingAs($this->userWithRole(11, null, null))
            ->getJson('/api/newsletter/media/folders')->assertOk();
    }

    public function test_permission_in_another_team_does_not_leak(): void
    {
        $this->actingAs($this->userWithRole(12, 2, self::TICKETS))
            ->getJson('/api/newsletter/media')->assertStatus(403)->assertJsonPath('message', 'Forbidden');
    }

    public function test_super_admin_is_allowed(): void
    {
        $this->actingAs($this->userWithRole(13, 3, null))
            ->getJson('/api/newsletter/media')->assertOk();
    }

    public function test_deny_override_wins_over_the_role(): void
    {
        $user = $this->userWithRole(14, 1, self::NEWSLETTER);
        $this->actingAs($user)->getJson('/api/newsletter/media')->assertOk();

        DB::table('user_permission_overrides')->insert([
            'user_id' => 14, 'permission_id' => 1, 'team_id' => self::NEWSLETTER, 'effect' => 'deny',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        app(PermissionService::class)->flushUserCache(14);

        $this->actingAs($user)->getJson('/api/newsletter/media')->assertStatus(403)->assertJsonPath('message', 'Forbidden');
    }
}
