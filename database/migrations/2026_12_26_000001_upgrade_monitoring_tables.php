<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(config('activitylog.database_connection'))->table(config('activitylog.table_name'), function (Blueprint $table) {
            $table->string('event')->nullable();
            $table->uuid('batch_uuid')->nullable();
        });

        $connection = config('queue-monitor.connection');
        $name = config('queue-monitor.table');
        Schema::connection($connection)->table($name, function (Blueprint $table) {
            $table->unsignedInteger('status')->default(0);
            $table->uuid('job_uuid')->nullable();
            $table->boolean('retried')->default(false);
            $table->dateTime('queued_at')->nullable();
        });

        // Preserve the legacy timing and failure fields for historical reports.
        $jobs = DB::connection($connection)->table($name);
        (clone $jobs)->whereNotNull('finished_at')->update(['status' => 1]);
        $jobs->where('failed', true)->update(['status' => 2]);
    }

    public function down(): void
    {
        Schema::connection(config('queue-monitor.connection'))->table(config('queue-monitor.table'), function (Blueprint $table) {
            $table->dropColumn(['status', 'job_uuid', 'retried', 'queued_at']);
        });
        Schema::connection(config('activitylog.database_connection'))->table(config('activitylog.table_name'), function (Blueprint $table) {
            $table->dropColumn(['event', 'batch_uuid']);
        });
    }
};
