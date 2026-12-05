<?php

namespace App\Filament\Support;

use App\Filament\Pages\Agenda;
use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Pages\Backups;
use App\Filament\Pages\CashClosing;
use App\Filament\Pages\ClinicSetup;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\Earnings;
use App\Filament\Pages\MoneyWaitingReport;
use App\Filament\Pages\OwingBalances;
use App\Filament\Pages\Settings;
use App\Filament\Pages\SettingsHub;
use App\Filament\Pages\StockCount;
use App\Filament\Pages\Summary;
use App\Filament\Pages\SurveyReport;
use App\Filament\Pages\TomorrowTray;
use App\Filament\Pages\WaitReport;
use App\Filament\Pages\WebHub;
use App\Filament\Pages\WebPages;
use App\Filament\Pages\WebSetup;
use App\Filament\Resources\Accounts\AccountResource;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Resources\AuditLogs\AuditLogResource;
use App\Filament\Resources\Campaigns\CampaignResource;
use App\Filament\Resources\ConsentTemplates\ConsentTemplateResource;
use App\Filament\Resources\Consultations\ConsultationResource;
use App\Filament\Resources\Doctors\DoctorResource;
use App\Filament\Resources\Expenses\ExpenseResource;
use App\Filament\Resources\Faqs\FaqResource;
use App\Filament\Resources\Installments\InstallmentResource;
use App\Filament\Resources\LabOrders\LabOrderResource;
use App\Filament\Resources\MessageTemplates\MessageTemplateResource;
use App\Filament\Resources\Patients\PatientResource;
use App\Filament\Resources\Payments\PaymentResource;
use App\Filament\Resources\PurchaseOrders\PurchaseOrderResource;
use App\Filament\Resources\RescheduleRequests\RescheduleRequestResource;
use App\Filament\Resources\Reviews\ReviewResource;
use App\Filament\Resources\ScheduleBlocks\ScheduleBlockResource;
use App\Filament\Resources\SmileCases\SmileCaseResource;
use App\Filament\Resources\StockMovements\StockMovementResource;
use App\Filament\Resources\Suppliers\SupplierResource;
use App\Filament\Resources\Supplies\SupplyResource;
use App\Filament\Resources\TextSnippets\TextSnippetResource;
use App\Filament\Resources\TreatmentPackages\TreatmentPackageResource;
use App\Filament\Resources\TreatmentPlans\TreatmentPlanResource;
use App\Filament\Resources\Treatments\TreatmentResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\WaitlistEntries\WaitlistEntryResource;
use App\Filament\Resources\WhatsappMessages\WhatsappMessageResource;
use Filament\Resources\Resource;
use Illuminate\Support\Str;

/**
 * Las pantallas del panel, cada una con lo que hace en una línea y las palabras con las que la gente la busca aunque
 * no sean su nombre ("deuda" para Saldos pendientes, "feriado" para Bloqueos de horario). De aquí salen las tarjetas
 * de "Configuración" y de "Página web" (SectionHub) y las pantallas que encuentra el buscador (PanelSearch).
 *
 * Una pantalla nueva del panel se agrega aquí: si falta, una prueba lo avisa.
 */
