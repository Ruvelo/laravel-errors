<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cron monitors (each scheduled task's runs, and the scheduler's own
 * heartbeat) and what visitors wrote on the error page (feedback).
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('errors.connection');
    }

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());

        if (! $schema->hasTable('error_monitors')) {
            $schema->create('error_monitors', function (Blueprint $table) {
                $table->id();
                $table->string('key', 40)->unique();
                $table->string('name', 190);
                $table->string('expression', 64)->nullable();
                $table->string('status', 16)->nullable();
                $table->timestamp('last_started_at')->nullable();
                $table->timestamp('last_finished_at')->nullable();
                $table->unsignedInteger('last_duration_ms')->nullable();
                $table->timestamp('next_due_at')->nullable();
                $table->unsignedInteger('failures')->default(0);
                $table->string('alerted', 16)->nullable();
                $table->json('runs')->nullable();
                $table->timestamps();
            });
        }

        if (! $schema->hasTable('error_feedback')) {
            $schema->create('error_feedback', function (Blueprint $table) {
                $table->id();
                $table->foreignId('issue_id')->constrained('error_issues')->cascadeOnDelete();
                $table->string('name', 120)->nullable();
                $table->string('email', 190)->nullable();
                $table->text('comments');
                $table->string('url', 500)->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index(['issue_id', 'id']);
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->dropIfExists('error_feedback');
        $schema->dropIfExists('error_monitors');
    }
};
