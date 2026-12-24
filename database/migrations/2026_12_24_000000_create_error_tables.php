<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('errors.connection');
    }

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->create('error_issues', function (Blueprint $table) {
            $table->id();
            $table->string('fingerprint', 64)->unique();
            $table->string('exception');
            $table->text('message');
            $table->string('file', 500)->nullable();
            $table->unsignedInteger('line')->nullable();
            $table->string('status', 16)->default('open')->index();
            $table->unsignedBigInteger('occurrences')->default(0);
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable()->index();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('regressed_at')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->string('last_release', 64)->nullable();
            $table->timestamps();
        });

        $schema->create('error_occurrences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('issue_id')->constrained('error_issues')->cascadeOnDelete();
            $table->string('exception');
            $table->text('message');
            $table->json('trace');
            $table->json('request')->nullable();
            $table->json('context')->nullable();
            $table->string('user_id', 64)->nullable();
            $table->string('source', 500)->nullable();
            $table->string('release', 64)->nullable();
            $table->string('environment', 64)->nullable();
            $table->string('php', 32)->nullable();
            $table->string('laravel', 32)->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });

        $schema->create('error_counts', function (Blueprint $table) {
            $table->foreignId('issue_id')->constrained('error_issues')->cascadeOnDelete();
            $table->date('day');
            $table->unsignedBigInteger('count')->default(0);
            $table->primary(['issue_id', 'day']);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->dropIfExists('error_counts');
        $schema->dropIfExists('error_occurrences');
        $schema->dropIfExists('error_issues');
    }
};
