<?php

namespace Database\Seeders;

use App\Enums\AppointmentOrigin;
use App\Enums\AppointmentStatus;
use App\Enums\BookingChannel;
use App\Enums\ClinicalFileType;
use App\Enums\ConfirmationChannel;
use App\Enums\Dentition;
use App\Enums\DiscountType;
use App\Enums\DocumentType;
use App\Enums\FollowUpReason;
use App\Enums\FollowUpResult;
use App\Enums\FollowUpTopic;
use App\Enums\MessageStatus;
use App\Enums\MessageTemplateKey;
use App\Enums\OdontogramType;
use App\Enums\PatientRelationship;
use App\Enums\PaymentMethod;
use App\Enums\PlanItemStatus;
use App\Enums\Sex;
use App\Enums\StockMovementType;
use App\Enums\ToothState;
use App\Enums\TreatmentPlanStatus;
use App\Models\Account;
use App\Models\Appointment;
use App\Models\Campaign;
use App\Models\Charge;
use App\Models\Consultation;
use App\Models\Doctor;
use App\Models\Faq;
use App\Models\FollowUpContact;
use App\Models\Icd10Code;
use App\Models\OdontogramCondition;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Supply;
use App\Models\SupplyBatch;
use App\Models\Treatment;
use App\Models\TreatmentPlan;
use App\Models\TreatmentPlanItem;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Services\Billing\BillingService;
use App\Services\Clinical\ClinicalFileService;
use App\Services\Clinical\ConsentService;
use App\Services\Dashboard\FollowUpResults;
use App\Services\Inventory\InventoryService;
use App\Services\Inventory\StarterCatalog;
use App\Services\WhatsApp\WhatsAppOutbox;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Datos de demostración para probar el panel en local.
 * Usuarios: admin@consultorio.test (el Dr. Vega: administrador y único doctor)
 * y recepcion@consultorio.test (clave: password).
 */
