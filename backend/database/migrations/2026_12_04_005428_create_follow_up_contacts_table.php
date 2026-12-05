<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cada contacto de seguimiento con lo que pasó (agendó, más adelante, no contestó o no le interesa y por qué) y
 * desde cuándo vuelve a salir en "Por hacer hoy". De aquí sale cuánto se recuperó en el mes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('follow_up_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->string('topic', 20);
            $table->foreignId('treatment_plan_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('doctor_id')->nullable()->constrained()->nullOnDelete();
            $table->string('result', 20);
            $table->string('reason', 20)->nullable();
            $table->string('note', 300)->nullable();
            $table->date('next_contact_on');
            $table->dateTime('contacted_at')->index();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['patient_id', 'topic', 'next_contact_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('follow_up_contacts');
    }
};
