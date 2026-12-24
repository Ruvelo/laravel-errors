<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What happened before each occurrence (breadcrumbs), what it's counted by
 * (tags: release, URL, browser, user...) and how many people an error hit.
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

        if (! $schema->hasColumn('error_occurrences', 'breadcrumbs')) {
            $schema->table('error_occurrences', function (Blueprint $table) {
                $table->json('breadcrumbs')->nullable();
                $table->json('tags')->nullable();
            });
        }

        if (! $schema->hasColumn('error_issues', 'users')) {
            $schema->table('error_issues', function (Blueprint $table) {
                $table->unsignedInteger('users')->default(0);
            });
        }

        if (! $schema->hasTable('error_tags')) {
            $schema->create('error_tags', function (Blueprint $table) {
                $table->foreignId('issue_id')->constrained('error_issues')->cascadeOnDelete();
                $table->string('key', 32);
                $table->string('value', 200);
                $table->unsignedBigInteger('count')->default(0);
                $table->timestamp('last_seen_at')->nullable();
                $table->primary(['issue_id', 'key', 'value']);
                $table->index(['key', 'value']);
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->dropIfExists('error_tags');

        if ($schema->hasTable('error_issues') && $schema->hasColumn('error_issues', 'users')) {
            $schema->table('error_issues', fn (Blueprint $table) => $table->dropColumn('users'));
        }

        if ($schema->hasTable('error_occurrences') && $schema->hasColumn('error_occurrences', 'breadcrumbs')) {
            $schema->table('error_occurrences', fn (Blueprint $table) => $table->dropColumn(['breadcrumbs', 'tags']));
        }
    }
};
