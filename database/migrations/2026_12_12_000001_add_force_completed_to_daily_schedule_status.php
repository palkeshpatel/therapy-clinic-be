<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE `daily_schedule` MODIFY COLUMN `status` ENUM('scheduled','in_progress','completed','cancelled','force_completed') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'scheduled'"
            );
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement(
                "UPDATE `daily_schedule` SET `status` = 'completed' WHERE `status` = 'force_completed'"
            );
            DB::statement(
                "ALTER TABLE `daily_schedule` MODIFY COLUMN `status` ENUM('scheduled','in_progress','completed','cancelled') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'scheduled'"
            );
        }
    }
};
