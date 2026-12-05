<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * El presupuesto viaja por WhatsApp con su enlace: el aviso sabe de qué presupuesto habla, el enlace abre ese
     * presupuesto en el celular del paciente y el presupuesto guarda cuándo lo abrió (la primera y la última vez).
     */
    public function up(): void
    {
        Schema::table('magic_links', function (Blueprint $table) {
            $table->foreignId('treatment_plan_id')->nullable()->after('appointment_id')->constrained()->cascadeOnDelete();
        });

        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->foreignId('treatment_plan_id')->nullable()->after('appointment_id')->constrained()->nullOnDelete();
        });

        Schema::table('treatment_plans', function (Blueprint $table) {
            $table->timestamp('viewed_at')->nullable()->after('proposed_at');
            $table->timestamp('last_viewed_at')->nullable()->after('viewed_at');
        });
    }

    public function down(): void
    {
        Schema::table('treatment_plans', function (Blueprint $table) {
            $table->dropColumn(['viewed_at', 'last_viewed_at']);
        });

        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('treatment_plan_id');
        });

        Schema::table('magic_links', function (Blueprint $table) {
            $table->dropConstrainedForeignId('treatment_plan_id');
        });
    }
};