class DemoSeeder extends Seeder
{
    public function run(WhatsAppOutbox $outbox, ClinicalFileService $files, ConsentService $consents, BillingService $billing): void
    {
        // Nombre, dirección y WhatsApp de la clínica ya vienen en config/consultorio.php.
        Setting::set('clinic.hours_note', 'Feriados: con cita previa.');
        Setting::set('web.about', 'Te atiende el Dr. Jassmanny Neil Vega Jaen, cirujano dentista e implantólogo (C.O.P. 29668).');

        // El doctor es también el administrador: el gerente general de la clínica.
        $admin = User::factory()->admin(isDentist: true)->withoutMfa()->create(['name' => 'Dr. Jassmanny Neil Vega Jaen', 'email' => 'admin@consultorio.test']);
        $reception = User::factory()->reception()->withoutMfa()->create(['name' => 'Recepción', 'email' => 'recepcion@consultorio.test']);

        // Biografía y estudios quedan vacíos: los escribe el doctor desde el panel.
        $vega = Doctor::factory()->withSchedule()->create([
            'user_id' => $admin->id,
            'name' => 'Dr. Jassmanny Neil Vega Jaen',
            'slug' => 'dr-jassmanny-neil-vega-jaen',
            'specialty' => 'Cirujano dentista · Implantólogo',
            'agenda_color' => '#1e4f91',
            'cop_number' => '29668',
        ]);

        $treatments = Treatment::all()->keyBy('slug');
        $prices = [
            'evaluacion-o-primera-consulta' => 50, 'limpieza-dental' => 120, 'curacion-con-resina' => 150,
            'extraccion-simple' => 150, 'blanqueamiento' => 450, 'endodoncia' => 600,
            'control-de-ortodoncia' => 150, 'colocacion-de-brackets' => 2500, 'implante' => 3500,
        ];

        foreach ($prices as $slug => $price) {
            $treatments[$slug]?->update(['price_from' => $price]);
        }

        // Único doctor: hace todos los tratamientos del catálogo.
        $vega->treatments()->sync($treatments->where('slug', '!=', 'control-de-ortodoncia')->modelKeys());
        $vega->treatments()->attach($treatments['control-de-ortodoncia']->id, ['duration_minutes' => 20]);
        $this->faqs($treatments['blanqueamiento']);

        // Una familia: la mamá tiene el celular y tiene a cargo a su hijo y a su madre.
        $quispe = Account::factory()->verified()->create(['phone' => '+51987654321', 'accepts_promotions' => true]);
        $maria = Patient::factory()->create(['account_id' => $quispe->id, 'first_name' => 'María', 'last_name' => 'Quispe Huamán', 'birth_date' => '1988-04-12']);
        $mateo = Patient::factory()->dependentOf($quispe)->create(['first_name' => 'Mateo', 'last_name' => 'Rojas Quispe', 'birth_date' => '2018-09-03']);
        $rosa = Patient::factory()->dependentOf($quispe, PatientRelationship::Parent)->create(['first_name' => 'Rosa', 'last_name' => 'Huamán Torres', 'birth_date' => '1956-01-20', 'document_type' => DocumentType::Dni, 'document_number' => '07654321']);

        $others = Patient::factory()->count(6)->create();

        $today = CarbonImmutable::today();
        $workday = fn (int $days) => $this->nextWorkday($today->addDays($days));

        $evaluation = $treatments['evaluacion-o-primera-consulta'];
        $cleaning = $treatments['limpieza-dental'];
        $resin = $treatments['curacion-con-resina'];

        // Agenda de hoy y los próximos días con distintos estados.
        $this->appointment($maria, $vega, $cleaning, $workday(0)->setTime(9, 0), AppointmentStatus::Confirmed);
        $this->appointment($others[0], $vega, $evaluation, $workday(0)->setTime(10, 0), AppointmentStatus::CheckedIn);
        $this->appointment($others[1], $vega, $resin, $workday(0)->setTime(15, 0), AppointmentStatus::Pending);
        $this->appointment($others[2], $vega, $treatments['extraccion-simple'], $workday(0)->setTime(12, 0), AppointmentStatus::Confirmed, BookingChannel::Doctor);
        $this->appointment($mateo, $vega, $evaluation, $workday(1)->setTime(16, 0), AppointmentStatus::Pending)
            ->update(['unconfirmed_flagged_at' => now()]);
        $this->appointment($others[3], $vega, $evaluation, $workday(2)->setTime(11, 0), AppointmentStatus::Pending);
        $web = $this->appointment($others[4], $vega, $cleaning, $workday(3)->setTime(9, 0), AppointmentStatus::Pending);
        $outbox->queueForAppointment($web, MessageTemplateKey::BookingConfirmation);

        // Historia de una paciente atendida: consulta, odontograma, plan y pago.
        $past = $this->appointment($rosa, $vega, $evaluation, $today->subDays(7)->setTime(10, 0), AppointmentStatus::Completed);
        $rosa->forceFill(['first_visit_at' => $past->starts_at, 'last_visit_at' => $past->starts_at])->save();
        $consultation = Consultation::create([
            'patient_id' => $rosa->id,
            'doctor_id' => $vega->id,
            'appointment_id' => $past->id,
            'attended_at' => $past->starts_at,
            'chief_complaint' => 'Refiere dolor al masticar en pieza 36.',
            'clinical_exam' => 'Extraoral: sin alteraciones. Intraoral: caries profunda en 36, restauración antigua en 46.',
            'procedures' => 'Evaluación completa. Se toma radiografía periapical de 36.',
            'indications' => 'Evitar masticar del lado izquierdo hasta el tratamiento.',
            'next_steps' => 'Endodoncia de 36 en dos sesiones y luego resina.',
            'closed_at' => $past->starts_at->addMinutes(40),
        ]);
        $rosa->medicalBackground()->create([
            'conditions' => ['hypertension'],
            'allergies' => 'Penicilina',
            'medications' => 'Losartán 50 mg cada mañana',
            'updated_by_user_id' => $vega->user_id,
        ]);
        $consultation->diagnoses()->create(['icd10_code_id' => Icd10Code::where('code', 'K02.1')->value('id'), 'tooth' => '36']);

        $odontogram = $rosa->odontograms()->create([
            'consultation_id' => $consultation->id,
            'doctor_id' => $vega->id,
            'type' => OdontogramType::Initial,
            'dentition' => Dentition::Permanent,
        ]);
        $conditions = OdontogramCondition::all()->keyBy('code');
        $odontogram->entries()->createMany([
            ['tooth' => 36, 'surface' => 'O', 'odontogram_condition_id' => $conditions['caries']->id, 'state' => ToothState::Bad, 'abbreviation' => 'CD'],
            ['tooth' => 46, 'surface' => 'O', 'odontogram_condition_id' => $conditions['restauracion']->id, 'state' => ToothState::Good, 'abbreviation' => 'AM'],
            ['tooth' => 18, 'odontogram_condition_id' => $conditions['ausente']->id, 'state' => ToothState::Good],
            ['tooth' => 26, 'odontogram_condition_id' => $conditions['corona']->id, 'state' => ToothState::Good, 'abbreviation' => 'CM'],
            ['tooth' => 21, 'odontogram_condition_id' => $conditions['tratamiento_pulpar']->id, 'state' => ToothState::Good, 'abbreviation' => 'TC'],
            ['tooth' => 38, 'odontogram_condition_id' => $conditions['remanente_radicular']->id, 'state' => ToothState::Bad, 'abbreviation' => 'RR'],
            ['tooth' => 14, 'surface' => 'M', 'odontogram_condition_id' => $conditions['caries']->id, 'state' => ToothState::Bad, 'abbreviation' => 'CE'],
        ]);

        $plan = $rosa->treatmentPlans()->create([
            'doctor_id' => $vega->id,
            'consultation_id' => $consultation->id,
            'title' => 'Plan inicial',
            'status' => TreatmentPlanStatus::Accepted,
            'accepted_at' => now()->subDays(7),
        ]);
        [$endodontics] = $plan->items()->createMany([
            ['treatment_id' => $treatments['endodoncia']->id, 'description' => 'Endodoncia', 'tooth' => '36', 'unit_price' => 600, 'sessions_planned' => 2, 'status' => PlanItemStatus::Pending, 'accepted_at' => now()->subDays(7), 'sort_order' => 1],
            ['treatment_id' => $resin->id, 'description' => 'Curación con resina', 'tooth' => '36', 'surfaces' => 'O', 'unit_price' => 150, 'status' => PlanItemStatus::Pending, 'accepted_at' => now()->subDays(7), 'sort_order' => 2],
            ['treatment_id' => $treatments['extraccion-simple']->id, 'description' => 'Extracción simple', 'tooth' => '38', 'unit_price' => 150, 'status' => PlanItemStatus::Pending, 'accepted_at' => now()->subDays(7), 'sort_order' => 3],
        ]);

        // Primera sesión de la endodoncia, ya agendada desde el plan.
        $this->appointment($rosa, $vega, $treatments['endodoncia'], $workday(1)->setTime(11, 0), AppointmentStatus::Confirmed, BookingChannel::Reception)
            ->update(['treatment_plan_item_id' => $endodontics->id]);

        $prescription = $consultation->prescriptions()->create([
            'patient_id' => $rosa->id,
            'doctor_id' => $vega->id,
            'issued_at' => $consultation->closed_at,
            'indications' => $consultation->indications,
        ]);
        $prescription->items()->create(['medication' => 'Paracetamol 500 mg', 'instructions' => '1 tableta cada 8 horas por 3 días, si hay dolor']);

        // La radiografía de esa consulta y el consentimiento firmado para la endodoncia.
        $files->store($rosa, $this->demoImage('periapical-36.jpg'), ClinicalFileType::Xray, $vega->user, $consultation, 'Periapical de 36', $past->starts_at);
        $consents->sign($rosa, $consents->templateFor($treatments['endodoncia']), $treatments['endodoncia'], $consents->defaultSigner($rosa), $this->demoSignature(), $vega->user);

        Charge::create([
            'patient_id' => $rosa->id, 'appointment_id' => $past->id, 'treatment_id' => $evaluation->id, 'doctor_id' => $vega->id,
            'description' => 'Evaluación', 'amount' => 50, 'charged_at' => $past->starts_at, 'created_by_user_id' => $reception->id,
        ]);
        Payment::create([
            'patient_id' => $rosa->id, 'appointment_id' => $past->id, 'treatment_id' => $evaluation->id, 'doctor_id' => $vega->id,
            'amount' => 50, 'method' => PaymentMethod::Yape, 'paid_at' => $past->starts_at->addHour(), 'received_by_user_id' => $reception->id,
        ]);

        // María pagó una parte de su limpieza: queda con saldo pendiente.
        $cleaned = $this->appointment($maria, $vega, $cleaning, $today->subDays(21)->setTime(16, 0), AppointmentStatus::Completed);
        $maria->forceFill(['first_visit_at' => $cleaned->starts_at, 'last_visit_at' => $cleaned->starts_at])->save();
        Charge::create([
            'patient_id' => $maria->id, 'appointment_id' => $cleaned->id, 'treatment_id' => $cleaning->id, 'doctor_id' => $vega->id,
            'description' => 'Limpieza dental', 'amount' => 120, 'charged_at' => $cleaned->starts_at, 'created_by_user_id' => $reception->id,
        ]);
        Payment::create([
            'patient_id' => $maria->id, 'appointment_id' => $cleaned->id, 'treatment_id' => $cleaning->id, 'doctor_id' => $vega->id,
            'amount' => 80, 'method' => PaymentMethod::Plin, 'paid_at' => $cleaned->starts_at->addHour(), 'received_by_user_id' => $reception->id,
        ]);

        // Si hoy se atiende, una cita ya atendida y lista para "Cobrar".
        if ($workday(0)->isToday()) {
            $done = $this->appointment($others[5], $vega, $cleaning, $today->setTime(11, 0), AppointmentStatus::Completed);
            $billing->chargeAppointment($done, $reception);
        }

        Campaign::create([
            'name' => 'Blanqueamiento 20% de descuento',
            'slug' => 'blanqueamiento-20',
            'summary' => 'Sonrisa más blanca en una sesión. Válido hasta fin de mes.',
            'treatment_id' => $treatments['blanqueamiento']->id,
            'discount_type' => DiscountType::Percent,
            'discount_value' => 20,
            'starts_at' => $today->startOfMonth(),
            'ends_at' => $today->endOfMonth(),
            'promo_code' => 'BLANCO20',
            'max_redemptions' => 30,
            'whatsapp_text' => 'Hola, quiero la promoción de blanqueamiento 20%',
        ]);

        $this->history($vega, $treatments->all(), $reception);
        $this->inventory($admin, $reception);
        $this->implantCase($vega, $treatments->all(), $reception, $files, $consents, $workday(0)->setTime(16, 30));
        $this->followUps($vega, $treatments->all(), $reception);
        $this->incompleteVisits($vega, $treatments->all(), $reception);

        $this->command?->info("Demo lista. Entra a /panel con {$admin->email} / password");
    }

