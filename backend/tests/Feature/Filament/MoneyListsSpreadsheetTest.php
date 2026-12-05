<?php

namespace Tests\Feature\Filament;

use App\Enums\ExpenseCategory;
use App\Enums\PaymentMethod;
use App\Filament\Actions\ExportBalancesAction;
use App\Filament\Actions\ExportExpensesAction;
use App\Filament\Actions\ExportPaymentsAction;
use App\Filament\Pages\OwingBalances;
use App\Filament\Resources\Expenses\Pages\ManageExpenses;
use App\Filament\Resources\Payments\Pages\ManagePayments;
use App\Filament\Support\ChangeHistory;
use App\Models\Account;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Charge;
use App\Models\Doctor;
use App\Models\Expense;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Treatment;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Tests\Concerns\CreatesAgenda;
use Tests\TestCase;

/**
 * Caja, gastos y saldos pendientes en Excel, como la lista de pacientes: la lista tal como se ve, con el total al
 * final y lo anulado marcado, descargada solo por quien administra y anotada en la auditoría.
 */
class MoneyListsSpreadsheetTest extends TestCase
{
    use CreatesAgenda, LazilyRefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeMonday();
        $this->admin = User::factory()->admin()->create();
    }

    public function test_the_admin_downloads_caja_as_it_is_seen_with_the_voided_ones_marked(): void
    {
        $rosa = Patient::factory()->create(['first_name' => 'Rosa', 'last_name' => 'Quispe']);
        $reception = User::factory()->reception()->create(['name' => 'Carla Ríos']);
        $doctor = Doctor::factory()->create(['name' => 'Dra. Lucía Paredes']);
        $filling = Treatment::factory()->create(['name' => 'Curación con resina']);
        Payment::factory()->for($rosa)->for($doctor)->for($filling)->create(['amount' => 150, 'method' => PaymentMethod::Yape, 'reference' => '0045', 'paid_at' => '2026-11-01 10:40', 'received_by_user_id' => $reception->id]);
        Payment::factory()->create(['amount' => 80, 'method' => PaymentMethod::Cash, 'paid_at' => '2026-10-31 17:15', 'voided_at' => '2026-10-31 18:00', 'void_reason' => 'Se cobró dos veces']);
        Payment::factory()->for($rosa)->create(['amount' => -50, 'method' => PaymentMethod::Cash, 'paid_at' => '2026-10-30 12:00', 'notes' => 'Devolución de la limpieza']);
        // Fuera de los últimos 7 días que muestra la lista: no sale.
        Payment::factory()->create(['amount' => 300, 'paid_at' => '2026-10-20 09:00']);
        $this->actingAs($this->admin);

        $page = Livewire::test(ManagePayments::class)
            ->callAction('exportPayments')
            ->assertFileDownloaded('caja_2026-11-02.xlsx');

        // En el orden de la lista (lo más reciente primero) y con el total sin el anulado: 150 - 50.
        [$header, $paid, $voided, $refund, $total] = $this->rows(base64_decode($page->effects['download']['content']));

        $this->assertSame(['Fecha', 'Hora', 'Paciente', 'Concepto', 'Doctor', 'Medio de pago', 'N.º de operación', 'Monto', 'Anulado', 'Registró', 'Nota'], $header);
        $this->assertSame(['01/11/2026', '10:40', 'Rosa Quispe', 'Curación con resina', 'Dra. Lucía Paredes', 'Yape', '0045', 150.0, '', 'Carla Ríos'], [$paid[0]->format('d/m/Y'), ...array_slice($paid, 1, 6), (float) $paid[7], $paid[8], $paid[9]]);
        $this->assertSame([80.0, 'Sí: Se cobró dos veces'], [(float) $voided[7], $voided[8]]);
        $this->assertSame(['Devolución', -50.0, 'Devolución de la limpieza'], [$refund[3], (float) $refund[7], $refund[10]]);
        $this->assertSame(['Total (sin anulados)', 100.0], [$total[0], (float) $total[7]]);

        // Queda en la auditoría, dicho en palabras.
        $log = AuditLog::query()->where('event', ExportPaymentsAction::EVENT)->where('user_id', $this->admin->id)->sole();
        $this->assertSame('Descargó la caja en Excel', ChangeHistory::summary($log));
    }

    public function test_the_admin_downloads_this_month_s_expenses_with_the_voided_ones_marked(): void
    {
        $carla = User::factory()->reception()->create(['name' => 'Carla Ríos']);
        Expense::factory()->create(['description' => 'Corona de Rosa Quispe', 'category' => ExpenseCategory::Laboratory, 'amount' => 120, 'method' => PaymentMethod::Transfer, 'spent_at' => '2026-11-01 12:30', 'paid_by_user_id' => $carla->id]);
        Expense::factory()->create(['description' => 'Recibo de luz', 'category' => ExpenseCategory::Utilities, 'amount' => 50, 'spent_at' => '2026-11-01 09:00', 'voided_at' => '2026-11-01 10:00', 'void_reason' => 'Era de octubre']);
        // Del mes pasado: la lista muestra este mes.
        Expense::factory()->create(['description' => 'Alquiler de octubre', 'category' => ExpenseCategory::Rent, 'amount' => 1500, 'spent_at' => '2026-10-05 10:00']);
        $this->actingAs($this->admin);

        $page = Livewire::test(ManageExpenses::class)
            ->callAction('exportExpenses')
            ->assertFileDownloaded('gastos_2026-11-02.xlsx');

        [$header, $crown, $light, $total] = $this->rows(base64_decode($page->effects['download']['content']));

        $this->assertSame(['Fecha', 'Hora', 'Gasto', 'Tipo de gasto', 'Se pagó con', 'Monto', 'Anulado', 'Anotó'], $header);
        $this->assertSame(['01/11/2026', '12:30', 'Corona de Rosa Quispe', 'Laboratorio dental', 'Transferencia', 120.0, '', 'Carla Ríos'], [$crown[0]->format('d/m/Y'), ...array_slice($crown, 1, 4), (float) $crown[5], $crown[6], $crown[7]]);
        $this->assertSame(['Recibo de luz', 'Sí: Era de octubre'], [$light[2], $light[6]]);
        $this->assertSame(['Total (sin anulados)', 120.0], [$total[0], (float) $total[5]]);
        $this->assertTrue(AuditLog::query()->where('event', ExportExpensesAction::EVENT)->where('user_id', $this->admin->id)->exists());
    }

    public function test_the_admin_downloads_who_owes_how_much_since_when_and_for_what(): void
    {
        $marta = Patient::factory()->for(Account::factory()->create(['phone' => '+51912345670']))->create([
            'first_name' => 'Marta', 'last_name' => 'Quispe', 'document_number' => '45678912', 'last_visit_at' => '2026-10-20 10:00',
        ]);
        Charge::factory()->for($marta)->create(['description' => 'Limpieza dental', 'amount' => 120, 'charged_at' => '2026-10-01 10:00']);
        Charge::factory()->for($marta)->create(['description' => 'Curación con resina · pieza 16 (O)', 'amount' => 150, 'charged_at' => '2026-10-15 11:00']);
        Payment::factory()->for($marta)->create(['amount' => 200, 'paid_at' => '2026-10-20 10:30']);
        // Un pago anulado no es su último pago ni descuenta.
        Payment::factory()->for($marta)->create(['amount' => 70, 'paid_at' => '2026-10-25 10:00', 'voided_at' => '2026-10-25 11:00', 'void_reason' => 'Era de otra paciente']);
        Appointment::factory()->for($marta)->for(Treatment::factory())->at('2026-11-04 10:00')->confirmed()->create();
        $ana = Patient::factory()->create(['first_name' => 'Ana', 'last_name' => 'Torres']);
        Charge::factory()->for($ana)->create(['description' => 'Endodoncia', 'amount' => 300, 'charged_at' => '2026-09-10 09:00']);
        // Al día: no sale.
        $settled = Patient::factory()->create();
        Charge::factory()->for($settled)->create(['amount' => 80]);
        Payment::factory()->for($settled)->create(['amount' => 80]);
        $this->actingAs($this->admin);

        $page = Livewire::test(OwingBalances::class)
            ->callAction('exportBalances')
            ->assertFileDownloaded('saldos-pendientes_2026-11-02.xlsx');

        // Primero quien más debe, como en la lista. Los 200 pagados cubren la limpieza y parte de la curación.
        [$header, $first, $second, $total] = $this->rows(base64_decode($page->effects['download']['content']));

        $this->assertSame(['Apellidos', 'Nombres', 'Celular', 'Debe', 'Debe desde', 'Último pago', 'Última visita', 'Próxima cita', 'Documento', 'N.º de documento', 'Qué debe'], $header);
        $this->assertSame(['Torres', 300.0, '10/09/2026', '', 'Endodoncia: S/ 300.00 (10/09/2026)'], [$first[0], (float) $first[3], $first[4]->format('d/m/Y'), $first[5], $first[10]]);
        $this->assertSame(['Quispe', 'Marta', '912 345 670', 70.0], [$second[0], $second[1], $second[2], (float) $second[3]]);
        $this->assertSame(['15/10/2026', '20/10/2026', '20/10/2026', '04/11/2026'], array_map(fn ($date) => $date->format('d/m/Y'), array_slice($second, 4, 4)));
        $this->assertSame(['DNI', '45678912', 'Curación con resina · pieza 16 (O): S/ 70.00 (15/10/2026)'], array_slice($second, 8, 3));
        $this->assertSame(['Total', '', '', 370.0], [...array_slice($total, 0, 3), (float) $total[3]]);
        $this->assertTrue(AuditLog::query()->where('event', ExportBalancesAction::EVENT)->where('user_id', $this->admin->id)->exists());
    }

    public function test_an_empty_list_says_so_instead_of_downloading_an_empty_sheet(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(ManagePayments::class)
            ->callAction('exportPayments')
            ->assertNotified('No hay pagos en esta lista')
            ->assertNoFileDownloaded();

        $this->assertFalse(AuditLog::query()->where('event', ExportPaymentsAction::EVENT)->exists());
    }

    public function test_only_the_admin_can_download_the_money_lists(): void
    {
        $this->actingAs(User::factory()->reception()->create());

        Livewire::test(ManagePayments::class)->assertActionHidden('exportPayments')->assertActionVisible('registerPayment');
        Livewire::test(ManageExpenses::class)->assertActionHidden('exportExpenses');
        Livewire::test(OwingBalances::class)->assertActionHidden('exportBalances');
    }

    /** @return list<list<mixed>> Las filas de la primera hoja del Excel. */
    private function rows(string $xlsx): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'export');
        file_put_contents($path, $xlsx);
        $reader = new XlsxReader;
        $reader->open($path);
        $rows = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }

            break;
        }

        $reader->close();
        unlink($path);

        return $rows;
    }
}