final class PanelScreens
{
    /**
     * En el orden del menú. "label" e "in" solo cuando la pantalla no los dice sola: no tiene nombre en el menú o se
     * abre desde otra pantalla.
     *
     * @var array<class-string, array{about: string, words: string, label?: string, in?: string}>
     */
    private const SCREENS = [
        Dashboard::class => ['about' => 'Lo que toca hoy: quién viene, quién espera y lo que falta cobrar', 'words' => 'inicio principal resumen del dia'],
        Agenda::class => ['about' => 'Las citas del día o de la semana, por doctor', 'words' => 'calendario citas horarios turnos semana dia'],
        AppointmentResource::class => ['about' => 'Todas las citas en una lista, para buscar y filtrar', 'words' => 'lista reservas turnos por confirmar'],
        RescheduleRequestResource::class => ['about' => 'Los cambios de horario que pidieron los pacientes', 'words' => 'reprogramar solicitudes mover cita'],
        WaitlistEntryResource::class => ['about' => 'Quién quiere un horario antes, para ofrecerle el que se libere', 'words' => 'adelantar hueco libre'],
        ScheduleBlockResource::class => ['about' => 'Feriados, vacaciones y horas en que no se atiende', 'words' => 'feriados vacaciones cerrar dia permiso descanso'],
        PatientResource::class => ['about' => 'Todos los pacientes, con su ficha y su historia clínica', 'words' => 'fichas historias personas clientes'],
        ConsultationResource::class => ['about' => 'Las atenciones de cada día y las que quedaron sin terminar', 'words' => 'consultas historia evolucion incompletas'],
        TreatmentPlanResource::class => ['about' => 'Lo que se le propuso a cada paciente y en qué quedó', 'words' => 'presupuesto cotizacion proforma plan de tratamiento'],
        AccountResource::class => ['about' => 'Los pacientes que comparten un mismo celular', 'words' => 'telefono numero cuenta apoderado familiar'],
        LabOrderResource::class => ['about' => 'Los trabajos enviados al laboratorio dental y cuándo llegan', 'words' => 'protesis coronas tecnico dental trabajos'],
        PaymentResource::class => ['about' => 'Los pagos recibidos, con su constancia', 'words' => 'pagos cobros cobrar recibos constancias ingresos dinero'],
        OwingBalances::class => ['about' => 'Quién debe, cuánto y desde cuándo', 'words' => 'deudas deudores debe cobrar morosos'],
        InstallmentResource::class => ['about' => 'Las cuotas atrasadas y las que vencen esta semana', 'words' => 'cronograma financiamiento vencidas letras'],
        CashClosing::class => ['about' => 'El cuadre de la caja: lo cobrado, lo gastado y lo que debe haber', 'words' => 'cerrar caja cuadrar cuadre arqueo'],
        ExpenseResource::class => ['about' => 'Lo que sale del consultorio: compras, servicios y otros pagos', 'words' => 'egresos salidas compras servicios'],
        SupplyResource::class => ['about' => 'Los materiales: cuánto hay, qué vence y qué falta comprar', 'words' => 'materiales insumos stock almacen lotes vencimientos'],
        StockCount::class => ['about' => 'Contar lo que hay en el estante y corregir el inventario', 'words' => 'contar inventario fisico ajuste'],
        StockMovementResource::class => ['about' => 'Todo lo que entró y salió del inventario, por lote o serie', 'words' => 'entradas salidas kardex lote serie'],
        PurchaseOrderResource::class => ['about' => 'Los pedidos a los proveedores y lo que falta recibir', 'words' => 'pedidos ordenes comprar'],
        SupplierResource::class => ['about' => 'A quién se le compra, con su contacto', 'words' => 'tiendas distribuidores ruc contacto'],
        TomorrowTray::class => ['label' => 'Bandeja de mañana', 'in' => 'Inventario', 'about' => 'Los materiales que se usarán en las citas de mañana', 'words' => 'preparar materiales instrumental'],
        WhatsappMessageResource::class => ['about' => 'Los WhatsApp por enviar: recordatorios, confirmaciones y seguimiento', 'words' => 'whatsapp mensajes recordatorios confirmaciones'],
        MessageTemplateResource::class => ['about' => 'Cómo se escriben los avisos que el sistema prepara', 'words' => 'plantillas mensajes whatsapp recordatorio'],
        Summary::class => ['about' => 'Cómo va el consultorio, en números y gráficos', 'words' => 'resumen estadisticas indicadores graficos'],
        Earnings::class => ['about' => 'Lo atendido y lo cobrado en el período, al detalle', 'words' => 'ganancias ventas cobrado excel'],
        MoneyWaitingReport::class => ['about' => 'Lo que se puede cobrar con una llamada y lo que volvió con el seguimiento', 'words' => 'seguimiento presupuestos sin respuesta por cobrar'],
        SurveyReport::class => ['about' => 'Qué tan probable es que los pacientes recomienden el consultorio', 'words' => 'satisfaccion recomendacion opinion nota'],
        WaitReport::class => ['about' => 'Cuánto esperan los pacientes para pasar a consulta', 'words' => 'demora tiempo puntualidad'],
        SettingsHub::class => ['about' => 'Ajustes, catálogo, equipo y textos del consultorio', 'words' => 'configurar opciones'],
        ClinicSetup::class => ['about' => 'Lo que falta dejar listo antes de atender', 'words' => 'primeros pasos empezar configurar inicial'],
        Settings::class => ['about' => 'Datos del consultorio, reservas, avisos, dinero y seguridad', 'words' => 'datos nombre direccion telefono ruc'],
        Backups::class => ['about' => 'La copia de cada día y cómo guardarla fuera del equipo', 'words' => 'respaldo backup restaurar descargar'],
        AuditLogResource::class => ['about' => 'Quién cambió qué y cuándo', 'words' => 'auditoria registro bitacora'],
        TreatmentResource::class => ['about' => 'Cada tratamiento con su precio, su duración y sus indicaciones', 'words' => 'servicios precios lista de precios tarifas duracion'],
        TreatmentPackageResource::class => ['about' => 'Tratamientos que se venden juntos, a un solo precio', 'words' => 'combos promociones ortodoncia implante'],
        DoctorResource::class => ['about' => 'Cada doctor con su horario, lo que atiende y cómo sale en la web', 'words' => 'horarios odontologos dentistas especialistas'],
        UserResource::class => ['about' => 'Quién entra al panel y qué puede hacer', 'words' => 'cuentas accesos permisos roles recepcion contrasenas'],
        TextSnippetResource::class => ['about' => 'Frases listas para escribir la historia clínica más rápido', 'words' => 'frases atajos plantillas historia'],
        ConsentTemplateResource::class => ['about' => 'Lo que el paciente lee y firma antes de un tratamiento', 'words' => 'consentimiento informado firma autorizacion'],
        WebHub::class => ['about' => 'Lo que los pacientes ven en la página del consultorio', 'words' => 'sitio web internet'],
        WebSetup::class => ['about' => 'Inicio, logo, mapa, redes y estrellas de Google', 'words' => 'logo portada redes instagram facebook tiktok google mapa'],
        WebPages::class => ['about' => 'El encabezado y la franja final de cada página', 'words' => 'titulos encabezados'],
        CampaignResource::class => ['about' => 'Promociones con fecha: se publican y se retiran solas', 'words' => 'promociones ofertas descuentos anuncios'],
        SmileCaseResource::class => ['about' => 'Casos con foto, con la autorización del paciente', 'words' => 'casos fotos sonrisas galeria resultados'],
        ReviewResource::class => ['about' => 'Las opiniones de pacientes que salen en la web', 'words' => 'resenas testimonios comentarios google'],
        FaqResource::class => ['about' => 'Las preguntas y respuestas que salen en la web', 'words' => 'dudas respuestas faq'],
        EditProfile::class => ['label' => 'Mi perfil', 'in' => 'Arriba, en tu nombre', 'about' => 'Tu nombre, tu correo y tu contraseña', 'words' => 'cuenta clave contrasena foto'],
    ];