    /**
     * Un año de consultorio en marcha, para que Resumen y Ganancias tengan qué mostrar.
     * Siempre salen los mismos datos (semilla fija) y no toca hoy ni los días que vienen.
     *
     * @param  array<string, Treatment>  $treatments
     */
    private function history(Doctor $doctor, array $treatments, User $reception): void
    {
        mt_srand(2026);

        $pick = fn (array $weighted) => $this->weighted($weighted);
        $menu = [['limpieza-dental', 5], ['curacion-con-resina', 4], ['extraccion-simple', 2], ['blanqueamiento', 1], ['endodoncia', 1], ['implante', 1]];
        $hours = [[9, 2], [10, 4], [11, 4], [12, 2], [15, 2], [16, 3], [17, 4], [18, 3]];
        $origins = [[AppointmentOrigin::Google, 5], [AppointmentOrigin::Recommendation, 4], [AppointmentOrigin::Instagram, 3], [AppointmentOrigin::Facebook, 2], [AppointmentOrigin::WalkIn, 1], [AppointmentOrigin::Referral, 1], [null, 2]];
        $methods = [[PaymentMethod::Yape, 4], [PaymentMethod::Cash, 3], [PaymentMethod::Card, 2], [PaymentMethod::Plin, 2], [PaymentMethod::Transfer, 1]];

        /** @var list<Patient> $regulars Pacientes que ya vinieron. */
        $regulars = [];
        $today = CarbonImmutable::today();
        $start = $today->subMonthsNoOverflow(11)->startOfMonth();

        for ($day = $start; $day->lt($today); $day = $day->addDay()) {
            if ($day->isSunday()) {
                continue;
            }

            // El consultorio crece: cada mes, un poco más de citas.
            $month = (int) $start->diffInMonths($day);

            for ($i = mt_rand(2, $day->isSaturday() ? 4 : 4 + intdiv($month, 3)); $i > 0; $i--) {
                $at = $day->setTime($pick($hours), 0);
                $isNew = $regulars === [] || mt_rand(1, 100) <= 30;
                $treatment = $treatments[$isNew ? 'evaluacion-o-primera-consulta' : $pick($menu)];
                $endsAt = $at->addMinutes($doctor->durationFor($treatment));

                // Un solo doctor: las citas no se cruzan.
                if (Appointment::query()->whereBelongsTo($doctor)->where('starts_at', '<', $endsAt)->where('ends_at', '>', $at)->exists()) {
                    continue;
                }

                $origin = $pick($origins);
                $patient = $isNew
                    ? Patient::factory()->create(['origin' => $origin])
                    : $regulars[mt_rand(0, count($regulars) - 1)];
                $roll = mt_rand(1, 100);
                $status = match (true) {
                    $roll <= 8 => AppointmentStatus::NoShow,
                    $roll <= 12 => AppointmentStatus::Cancelled,
                    default => AppointmentStatus::Completed,
                };

                $appointment = $this->appointment($patient, $doctor, $treatment, $at, $status, mt_rand(1, 100) <= 55 ? BookingChannel::Web : BookingChannel::Reception);
                $appointment->update(['origin' => $isNew ? $origin : null, 'is_new_patient' => $isNew]);

                if ($status !== AppointmentStatus::Completed) {
                    continue;
                }

                if ($isNew) {
                    $regulars[] = $patient;
                }

                $patient->forceFill(['first_visit_at' => $patient->first_visit_at ?? $at, 'last_visit_at' => $at])->save();
                $price = (float) $treatment->price_from;
                Charge::create([
                    'patient_id' => $patient->id, 'appointment_id' => $appointment->id, 'treatment_id' => $treatment->id, 'doctor_id' => $doctor->id,
                    'description' => $treatment->name, 'amount' => $price, 'charged_at' => $at->addMinutes(40), 'created_by_user_id' => $reception->id,
                ]);

                // Casi todos pagan al salir; algunos dejan una parte y unos pocos, todo para después.
                $paid = match (true) {
                    mt_rand(1, 100) <= 4 => 0,
                    $price >= 400 && mt_rand(1, 100) <= 50 => round($price / 2, 2),
                    mt_rand(1, 100) <= 8 => round($price * 0.6, 2),
                    default => $price,
                };

                if ($paid > 0) {
                    Payment::create([
                        'patient_id' => $patient->id, 'appointment_id' => $appointment->id, 'treatment_id' => $treatment->id, 'doctor_id' => $doctor->id,
                        'amount' => $paid, 'method' => $pick($methods), 'paid_at' => $at->addMinutes(50), 'received_by_user_id' => $reception->id,
                    ]);
                }
            }
        }
    }

