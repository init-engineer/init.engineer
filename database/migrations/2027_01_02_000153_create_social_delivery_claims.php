<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_delivery_claims', function (Blueprint $table) {
            $table->foreignId('card_id')->constrained('social_cards')->cascadeOnDelete();
            // Zero denotes the approval email. Both notification and publication
            // use the same platform slot, just like social_platform_cards.
            $table->unsignedBigInteger('platform_id');
            $table->string('purpose', 72);
            $table->timestamp('claimed_at');
            $table->primary(['card_id', 'platform_id', 'purpose']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_delivery_claims');
    }
};