    /**
     * Las pestañas de Ajustes se buscan como una pantalla más: "seguridad", "yape" o "reservas" llevan a su pestaña.
     *
     * @var array<string, array{about: string, words: string}>
     */
    private const SETTINGS_TABS = [
        'Agenda y reservas' => ['about' => 'Cada cuánto se dan las citas y las reglas para reservar en la web', 'words' => 'anticipacion cancelar reprogramar limites'],
        'Avisos' => ['about' => 'A qué hora salen los recordatorios y la encuesta', 'words' => 'recordatorios hora encuesta'],
        'Dinero' => ['about' => 'Vigencia de los presupuestos, meta del mes y el QR de Yape y Plin', 'words' => 'yape plin qr meta presupuestos'],
        'Inventario' => ['about' => 'Si cada atención descuenta del inventario lo que usó', 'words' => 'descontar materiales'],
        'Ayuda' => ['about' => 'Los enlaces de los videos del manual', 'words' => 'videos manual'],
        'Seguridad' => ['about' => 'La doble verificación al entrar al panel', 'words' => 'doble verificacion codigo celular'],
    ];

    /** Para qué sirve una pantalla, en una línea; null si no está en la lista. */
    public static function about(string $screen): ?string
    {
        return self::SCREENS[$screen]['about'] ?? null;
    }

    /** @return list<class-string> */
    public static function listed(): array
    {
        return array_keys(self::SCREENS);
    }

    /**
     * Las pantallas que la persona puede abrir, con su nombre, dónde están y a dónde llevan.
     *
     * @return list<array{label: string, in: ?string, about: string, words: string, url: string}>
     */
    public static function forCurrentUser(): array
    {
        $screens = [];

        foreach (self::SCREENS as $screen => $entry) {
            if (! $screen::canAccess()) {
                continue;
            }

            $screens[] = [
                'label' => $entry['label'] ?? (string) $screen::getNavigationLabel(),
                'in' => $entry['in'] ?? self::sectionOf($screen),
                'about' => $entry['about'],
                'words' => $entry['words'],
                'url' => is_subclass_of($screen, Resource::class) ? $screen::getUrl('index') : $screen::getUrl(),
            ];

            if ($screen === Settings::class) {
                array_push($screens, ...self::settingsTabs());
            }
        }

        return $screens;
    }

    /**
     * @return list<array{label: string, in: ?string, about: string, words: string, url: string}>
     */
    private static function settingsTabs(): array
    {
        $screens = [];

        foreach (self::SETTINGS_TABS as $tab => $entry) {
            $screens[] = [
                'label' => $tab,
                'in' => SettingsHub::getNavigationLabel().' › '.Settings::getNavigationLabel(),
                'about' => $entry['about'],
                'words' => $entry['words'],
                'url' => Settings::getUrl(['tab' => Str::slug($tab).'::data::tab']),
            ];
        }

        return $screens;
    }

    /** La entrada del menú o la sección desde la que se abre: "Caja" para Gastos, "Configuración" para Ajustes. */
    private static function sectionOf(string $screen): ?string
    {
        if (method_exists($screen, 'getCluster') && filled($section = $screen::getCluster())) {
            return (string) $section::getNavigationLabel();
        }

        return method_exists($screen, 'getNavigationParentItem') ? $screen::getNavigationParentItem() : null;
    }
}