    /**
     * Inventario en marcha: se cargó hace un mes, las atenciones de las últimas semanas ya
     * descontaron su receta y el conteo encontró menos resina y ligaduras de las que había.
     * Queda un pedido por llegar, algo por reponer, un lote por vencer, otro vencido y un implante
     * colocado con su serie.
     */
    private function inventory(User $admin, User $reception): void
    {
        $inventory = app(InventoryService::class);
        $suppliers = [
            'sur' => Supplier::create(['name' => 'Dental Sur', 'contact_name' => 'Rocío', 'phone' => '+51987111222', 'email' => 'ventas@dentalsur.test']),
            'lima' => Supplier::create(['name' => 'Depósito Dental Lima', 'contact_name' => 'Jorge', 'phone' => '+51986333444']),
            'implantes' => Supplier::create(['name' => 'Implantes Perú', 'contact_name' => 'Carla', 'phone' => '+51985555666', 'notes' => 'Entrega en 48 horas. Pedir con el número de lote.']),
        ];

        app(StarterCatalog::class)->install();

        $loadedAt = CarbonImmutable::today()->subDays(30)->setTime(9, 30);
        // Material => proveedor, costo por unidad, cuánto se cargó, meses hasta que vence.
        $stock = [
            'Guantes de nitrilo' => ['lima', 0.45, 300, 30],
            'Baberos descartables' => ['lima', 0.20, 300, null],
            'Eyectores de saliva' => ['lima', 0.15, 300, null],
            'Mascarillas' => ['lima', 0.25, 200, 24],
            'Vasos descartables' => ['lima', 0.08, 200, null],
            'Gasas estériles' => ['lima', 0.10, 400, 18],
            'Dique de goma' => ['sur', 1.20, 30, 20],
            'Lidocaína 2 % con epinefrina' => ['sur', 2.80, 200, 14],
            'Agujas dentales cortas' => ['sur', 0.90, 200, 36],
            'Pasta profiláctica' => ['sur', 0.35, 400, 12],
            'Copas de profilaxis' => ['lima', 0.50, 100, null],
            'Resina compuesta A2' => ['sur', 18.00, 12, 16],
            'Ácido grabador 37 %' => ['sur', 9.00, 10, 12],
            'Microaplicadores' => ['lima', 0.12, 200, null],
            'Hipoclorito de sodio 2.5 %' => ['lima', 0.02, 2000, 10],
            'Conos de gutapercha' => ['sur', 0.60, 240, 30],
            'Sutura reabsorbible 4-0' => ['implantes', 14.00, 20, 24],
            'Kit de blanqueamiento' => ['sur', 95.00, 6, 9],
            'Brackets metálicos' => ['sur', 120.00, 3, null],
            'Arcos de níquel-titanio' => ['sur', 8.00, 20, null],
            'Ligaduras elásticas' => ['lima', 0.05, 90, null],
        ];

        foreach ($stock as $name => [$supplier, $cost, $quantity, $months]) {
            $supply = Supply::where('name', $name)->firstOrFail();
            $supply->update(['supplier_id' => $suppliers[$supplier]->id, 'unit_cost' => $cost]);
            $inventory->receive($supply, $quantity, $reception, [
                'lot' => Str::upper(Str::substr(Str::ascii($name), 0, 2)).'-'.(2400 + $supply->id),
                'expires_on' => $months ? $loadedAt->addMonths($months)->toDateString() : null,
                'unit_cost' => $cost,
            ]);
        }

        // El adhesivo que queda vence este mes; del ácido grabador quedó un frasco ya vencido.
        $adhesive = Supply::where('name', 'Adhesivo dental')->firstOrFail();
        $adhesive->update(['supplier_id' => $suppliers['sur']->id, 'unit_cost' => 32.00]);
        $inventory->receive($adhesive, 6, $reception, ['lot' => 'AD-2210', 'expires_on' => CarbonImmutable::today()->addDays(18)->toDateString(), 'unit_cost' => 32.00]);
        $inventory->receive(Supply::where('name', 'Ácido grabador 37 %')->firstOrFail(), 3, $reception, ['lot' => 'AG-1907', 'expires_on' => CarbonImmutable::today()->subDays(4)->toDateString(), 'unit_cost' => 9.00]);

        $fixture = Supply::where('name', 'Implante dental')->firstOrFail();
        $fixture->update(['supplier_id' => $suppliers['implantes']->id]);
        $inventory->receiveSerials($fixture, ['ST-48213', 'ST-48214', 'ST-48215', 'ST-48216'], $reception, ['lot' => 'ST-2291', 'expires_on' => '2030-06-30', 'unit_cost' => 450.00]);

        StockMovement::query()->update(['created_at' => $loadedAt, 'updated_at' => $loadedAt]);
        SupplyBatch::query()->update(['received_at' => $loadedAt]);

        // Cada atención de las últimas tres semanas descontó su receta.
        $recent = Appointment::query()
            ->where('status', AppointmentStatus::Completed)
            ->whereBetween('starts_at', [CarbonImmutable::today()->subDays(21), now()])
            ->with('treatment')
            ->orderBy('starts_at')
            ->get();

        foreach ($recent as $appointment) {
            $inventory->useForAppointment($appointment, $admin);
            StockMovement::query()->where('appointment_id', $appointment->id)->update(['created_at' => $appointment->ends_at, 'updated_at' => $appointment->ends_at]);
        }

        // El implante de la última cirugía, con su serie: queda en la historia del paciente.
        $surgery = $recent->last(fn (Appointment $appointment) => $appointment->treatment->slug === 'implante');

        if ($surgery) {
            $inventory->take($fixture, 1, StockMovementType::Use, $admin, ['patient_id' => $surgery->patient_id, 'appointment_id' => $surgery->id], $fixture->batches()->where('serial', 'ST-48213')->firstOrFail());
            StockMovement::query()->where('appointment_id', $surgery->id)->update(['created_at' => $surgery->ends_at, 'updated_at' => $surgery->ends_at]);
        }

        // El conteo del mes: había menos resina y ligaduras de las que decía el sistema.
        $countedAt = CarbonImmutable::today()->subDays(3)->setTime(18, 0);
        $before = StockMovement::max('id');
        $inventory->adjust(Supply::where('name', 'Resina compuesta A2')->firstOrFail(), 6, 'Conteo de '.$countedAt->translatedFormat('F Y'), $reception);
        $inventory->adjust(Supply::where('name', 'Ligaduras elásticas')->firstOrFail(), 70, 'Conteo de '.$countedAt->translatedFormat('F Y'), $reception);
        StockMovement::query()->where('id', '>', $before)->update(['created_at' => $countedAt, 'updated_at' => $countedAt]);

        // La resina ya se pidió; las ligaduras quedan para "Pedir lo que falta".
        $order = $inventory->placeOrder($suppliers['sur'], [['supply_id' => Supply::where('name', 'Resina compuesta A2')->value('id'), 'quantity' => 12]], $reception, 'Entregar por la mañana.');
        $order->update(['sent_at' => CarbonImmutable::today()->subDay()->setTime(10, 15), 'created_at' => CarbonImmutable::today()->subDay()->setTime(10, 15)]);
    }

