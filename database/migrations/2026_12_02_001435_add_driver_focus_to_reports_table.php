<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->string('driver_focus_name')->nullable()->after('end_date');
            $table->string('driver_focus_key')->default('')->after('driver_focus_name');
            $table->dropUnique(['report_type', 'report_date', 'created_by']);
            $table->unique(['report_type', 'report_date', 'created_by', 'driver_focus_key'], 'reports_type_date_creator_driver_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('reports')->where('driver_focus_key', '!=', '')->exists()) {
            throw new RuntimeException('Cannot remove driver report fields while specific-driver reports exist.');
        }

        Schema::table('reports', function (Blueprint $table) {
            $table->dropUnique('reports_type_date_creator_driver_unique');
            $table->dropColumn(['driver_focus_name', 'driver_focus_key']);
            $table->unique(['report_type', 'report_date', 'created_by']);
        });
    }
};
