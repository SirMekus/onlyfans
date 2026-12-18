<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('username')->unique();
            $table->unsignedBigInteger('upstream_id')->nullable();
            $table->string('name')->nullable();
            $table->text('about')->nullable();
            $table->string('avatar_url', 1024)->nullable();
            $table->unsignedBigInteger('likes')->nullable();
            $table->unsignedInteger('posts_count')->nullable();
            $table->unsignedInteger('photos_count')->nullable();
            $table->unsignedInteger('videos_count')->nullable();
            $table->unsignedInteger('subscribers_count')->nullable();
            $table->json('data')->nullable();
            $table->unsignedBigInteger('revision')->nullable();

            $table->timestamp('last_attempted_at')->nullable();
            $table->timestamp('last_succeeded_at')->nullable();
            $table->timestamp('last_failed_at')->nullable();
            $table->string('last_failure_reason', 64)->nullable();
            $table->string('last_failure_message', 1024)->nullable();
            $table->unsignedSmallInteger('last_failure_status')->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);

            $table->timestamp('next_refresh_at')->nullable()->index();
            $table->uuid('pending_refresh_id')->nullable();
            $table->timestamp('refresh_queued_at')->nullable()->index();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('profiles');
    }
};
