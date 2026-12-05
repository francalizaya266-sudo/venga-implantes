<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * El enlace de la tomografía: el centro de imágenes la guarda y da un enlace para verla. En la historia queda solo
     * el enlace (sin archivo en el disco), así que el archivo pasa a ser opcional.
     */
    public function up(): void
    {
        Schema::table('clinical_files', function (Blueprint $table) {
            $table->string('path')->nullable()->change();
            $table->string('link', 2048)->nullable()->after('path');
        });
    }

    /** Sin la columna, los enlaces no tienen dónde quedar: salen de la historia. */
    public function down(): void
    {
        DB::table('clinical_files')->whereNull('path')->delete();

        Schema::table('clinical_files', function (Blueprint $table) {
            $table->dropColumn('link');
            $table->string('path')->nullable(false)->change();
        });
    }
};
