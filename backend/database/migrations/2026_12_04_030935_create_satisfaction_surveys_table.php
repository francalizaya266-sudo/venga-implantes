<?php

use App\Enums\MessageTemplateKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La encuesta de una pregunta: al día siguiente de la atención, "del 0 al 10, ¿nos recomendarías?". Cada fila es una
 * pregunta enviada, con la nota y el comentario si respondió y, si la nota fue baja, cuándo se le llamó y qué se habló.
 * De aquí sale la nota por mes y por doctor. El aviso de WhatsApp que la lleva se edita en Textos de los avisos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('satisfaction_surveys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->foreignId('appointment_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->foreignId('doctor_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('whatsapp_message_id')->nullable()->constrained()->nullOnDelete();
            $table->char('token', 32)->unique();
            $table->date('visited_on')->index();
            $table->unsignedTinyInteger('score')->nullable();
            $table->string('comment', 500)->nullable();
            $table->dateTime('answered_at')->nullable()->index();
            $table->dateTime('called_at')->nullable();
            $table->foreignId('called_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('call_note', 300)->nullable();
            $table->timestamps();
        });

        DB::table('message_templates')->insertOrIgnore([
            'key' => MessageTemplateKey::SatisfactionSurvey->value,
            'name' => MessageTemplateKey::SatisfactionSurvey->getLabel(),
            'body' => MessageTemplateKey::SatisfactionSurvey->defaultBody(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('message_templates')->where('key', MessageTemplateKey::SatisfactionSurvey->value)->delete();
        Schema::dropIfExists('satisfaction_surveys');
    }
};
