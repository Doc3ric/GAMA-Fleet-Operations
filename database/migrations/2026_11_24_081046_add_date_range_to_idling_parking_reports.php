<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->date('end_date')->nullable()->after('report_date');
        });

        Schema::table('long_idling_records', function (Blueprint $table) {
            $table->date('event_date')->nullable()->after('state');
            $table->date('event_end_date')->nullable()->after('event_date');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('long_idling_records', function (Blueprint $table) {
            $table->dropColumn(['event_date', 'event_end_date']);
        });

        Schema::table('reports', function (Blueprint $table) {
            $table->dropColumn('end_date');
        });
    }
};
