<?php

namespace Tests\Concerns;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RequirePermission;
use App\Http\Middleware\SetAppContext;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Minimal schema for newsletter image library tests on the default
 * (sqlite :memory:) connection. Use from a Tests\TestCase subclass.
 */
trait BuildsNewsletterMediaSchema
{
    protected function createNewsletterBaseTables(): void
    {
        if (! Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $t) {
                $t->id();
                $t->string('first_name')->nullable();
                $t->string('last_name')->nullable();
                $t->string('username')->nullable();
                $t->string('email');
                $t->string('password')->nullable();
                $t->rememberToken();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('newsletter_campaigns')) {
            Schema::create('newsletter_campaigns', function (Blueprint $t) {
                $t->id();
                $t->string('name');
                $t->string('subject')->nullable();
                $t->string('status')->default('draft');
                $t->string('send_type')->nullable();
                $t->longText('content')->nullable();
                $t->longText('html_content')->nullable();
                $t->timestamp('sent_at')->nullable();
                $t->integer('sent_count')->default(0);
                $t->boolean('time_capsule')->default(false);
                $t->unsignedBigInteger('created_by')->nullable();
                $t->text('metadata')->nullable();
                $t->text('recurring_config')->nullable();
                $t->timestamp('scheduled_at')->nullable();
                $t->unsignedBigInteger('template_id')->nullable();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('newsletter_templates')) {
            Schema::create('newsletter_templates', function (Blueprint $t) {
                $t->id();
                $t->string('name');
                $t->longText('content')->nullable();
                $t->longText('html_content')->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->boolean('is_default')->default(false);
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('newsletter_scheduled_sends')) {
            Schema::create('newsletter_scheduled_sends', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('campaign_id');
                $t->unsignedBigInteger('subscriber_id')->nullable();
                $t->string('status')->default('pending');
                $t->timestamp('scheduled_at')->nullable();
                $t->timestamp('sent_at')->nullable();
                $t->timestamps();
            });
        }
    }

    /** Runs the real migration so tests never drift from it. */
    protected function createMediaTables(): void
    {
        if (! Schema::hasTable('newsletter_media')) {
            (require base_path('database/migrations/2026_12_02_000001_create_newsletter_media_library_tables.php'))->up();
        }
    }

    protected function createRbacTables(): void
    {
        Schema::create('apps', function (Blueprint $t) {
            $t->id();
            $t->string('slug')->unique();
            $t->string('name');
            $t->timestamps();
        });
        Schema::create('permissions', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('key')->nullable();
            $t->string('description')->nullable();
            $t->string('guard_name');
            $t->boolean('is_mutable')->default(true);
            $t->timestamps();
        });
        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('team_id')->nullable();
            $t->string('name');
            $t->string('slug')->nullable();
            $t->string('description')->nullable();
            $t->string('guard_name');
            $t->boolean('is_mutable')->default(true);
            $t->timestamps();
        });
        Schema::create('model_has_roles', function (Blueprint $t) {
            $t->unsignedBigInteger('role_id');
            $t->string('model_type');
            $t->unsignedBigInteger('model_id');
            $t->unsignedBigInteger('team_id')->nullable();
        });
        Schema::create('model_has_permissions', function (Blueprint $t) {
            $t->unsignedBigInteger('permission_id');
            $t->string('model_type');
            $t->unsignedBigInteger('model_id');
            $t->unsignedBigInteger('team_id')->nullable();
        });
        Schema::create('role_has_permissions', function (Blueprint $t) {
            $t->unsignedBigInteger('permission_id');
            $t->unsignedBigInteger('role_id');
        });
        Schema::create('user_permission_overrides', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('permission_id');
            $t->unsignedBigInteger('team_id')->nullable();
            $t->string('effect');
            $t->string('reason')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
    }

    protected function makeUser(int $id = 1): User
    {
        if (! DB::table('users')->where('id', $id)->exists()) {
            DB::table('users')->insert([
                'id' => $id,
                'first_name' => 'Test',
                'last_name' => 'User '.$id,
                'username' => 'user'.$id,
                'email' => "user{$id}@example.test",
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return User::query()->findOrFail($id);
    }

    /**
     * GD-generated image bytes as an UploadedFile.
     *
     * @param  array{0:int,1:int,2:int,3:int}  $rgba  r, g, b, GD alpha (0 opaque .. 127 transparent)
     */
    protected function makeImage(int $w, int $h, string $type = 'jpg', array $rgba = [255, 255, 255, 0], ?string $name = null): UploadedFile
    {
        $im = imagecreatetruecolor($w, $h);
        if ($type === 'png') {
            imagealphablending($im, false);
            imagesavealpha($im, true);
        }
        imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, imagecolorallocatealpha($im, $rgba[0], $rgba[1], $rgba[2], $rgba[3] ?? 0));

        return UploadedFile::fake()->createWithContent($name ?? "image.$type", $this->gdBytes($im, $type));
    }

    protected function gdBytes(\GdImage $im, string $type): string
    {
        ob_start();
        match ($type) {
            'png' => imagepng($im),
            'gif' => imagegif($im),
            'webp' => imagewebp($im),
            default => imagejpeg($im, null, 90),
        };

        return (string) ob_get_clean();
    }

    /** Signed-in user with only CSRF, Inertia, app context and permission middleware disabled. */
    protected function actingAsLibraryUser(int $id = 1): static
    {
        return $this->withoutMiddleware([
            ValidateCsrfToken::class,
            HandleInertiaRequests::class,
            SetAppContext::class,
            RequirePermission::class,
        ])->actingAs($this->makeUser($id));
    }
}
