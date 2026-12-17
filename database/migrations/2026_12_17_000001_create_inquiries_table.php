<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inquiries', function (Blueprint $table) {
            $table->id();
            $table->string('patient_name', 150);
            $table->string('guardian_name', 150)->nullable();
            $table->string('phone', 20)->index();
            $table->string('email', 150)->nullable();
            $table->date('dob')->nullable();
            $table->date('joining_date')->nullable();
            $table->enum('gender', ['male', 'female', 'other'])->nullable();
            $table->text('address')->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 30)->default('new')->index();
            $table->string('referred_by', 255)->nullable();
            $table->decimal('referral_percentage', 5, 2)->nullable();
            $table->string('schedule_type', 50)->nullable();
            $table->json('selected_days')->nullable();
            $table->foreignId('converted_patient_id')->nullable()->constrained('patients')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inquiries');
    }
};
