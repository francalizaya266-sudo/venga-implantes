<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('consultations', function (Blueprint $table) {
            // Lo que el doctor marca en la lista de la cirugía del implante: {"tomography": "reviewed", "premedication": "taken"}.
            $table->json('surgery_checklist')->nullable()->after('procedure_details');
        });
    }

    public function down(): void
    {
        Schema::table('consultations', function (Blueprint $table) {
            $table->dropColumn('surgery_checklist');
        });
    }
};
