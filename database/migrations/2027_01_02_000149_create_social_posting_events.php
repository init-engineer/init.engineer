<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_posting_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 24);
            $table->unsignedBigInteger('occurred_us');
            $table->unsignedBigInteger('expires_us')->index();
            $table->char('digest', 64)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->unsignedBigInteger('card_id')->nullable();
            $table->json('details')->nullable();
            $table->index(['actor_id', 'kind', 'occurred_us'], 'posting_window');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_posting_events');
    }
};
