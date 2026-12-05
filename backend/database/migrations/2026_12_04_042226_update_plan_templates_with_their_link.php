<?php

use App\Enums\MessageTemplateKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @var array<string, string> Los textos anteriores, sin enlace: el presupuesto entero en el mensaje. */
    private const OLD_BODIES = [
        'treatment_plan' => "Hola {nombre}, te enviamos tu plan de tratamiento con {doctor}:\n\n{plan}\n\nTotal: {total}{vigencia}\nEs un presupuesto referencial: si en el camino el tratamiento cambia, te lo explicamos antes. Cualquier duda, escríbenos.",
        'plan_follow_up' => "Hola {nombre}, te escribimos de {consultorio}.\n¿Pudiste revisar tu plan de tratamiento con {doctor}? Si tienes dudas sobre el tratamiento o las formas de pago, escríbenos y te ayudamos.\n\nCuando quieras, te reservamos la primera cita.",
    ];

    /**
     * El presupuesto y su recordatorio llevan el enlace que lo abre en el celular: así se sabe si lo vio. Si el
     * consultorio ya cambió alguno de los dos textos, se respeta.
     */
    public function up(): void
    {
        foreach (self::OLD_BODIES as $key => $old) {
            DB::table('message_templates')
                ->where('key', $key)
                ->where('body', $old)
                ->update(['body' => MessageTemplateKey::from($key)->defaultBody(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        foreach (self::OLD_BODIES as $key => $old) {
            DB::table('message_templates')
                ->where('key', $key)
                ->where('body', MessageTemplateKey::from($key)->defaultBody())
                ->update(['body' => $old, 'updated_at' => now()]);
        }
    }
};
