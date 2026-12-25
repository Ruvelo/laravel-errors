<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Working on errors: who has one, until when it's snoozed, the release it
 * was resolved in, what was said and done about it (activity), and the
 * fingerprints of errors merged into another (aliases).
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

        if (! $schema->hasColumn('error_issues', 'assigned_to')) {
            $schema->table('error_issues', function (Blueprint $table) {
                $table->string('assigned_to', 64)->nullable();
                $table->string('assigned_name', 120)->nullable();
                $table->timestamp('snoozed_until')->nullable();
                $table->unsignedInteger('snooze_left')->nullable();
                $table->string('resolved_release', 64)->nullable();
            });
        }

        if (! $schema->hasTable('error_activity')) {
            $schema->create('error_activity', function (Blueprint $table) {
                $table->id();
                $table->foreignId('issue_id')->constrained('error_issues')->cascadeOnDelete();
                $table->string('type', 16);
                $table->string('user_id', 64)->nullable();
                $table->string('user_name', 120)->nullable();
                $table->text('body')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index(['issue_id', 'id']);
            });
        }

        if (! $schema->hasTable('error_aliases')) {
            $schema->create('error_aliases', function (Blueprint $table) {
                $table->string('fingerprint', 64)->primary();
                $table->foreignId('issue_id')->constrained('error_issues')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->dropIfExists('error_aliases');
        $schema->dropIfExists('error_activity');

        if ($schema->hasTable('error_issues') && $schema->hasColumn('error_issues', 'assigned_to')) {
            $schema->table('error_issues', fn (Blueprint $table) => $table->dropColumn(['assigned_to', 'assigned_name', 'snoozed_until', 'snooze_left', 'resolved_release']));
        }
    }
};