    /**
     * Un paciente de implante a medio camino, el caso de todos los días en la clínica: la evaluación con su
     * tomografía, la cirugía con el implante del inventario (lote y serie) y hoy la cita del pilar, la segunda de
     * tres sesiones. Muestra el avance del plan, el carné del implante y el paso a paso al explicarle.
     *
     * @param  array<string, Treatment>  $treatments
     */
    private function implantCase(Doctor $doctor, array $treatments, User $reception, ClinicalFileService $files, ConsentService $consents, CarbonImmutable $todayAt): void
    {
        $account = Account::factory()->verified()->create(['phone' => '+51951444777']);
        $patient = Patient::factory()->create([
            'account_id' => $account->id,
            'first_name' => 'Víctor Hugo',
            'last_name' => 'Condori Apaza',
            'birth_date' => '1968-05-14',
            'sex' => Sex::Male,
            'document_type' => DocumentType::Dni,
            'document_number' => '01334567',
        ]);
        $patient->medicalBackground()->create(['conditions' => [], 'medications' => 'Ninguno', 'updated_by_user_id' => $doctor->user_id]);

        [$first, $fixture] = $this->implantEvaluation($patient, $doctor, $treatments);
        $surgery = $this->implantSurgery($patient, $doctor, $treatments['implante'], $fixture, $files, $consents);
        $patient->forceFill(['first_visit_at' => $first->starts_at, 'last_visit_at' => $surgery->starts_at])->save();

        foreach ([[$first, $treatments['evaluacion-o-primera-consulta'], null, 'Evaluación', 50, PaymentMethod::Yape], [$surgery, $treatments['implante'], $fixture->id, 'Implante · sesión 1 de 3', 1200, PaymentMethod::Transfer]] as [$visit, $treatment, $itemId, $description, $amount, $method]) {
            Charge::create([
                'patient_id' => $patient->id, 'appointment_id' => $visit->id, 'treatment_plan_item_id' => $itemId, 'treatment_id' => $treatment->id, 'doctor_id' => $doctor->id,
                'description' => $description, 'amount' => $amount, 'charged_at' => $visit->starts_at, 'created_by_user_id' => $reception->id,
            ]);
            Payment::create([
                'patient_id' => $patient->id, 'appointment_id' => $visit->id, 'treatment_id' => $treatment->id, 'doctor_id' => $doctor->id,
                'amount' => $amount, 'method' => $method, 'paid_at' => $visit->starts_at->addHours(2), 'received_by_user_id' => $reception->id,
            ]);
        }

        // Hoy le toca el pilar: la segunda de las tres sesiones.
        if ($todayAt->isToday()) {
            $this->appointment($patient, $doctor, $treatments['implante'], $todayAt, AppointmentStatus::Confirmed, BookingChannel::Reception)
                ->update(['treatment_plan_item_id' => $fixture->id]);
        }
    }

    /**
     * La evaluación: le falta la 36 desde hace dos años y quiere un implante. Queda el plan aceptado.
     *
     * @param  array<string, Treatment>  $treatments
     * @return array{0: Appointment, 1: TreatmentPlanItem}
     */
    private function implantEvaluation(Patient $patient, Doctor $doctor, array $treatments): array
    {
        $first = $this->appointment($patient, $doctor, $treatments['evaluacion-o-primera-consulta'], CarbonImmutable::today()->subDays(104)->setTime(10, 0), AppointmentStatus::Completed);
        $evaluation = Consultation::create([
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'appointment_id' => $first->id,
            'attended_at' => $first->starts_at,
            'chief_complaint' => 'Le falta la muela de abajo a la izquierda desde hace dos años y quiere un implante.',
            'clinical_exam' => 'Brecha en 36 con encía sana. Caries en 17. Restauración antigua en 46 en buen estado.',
            'procedures' => 'Evaluación completa. Se pide tomografía de la zona de 36.',
            'next_steps' => 'Implante en 36 en tres sesiones: cirugía, pilar y corona. Resina en 17.',
            'closed_at' => $first->starts_at->addMinutes(40),
        ]);
        $missingTooth = Icd10Code::where('code', 'K08.1')->value('id');

        if ($missingTooth) {
            $evaluation->diagnoses()->create(['icd10_code_id' => $missingTooth, 'tooth' => '36']);
        }

        $this->implantOdontogram($patient, $doctor, $evaluation, OdontogramType::Initial, 'ausente');

        $plan = $patient->treatmentPlans()->create([
            'doctor_id' => $doctor->id,
            'consultation_id' => $evaluation->id,
            'title' => 'Implante en la pieza 36',
            'status' => TreatmentPlanStatus::Accepted,
            'accepted_at' => $first->starts_at->addHour(),
        ]);
        [$fixture] = $plan->items()->createMany([
            ['treatment_id' => $treatments['implante']->id, 'description' => 'Implante', 'tooth' => '36', 'unit_price' => 3600, 'sessions_planned' => 3, 'sessions_done' => 1, 'session_interval_days' => 60, 'status' => PlanItemStatus::InProgress, 'accepted_at' => $first->starts_at, 'sort_order' => 1],
            ['treatment_id' => $treatments['curacion-con-resina']->id, 'description' => 'Curación con resina', 'tooth' => '17', 'surfaces' => 'O', 'unit_price' => 150, 'status' => PlanItemStatus::Pending, 'accepted_at' => $first->starts_at, 'sort_order' => 2],
        ]);

        return [$first, $fixture];
    }

