<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('treatment_plans', function (Blueprint $table) {
            // Cuánto dura el tratamiento, como se le dice al paciente: "4 a 6 meses".
            $table->string('duration', 60)->nullable()->after('title');
            // Las opciones de un mismo presupuesto (implante, puente o prótesis) comparten grupo: el paciente elige una.
            $table->uuid('option_group')->nullable()->after('campaign_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('treatment_plans', function (Blueprint $table) {
            $table->dropIndex(['option_group']);
            $table->dropColumn(['duration', 'option_group']);
        });
    }
};
