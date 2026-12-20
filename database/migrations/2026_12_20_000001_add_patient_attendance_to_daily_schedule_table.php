<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('daily_schedule', 'patient_attendance')) {
            Schema::table('daily_schedule', function (Blueprint $table) {
                $table->enum('patient_attendance', ['present', 'absent'])
                    ->nullable()
                    ->default(null)
                    ->after('status');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('daily_schedule', 'patient_attendance')) {
            Schema::table('daily_schedule', function (Blueprint $table) {
                $table->dropColumn('patient_attendance');
            });
        }
    }
};
