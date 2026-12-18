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
        Schema::create('refresh_attempts', function (Blueprint $table) {
            $table->id();
            $table->uuid('refresh_id')->index();
            $table->foreignId('profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('job_uuid', 64)->nullable();
            $table->string('handler', 16);
            $table->unsignedSmallInteger('attempt');
            $table->string('outcome', 32)->index();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedBigInteger('revision')->nullable();
            $table->unsignedBigInteger('likes')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->unsignedInteger('queue_wait_ms')->nullable();
            $table->string('message', 512)->nullable();
            $table->string('run_tag', 64)->nullable()->index();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('refresh_attempts');
    }
};
