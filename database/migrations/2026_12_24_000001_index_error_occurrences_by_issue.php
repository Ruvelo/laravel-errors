<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An error's occurrences, latest first, without a sort: what its page and
 * the trimming after each write read. MySQL had it through the foreign key;
 * PostgreSQL and SQLite didn't.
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

        // InnoDB's index on the foreign key already ends with the id; a
        // second one would become the key's and couldn't be dropped.
        if (in_array($schema->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)
            || $schema->hasIndex('error_occurrences', ['issue_id', 'id'])) {
            return;
        }

        $schema->table('error_occurrences', function (Blueprint $table) {
            $table->index(['issue_id', 'id'], 'error_occurrences_issue_id_id_index');
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());

        if (! $schema->hasTable('error_occurrences') || ! $schema->hasIndex('error_occurrences', 'error_occurrences_issue_id_id_index')) {
            return;
        }

        $schema->table('error_occurrences', function (Blueprint $table) {
            $table->dropIndex('error_occurrences_issue_id_id_index');
        });
    }
};
