<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Los recordatorios de una familia (un mismo celular) con varias citas el mismo día llevan la misma marca: se
     * envían juntos, en un solo mensaje.
     */
    public function up(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->string('family_key', 40)->nullable()->after('treatment_plan_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->dropIndex(['family_key']);
            $table->dropColumn('family_key');
        });
    }
};
