<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('long_idling_records', function (Blueprint $table) {
            $table->foreignId('telemetry_event_id')->nullable()->constrained('telemetry_events')->nullOnDelete();
            $table->unique(['report_id', 'telemetry_event_id']);
        });
    }

    public function down(): void
    {
        Schema::table('long_idling_records', function (Blueprint $table) {
            $table->dropUnique(['report_id', 'telemetry_event_id']);
            $table->dropConstrainedForeignId('telemetry_event_id');
        });
    }
};