    /** La cirugía: implante de 4.1 × 10 mm en 36, con su serie del inventario, su receta, su radiografía y el consentimiento. */
    private function implantSurgery(Patient $patient, Doctor $doctor, Treatment $implant, TreatmentPlanItem $fixture, ClinicalFileService $files, ConsentService $consents): Appointment
    {
        $surgery = $this->appointment($patient, $doctor, $implant, CarbonImmutable::today()->subDays(90)->setTime(9, 0), AppointmentStatus::Completed, BookingChannel::Doctor);
        // Se agendó al salir de la evaluación: el consentimiento que firmó antes de la cirugía vale para esa cita.
        $surgery->forceFill(['treatment_plan_item_id' => $fixture->id, 'created_at' => $surgery->starts_at->subDays(14)])->save();
        $visit = Consultation::create([
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'appointment_id' => $surgery->id,
            'attended_at' => $surgery->starts_at,
            'chief_complaint' => 'Cirugía del implante en 36.',
            'vital_signs' => ['blood_pressure' => '120/80', 'heart_rate' => 72],
            'procedures' => 'Anestesia local. Colocación de implante de 4.1 × 10 mm en 36 con buena estabilidad. Tapa de cicatrización y sutura.',
            // Lo que sale en su carné de implantes, con la serie que se descuenta abajo.
            'procedure_details' => ['tooth' => '36', 'brand' => 'Straumann BLT', 'lot' => 'ST-2291', 'diameter' => 4.1, 'length' => 10, 'torque' => 35],
            // La lista de la cirugía: la tomografía revisada y el antibiótico de antes, tomado.
            'surgery_checklist' => ['tomography' => 'reviewed', 'premedication' => 'taken'],
            'indications' => 'Frío las primeras horas, dieta blanda por 3 días, no fumar y no tocar la zona con la lengua.',
            'next_steps' => 'Control a los 7 días para retirar puntos. Pilar en 6 semanas.',
            'closed_at' => $surgery->starts_at->addMinutes(80),
        ]);
        $visit->planItems()->attach($fixture->id);
        $missingTooth = Icd10Code::where('code', 'K08.1')->value('id');

        if ($missingTooth) {
            $visit->diagnoses()->create(['icd10_code_id' => $missingTooth, 'tooth' => '36']);
        }

        $this->implantOdontogram($patient, $doctor, $visit, OdontogramType::Evolution, 'implante');

        $serial = SupplyBatch::query()->where('serial', 'ST-48214')->first();

        if ($serial) {
            app(InventoryService::class)->take($serial->supply, 1, StockMovementType::Use, $doctor->user, ['patient_id' => $patient->id, 'consultation_id' => $visit->id, 'appointment_id' => $surgery->id], $serial);
            StockMovement::query()->where('consultation_id', $visit->id)->update(['created_at' => $surgery->ends_at, 'updated_at' => $surgery->ends_at]);
        }

        $visit->prescriptions()->create([
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'issued_at' => $visit->closed_at,
            'indications' => $visit->indications,
        ])->items()->createMany([
            ['medication' => 'Amoxicilina 500 mg', 'instructions' => '1 cápsula cada 8 horas por 7 días', 'sort_order' => 1],
            ['medication' => 'Ibuprofeno 400 mg', 'instructions' => '1 tableta cada 8 horas por 3 días, después de comer', 'sort_order' => 2],
        ]);
        $files->store($patient, $this->demoImage('periapical-36.jpg'), ClinicalFileType::Xray, $doctor->user, $visit, 'Control del implante en 36', $surgery->starts_at->addMinutes(70));
        $consents->sign($patient, $consents->templateFor($implant), $implant, $consents->defaultSigner($patient), $this->demoSignature(), $doctor->user)
            ->forceFill(['signed_at' => $surgery->starts_at->subMinutes(15)])
            ->save();

        return $surgery;
    }

    /** El odontograma del paciente de implante: en la 36, la pieza ausente (evaluación) o ya el implante (cirugía). */
    private function implantOdontogram(Patient $patient, Doctor $doctor, Consultation $consultation, OdontogramType $type, string $tooth36): void
    {
        $conditions = OdontogramCondition::all()->keyBy('code');

        $patient->odontograms()->create([
            'consultation_id' => $consultation->id,
            'doctor_id' => $doctor->id,
            'type' => $type,
            'dentition' => Dentition::Permanent,
        ])->entries()->createMany([
            ['tooth' => 36, 'odontogram_condition_id' => $conditions[$tooth36]->id, 'state' => ToothState::Good, 'abbreviation' => $tooth36 === 'implante' ? 'IMP' : null],
            ['tooth' => 17, 'surface' => 'O', 'odontogram_condition_id' => $conditions['caries']->id, 'state' => ToothState::Bad, 'abbreviation' => 'CE'],
            ['tooth' => 46, 'surface' => 'O', 'odontogram_condition_id' => $conditions['restauracion']->id, 'state' => ToothState::Good, 'abbreviation' => 'AM'],
        ]);
    }

    /**
     * @template T
     *
     * @param  list<array{0: T, 1: int}>  $options  [valor, peso]
     * @return T
     */
    private function weighted(array $options): mixed
    {
        $roll = mt_rand(1, array_sum(array_column($options, 1)));

        foreach ($options as [$value, $weight]) {
            if (($roll -= $weight) <= 0) {
                return $value;
            }
        }

        return $options[0][0];
    }

    /** Una "radiografía" de muestra: fondo oscuro con dos piezas claras. */
    /** Preguntas de ejemplo para ver la web completa; el consultorio las reemplaza por las suyas. */
    private function faqs(Treatment $whitening): void
    {
        $faqs = [
            ['¿Cuánto cuesta la evaluación?', "La evaluación cuesta S/ 50 e incluye la revisión completa y tu presupuesto.\n\nSi decides hacer el tratamiento con nosotros, la descontamos del total.", null],
            ['¿Cómo pago?', 'En el consultorio, con efectivo, tarjeta, Yape o Plin. No se cobra nada al reservar en la web.', null],
            ['¿Atienden a niños?', 'Sí, desde los 3 años. La primera visita es corta y tranquila para que se acostumbren.', null],
            ['¿Cómo confirmo, cambio o cancelo mi cita?', 'Con el enlace que te enviamos por WhatsApp al reservar. Si faltan más de 24 horas, el cambio se hace al instante.', null],
            ['¿El blanqueamiento daña los dientes?', 'Hecho por un dentista y con el producto adecuado, no daña el esmalte. Algunas personas sienten sensibilidad uno o dos días; pasa sola.', $whitening->id],
        ];

        foreach ($faqs as $i => [$question, $answer, $treatmentId]) {
            Faq::create(['question' => $question, 'answer' => $answer, 'treatment_id' => $treatmentId, 'sort_order' => $i]);
        }
    }

    private function demoImage(string $name): UploadedFile
    {
        $image = imagecreatetruecolor(900, 1200);
        imagefill($image, 0, 0, imagecolorallocate($image, 18, 18, 22));

        foreach ([[300, 170], [600, 190]] as [$x, $gray]) {
            $color = imagecolorallocate($image, $gray, $gray, $gray);
            imagefilledellipse($image, $x, 420, 260, 320, $color);
            imagefilledpolygon($image, [$x - 110, 480, $x + 110, 480, $x + 60, 1050, $x - 60, 1050], $color);
        }

        $path = tempnam(sys_get_temp_dir(), 'demo').'.jpg';
        imagejpeg($image, $path, 90);

        return new UploadedFile($path, $name, 'image/jpeg', null, true);
    }

