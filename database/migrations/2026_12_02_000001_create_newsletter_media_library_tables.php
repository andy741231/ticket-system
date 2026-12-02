<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('newsletter_media_folders', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name', 80);
            $table->boolean('is_default')->default(false);
            $table->string('source_ref', 40)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique('name', 'nl_media_folders_name_uq');
            $table->unique('source_ref', 'nl_media_folders_ref_uq');
            $table->foreign('created_by', 'nl_media_folders_created_by_fk')
                ->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('newsletter_media', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('folder_id')->nullable();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('name', 160);
            $table->string('disk', 20)->default('public');
            $table->string('path', 500);
            $table->char('path_hash', 40);
            $table->string('mime', 50);
            $table->unsignedBigInteger('size');
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->string('source', 16)->default('upload');
            $table->string('variant_key', 40)->nullable();
            $table->json('variant_settings')->nullable();
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->timestamps();

            $table->unique('path_hash', 'nl_media_path_uq');
            $table->unique(['parent_id', 'variant_key'], 'nl_media_variant_uq');
            $table->index(['folder_id', 'parent_id'], 'nl_media_folder_idx');
            $table->foreign('folder_id', 'nl_media_folder_fk')
                ->references('id')->on('newsletter_media_folders')->nullOnDelete();
            $table->foreign('parent_id', 'nl_media_parent_fk')
                ->references('id')->on('newsletter_media')->cascadeOnDelete();
            $table->foreign('uploaded_by', 'nl_media_uploaded_by_fk')
                ->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('newsletter_media_usages', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('media_id');
            $table->string('usable_type', 16);
            $table->unsignedBigInteger('usable_id');
            $table->string('usable_name', 255)->nullable();
            $table->boolean('sent')->default(false);
            $table->timestamps();

            $table->unique(['media_id', 'usable_type', 'usable_id'], 'nl_media_usage_uq');
            $table->index(['usable_type', 'usable_id'], 'nl_media_usage_owner_idx');
            $table->foreign('media_id', 'nl_media_usage_media_fk')
                ->references('id')->on('newsletter_media')->cascadeOnDelete();
        });

        Schema::create('newsletter_media_settings', function (Blueprint $table) {
            $table->string('key', 64)->primary();
            $table->text('value')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('newsletter_media_settings');
        Schema::dropIfExists('newsletter_media_usages');
        Schema::dropIfExists('newsletter_media');
        Schema::dropIfExists('newsletter_media_folders');
    }
};
