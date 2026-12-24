<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The exceptions an error was thrown because of: its "Caused by". */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('errors.connection');
    }

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());

        if ($schema->hasColumn('error_occurrences', 'previous')) {
            return;
        }

        $schema->table('error_occurrences', function (Blueprint $table) {
            $table->json('previous')->nullable();
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());

        if ($schema->hasTable('error_occurrences') && $schema->hasColumn('error_occurrences', 'previous')) {
            $schema->table('error_occurrences', function (Blueprint $table) {
                $table->dropColumn('previous');
            });
        }
    }
};
