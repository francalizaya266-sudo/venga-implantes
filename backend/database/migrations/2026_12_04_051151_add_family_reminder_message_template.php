<?php

use App\Enums\MessageTemplateKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** El recordatorio de la familia, editable en el panel como los demás avisos. */
    public function up(): void
    {
        DB::table('message_templates')->insertOrIgnore([
            'key' => MessageTemplateKey::FamilyReminder->value,
            'name' => MessageTemplateKey::FamilyReminder->getLabel(),
            'body' => MessageTemplateKey::FamilyReminder->defaultBody(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('message_templates')->where('key', MessageTemplateKey::FamilyReminder->value)->delete();
    }
};
