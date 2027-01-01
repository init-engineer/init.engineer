<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_moderation_cases', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 12);
            $table->unsignedBigInteger('target_id');
            $table->string('state', 16)->default('open');
            $table->unsignedInteger('revision')->default(1);
            $table->json('signals')->nullable();
            $table->unsignedBigInteger('action_id')->nullable();
            $table->timestamps();
            $table->unique(['kind', 'target_id']);
            $table->index(['state', 'updated_at']);
        });

        Schema::create('social_moderation_reports', function (Blueprint $table) {
            $table->foreignId('case_id')->constrained('social_moderation_cases')->cascadeOnDelete();
            $table->char('reporter', 64);
            $table->string('reason', 16);
            $table->timestamp('created_at');
            $table->primary(['case_id', 'reporter']);
        });

        Schema::create('social_moderation_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('case_id')->constrained('social_moderation_cases');
            $table->uuid('batch')->index();
            $table->unsignedBigInteger('actor_id');
            $table->string('decision', 16);
            $table->string('reason', 16);
            $table->string('previous_state', 16);
            $table->boolean('was_active');
            $table->char('speaker', 64)->nullable();
            $table->timestamp('suspended_until')->nullable();
            // MariaDB 10.6 otherwise assigns the second TIMESTAMP a zero default in legacy mode.
            $table->timestamp('created_at')->useCurrent();
            $table->string('appeal', 16)->nullable();
            $table->timestamp('appealed_at')->nullable();
            $table->unsignedBigInteger('upheld_by')->nullable();
            $table->timestamp('upheld_at')->nullable();
            $table->string('uphold_reason', 16)->nullable();
            $table->unsignedBigInteger('undone_by')->nullable();
            $table->timestamp('undone_at')->nullable();
            $table->string('undo_reason', 16)->nullable();
            $table->index(['speaker', 'suspended_until']);
        });

        Schema::create('social_moderation_sources', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 12);
            $table->char('digest', 64)->unique();
            $table->string('classification', 12);
            $table->timestamps();
        });

        Schema::create('social_moderation_source_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_id')->constrained('social_moderation_sources');
            $table->unsignedBigInteger('actor_id');
            $table->string('classification', 12);
            $table->string('reason', 16);
            $table->timestamp('created_at');
        });

        Schema::create('social_moderation_counts', function (Blueprint $table) {
            $table->date('day');
            $table->string('kind', 12);
            $table->string('mode', 10);
            $table->unsignedBigInteger('hits')->default(0);
            $table->primary(['day', 'kind', 'mode']);
        });
    }

    public function down(): void
    {
        foreach (['counts', 'source_changes', 'sources', 'actions', 'reports', 'cases'] as $table) {
            Schema::dropIfExists('social_moderation_' . $table);
        }
    }
};
