<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_delivery_claims', function (Blueprint $table) {
            // An old claim, even without a link, is never permission to retry.
            $table->string('status', 16)->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedTinyInteger('attempts')->default(1);
            $table->unsignedBigInteger('retry_at')->nullable();
            $table->string('revision', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('social_delivery_claims', function (Blueprint $table) {
            $table->dropColumn(['status', 'http_status', 'attempts', 'retry_at', 'revision']);
        });
    }
};
