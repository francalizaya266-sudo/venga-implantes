<?php

use App\Enums\MessageTemplateKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** El aviso que pide elegir otro horario cuando ese día no se atiende, editable en el panel como los demás. */
    public function up(): void
    {
        DB::table('message_templates')->insertOrIgnore([
            'key' => MessageTemplateKey::DayClosed->value,
            'name' => MessageTemplateKey::DayClosed->getLabel(),
            'body' => MessageTemplateKey::DayClosed->defaultBody(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('message_templates')->where('key', MessageTemplateKey::DayClosed->value)->delete();
    }
};