    /** Un trazo como el de una firma hecha con el dedo. */
    private function demoSignature(): string
    {
        $image = imagecreatetruecolor(600, 200);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagesetthickness($image, 4);
        $ink = imagecolorallocate($image, 15, 23, 42);
        $points = [];

        for ($x = 40; $x <= 560; $x += 8) {
            $points[] = [$x, (int) (110 + 45 * sin($x / 38) * cos($x / 95))];
        }

        foreach (array_slice($points, 1) as $i => [$x, $y]) {
            imageline($image, $points[$i][0], $points[$i][1], $x, $y, $ink);
        }

        ob_start();
        imagepng($image);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    private function appointment(
        Patient $patient,
        Doctor $doctor,
        Treatment $treatment,
        CarbonImmutable $startsAt,
        AppointmentStatus $status,
        BookingChannel $via = BookingChannel::Web,
    ): Appointment {
        $minutes = $doctor->durationFor($treatment);
        [$arrivedAt, $passedAt] = $this->visitTimes($patient, $startsAt);

        return Appointment::create([
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'treatment_id' => $treatment->id,
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addMinutes($minutes),
            'buffer_minutes' => $treatment->bufferMinutes(),
            'status' => $status,
            'booked_via' => $via,
            'is_new_patient' => $treatment->is_evaluation,
            'confirmed_at' => $status === AppointmentStatus::Pending ? null : $startsAt->subDay(),
            'confirmed_via' => $status === AppointmentStatus::Pending ? null : ConfirmationChannel::PatientLink,
            'checked_in_at' => match ($status) {
                AppointmentStatus::CheckedIn => $startsAt->subMinutes(5),
                AppointmentStatus::Completed => $arrivedAt,
                default => null,
            },
            'started_at' => $status === AppointmentStatus::Completed ? $passedAt : null,
            'finished_at' => $status === AppointmentStatus::Completed ? $passedAt->addMinutes($minutes + 5) : null,
        ]);
    }

    /**
     * Cuándo llegó y cuándo pasó a consulta, como en un consultorio de verdad (para el reporte de espera): casi todos
     * llegan unos minutos antes y algunos tarde, el doctor se va atrasando a medida que avanza el turno y, de vez en
     * cuando, recepción no marcó la llegada (entonces queda a la hora en que pasó). Sale siempre igual para la misma
     * cita, sin tocar el azar fijo de la historia.
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    private function visitTimes(Patient $patient, CarbonImmutable $startsAt): array
    {
        $roll = crc32($patient->id.'|'.$startsAt->toDateTimeString());
        // De 20 minutos antes a 5 después.
        $arrivedAt = $startsAt->addSeconds($roll % 1500 - 1200);
        // Hasta 10 minutos, más 4 por cada hora que lleva el turno (la mañana desde las 9, la tarde desde las 15).
        $hoursIntoShift = max(0, $startsAt->hour - ($startsAt->hour >= 15 ? 15 : 9));
        $passedAt = $arrivedAt->max($startsAt)->addSeconds(intdiv($roll, 1500) % 600 + $hoursIntoShift * 240);

        return [$roll % 12 === 0 ? $passedAt : $arrivedAt, $passedAt];
    }

    /**
     * El seguimiento de estos días, para "Por hacer hoy" y Dinero en espera. De los que faltaron, uno dijo que agendaba
     * y ya vino (lo recuperado), otro pidió que le escriban más adelante, otro no contestó y a otro se le escribió por
     * WhatsApp. Además, un presupuesto de implante sin respuesta y uno de blanqueamiento que no le interesó por el precio.
     *
     * @param  array<string, Treatment>  $treatments
     */
    private function followUps(Doctor $doctor, array $treatments, User $reception): void
    {
        $today = CarbonImmutable::today();
        // Días de este mes, para que salgan en el reporte del mes.
        $daysAgo = fn (int $days) => $today->subDays($days)->max($today->startOfMonth());
        $missed = Patient::query()->missedAndNotRebooked()->with('account')->latest('id')->limit(4)->get();
        $contact = fn (Patient $patient, FollowUpResult $result, CarbonImmutable $at, int $quietDays, ?string $note = null) => FollowUpContact::create([
            'patient_id' => $patient->id, 'topic' => FollowUpTopic::Missed, 'doctor_id' => $doctor->id, 'result' => $result, 'note' => $note,
            'next_contact_on' => $at->startOfDay()->addDays($quietDays), 'contacted_at' => $at, 'created_by_user_id' => $reception->id,
        ]);

        if ($cameBack = $missed->get(0)) {
            $treatment = $cameBack->appointments()->missedAndNotRebooked()->with('treatment')->latest('starts_at')->firstOrFail()->treatment;
            $contact($cameBack, FollowUpResult::Booked, $daysAgo(3)->setTime(10, 15), 14);
            $visitDay = $today->subDay()->isSunday() ? $today->subDays(2) : $today->subDay();
            $visit = $this->appointment($cameBack, $doctor, $treatment, $this->freeSlot($doctor, $treatment, $visitDay->max($daysAgo(3))), AppointmentStatus::Completed, BookingChannel::Reception);
            $visit->forceFill(['created_at' => $daysAgo(3)->setTime(10, 20)])->save();
            $cameBack->forceFill(['last_visit_at' => $visit->starts_at])->save();
            Charge::create([
                'patient_id' => $cameBack->id, 'appointment_id' => $visit->id, 'treatment_id' => $treatment->id, 'doctor_id' => $doctor->id,
                'description' => $treatment->name, 'amount' => (float) $treatment->price_from, 'charged_at' => $visit->starts_at->addMinutes(40), 'created_by_user_id' => $reception->id,
            ]);
            Payment::create([
                'patient_id' => $cameBack->id, 'appointment_id' => $visit->id, 'treatment_id' => $treatment->id, 'doctor_id' => $doctor->id,
                'amount' => (float) $treatment->price_from, 'method' => PaymentMethod::Yape, 'paid_at' => $visit->starts_at->addMinutes(50), 'received_by_user_id' => $reception->id,
            ]);
        }

        if ($later = $missed->get(1)) {
            $contact($later, FollowUpResult::Later, $daysAgo(2)->setTime(11, 40), 15, 'Pidió que le escribamos después de la quincena');
        }

        if ($noAnswer = $missed->get(2)) {
            $contact($noAnswer, FollowUpResult::NoAnswer, $daysAgo(1)->setTime(17, 30), 3);
        }

        if ($written = $missed->get(3)) {
            WhatsappMessage::create([
                'account_id' => $written->account_id, 'patient_id' => $written->id, 'template_key' => MessageTemplateKey::MissedVisit,
                'phone' => $written->account?->phone ?? '+51900000000', 'status' => MessageStatus::Sent, 'sent_at' => $daysAgo(1)->setTime(12, 5), 'sent_by_user_id' => $reception->id,
            ]);
        }

        // Dos presupuestos: el del implante sigue sin respuesta; el del blanqueamiento no le interesó por el precio.
        [$waiting, $declined] = Patient::query()->whereNotNull('last_visit_at')->whereDoesntHave('treatmentPlans')->whereNotIn('id', $missed->modelKeys())->orderBy('id')->limit(2)->get()->all();

        foreach ([[$waiting, 'implante', 9], [$declined, 'blanqueamiento', 12]] as [$patient, $slug, $days]) {
            $plan = TreatmentPlan::create(['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'title' => $treatments[$slug]->name, 'status' => TreatmentPlanStatus::Proposed, 'proposed_at' => $today->subDays($days)->setTime(12, 0)]);
            $plan->items()->create(['treatment_id' => $treatments[$slug]->id, 'description' => $treatments[$slug]->name, 'unit_price' => (float) $treatments[$slug]->price_from]);
        }

        app(FollowUpResults::class)->record($declined, FollowUpTopic::Proposed, ['result' => FollowUpResult::Declined, 'reason' => FollowUpReason::Price, 'note' => 'Prefiere esperar al próximo año'], $reception);
    }

    /**
     * Tres atenciones con la historia incompleta, para Atenciones › Incompletas y la tarjeta de Hoy: dos del último
     * día de atención, que todavía se pueden reabrir (a la extracción le faltan las indicaciones; a la evaluación,
     * el diagnóstico), y una de la semana pasada sin nota de evolución, que ya no.
     *
     * @param  array<string, Treatment>  $treatments
     */
    private function incompleteVisits(Doctor $doctor, array $treatments, User $reception): void
    {
        $today = CarbonImmutable::today();
        $lastWorkday = $today->subDay()->isSunday() ? $today->subDays(2) : $today->subDay();
        $lastWeek = $today->subDays(6)->isSunday() ? $today->subDays(7) : $today->subDays(6);
        $code = fn (string $code) => Icd10Code::where('code', $code)->value('id');

        $visits = [
            ['Jorge Luis', 'Salazar Ríos', 'extraccion-simple', $lastWorkday, [
                'chief_complaint' => 'Le quedó un resto de muela arriba a la derecha y le molesta al masticar.',
                'clinical_exam' => 'Resto radicular de 16 con movilidad. Encía sin inflamación.',
                'procedures' => 'Anestesia infiltrativa con lidocaína 2 %. Extracción del resto radicular sin complicaciones. Hemostasia con gasa.',
                'procedure_details' => ['tooth' => '16', 'anesthetic' => 'Lidocaína 2 %', 'cartridges' => 1, 'complications' => 'Ninguna'],
            ], ['K08.3', '16']],
            ['Milagros', 'Huanca Flores', 'evaluacion-o-primera-consulta', $lastWorkday, [
                'chief_complaint' => 'Quiere saber por qué le sangran las encías al cepillarse.',
                'clinical_exam' => 'Encías inflamadas en el sector anterior inferior, con sarro abundante. Sin caries visibles.',
                'next_steps' => 'Limpieza con destartraje y control en un mes.',
            ], null],
            ['Ricardo', 'Torres Cáceres', 'curacion-con-resina', $lastWeek, [
                'chief_complaint' => 'Sensibilidad al frío en una muela de abajo.',
                'clinical_exam' => 'Caries de esmalte y dentina en la cara oclusal de 46.',
            ], ['K02.1', '46']],
        ];

        foreach ($visits as [$firstName, $lastName, $slug, $day, $written, $diagnosis]) {
            $treatment = $treatments[$slug];
            $patient = Patient::factory()->create(['first_name' => $firstName, 'last_name' => $lastName]);
            $appointment = $this->appointment($patient, $doctor, $treatment, $this->freeSlot($doctor, $treatment, $day, latestFirst: true), AppointmentStatus::Completed, BookingChannel::Reception);
            $patient->forceFill(['first_visit_at' => $appointment->starts_at, 'last_visit_at' => $appointment->starts_at])->save();
            $consultation = Consultation::create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'appointment_id' => $appointment->id,
                'attended_at' => $appointment->starts_at,
                ...$written,
                'closed_at' => $appointment->starts_at->addMinutes(40),
            ]);
            $consultation->treatments()->attach($treatment->id);

            if ($diagnosis) {
                $consultation->diagnoses()->create(['icd10_code_id' => $code($diagnosis[0]), 'tooth' => $diagnosis[1]]);
            }

            $price = (float) $treatment->price_from;
            Charge::create([
                'patient_id' => $patient->id, 'appointment_id' => $appointment->id, 'consultation_id' => $consultation->id, 'treatment_id' => $treatment->id, 'doctor_id' => $doctor->id,
                'description' => $treatment->name, 'amount' => $price, 'charged_at' => $consultation->closed_at, 'created_by_user_id' => $reception->id,
            ]);
            Payment::create([
                'patient_id' => $patient->id, 'appointment_id' => $appointment->id, 'treatment_id' => $treatment->id, 'doctor_id' => $doctor->id,
                'amount' => $price, 'method' => PaymentMethod::Yape, 'paid_at' => $consultation->closed_at->addMinutes(10), 'received_by_user_id' => $reception->id,
            ]);
        }
    }

    /** La primera hora libre del doctor ese día para el tratamiento (o la última, con latestFirst): la demo no cruza citas. */
    private function freeSlot(Doctor $doctor, Treatment $treatment, CarbonImmutable $day, bool $latestFirst = false): CarbonImmutable
    {
        $hours = [9, 10, 11, 12, 15, 16, 17, 18];

        foreach ($latestFirst ? array_reverse($hours) : $hours as $hour) {
            foreach ([0, 30] as $minute) {
                $at = $day->setTime($hour, $minute);

                if (! Appointment::query()->whereBelongsTo($doctor)->where('starts_at', '<', $at->addMinutes($doctor->durationFor($treatment)))->where('ends_at', '>', $at)->exists()) {
                    return $at;
                }
            }
        }

        return $day->setTime(19, 0);
    }

    private function nextWorkday(CarbonImmutable $date): CarbonImmutable
    {
        return $date->isSunday() ? $date->addDay() : $date;
    }
}
