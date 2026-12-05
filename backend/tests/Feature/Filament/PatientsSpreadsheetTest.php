<?php

namespace Tests\Feature\Filament;

use App\Enums\AppointmentOrigin;
use App\Enums\DocumentType;
use App\Filament\Actions\ExportPatientsAction;
use App\Filament\Resources\Patients\Pages\ListPatients;
use App\Models\Account;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Charge;
use App\Models\Patient;
use App\Models\Treatment;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Tests\Concerns\CreatesAgenda;
use Tests\TestCase;

/**
 * Pacientes como una hoja de cálculo: cada dato en su columna (las que no se ven, en "Columnas"), filtros por distrito
 * y por cómo nos conoció, y la lista tal como se ve, descargada en Excel por quien administra.
 */
class PatientsSpreadsheetTest extends TestCase
{
    use CreatesAgenda, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeMonday();
    }

    public function test_every_piece_of_data_has_its_column_and_the_rest_wait_in_columns(): void
    {
        $this->actingAs(User::factory()->reception()->create());

        $page = Livewire::test(ListPatients::class)->assertSee('Columnas');
        $table = $page->instance()->getTable();
        $hidden = fn (array $names): array => collect($names)->mapWithKeys(fn (string $name) => [$name => $table->getColumn($name)?->isToggledHidden()])->all();

        // A la vista, lo de todos los días; con "Columnas", todo lo demás que se sabe de cada uno.
        $this->assertSame(
            ['document_number' => false, 'account.phone' => false, 'birth_date' => false, 'next_appointment_at' => false, 'last_visit_at' => false],
            $hidden(['document_number', 'account.phone', 'birth_date', 'next_appointment_at', 'last_visit_at']),
        );
        $this->assertSame(
            ['sex' => true, 'district' => true, 'first_visit_at' => true, 'origin' => true, 'email' => true, 'address' => true, 'occupation' => true, 'emergency_contact_name' => true, 'guardian_name' => true, 'created_at' => true],
            $hidden(['sex', 'district', 'first_visit_at', 'origin', 'email', 'address', 'occupation', 'emergency_contact_name', 'guardian_name', 'created_at']),
        );
    }

    public function test_the_document_column_says_the_type_only_when_it_is_not_a_dni(): void
    {
        $dni = Patient::factory()->create(['document_type' => DocumentType::Dni, 'document_number' => '45678912']);
        $foreigner = Patient::factory()->create(['document_type' => DocumentType::ForeignerCard, 'document_number' => '001234567']);
        $passport = Patient::factory()->create(['document_type' => DocumentType::Passport, 'document_number' => 'AB123456']);
        $this->actingAs(User::factory()->reception()->create());

        Livewire::test(ListPatients::class)
            ->assertTableColumnFormattedStateSet('document_number', '45678912', $dni)
            ->assertTableColumnFormattedStateSet('document_number', 'CE 001234567', $foreigner)
            ->assertTableColumnFormattedStateSet('document_number', 'Pasaporte AB123456', $passport);
    }

    public function test_the_list_filters_by_district_and_by_how_they_found_us(): void
    {
        $miraflores = Patient::factory()->create(['district' => 'Miraflores', 'origin' => AppointmentOrigin::Instagram]);
        $lince = Patient::factory()->create(['district' => 'Lince', 'origin' => AppointmentOrigin::Instagram]);
        $referred = Patient::factory()->create(['district' => 'Miraflores', 'origin' => AppointmentOrigin::Referral]);
        $this->actingAs(User::factory()->reception()->create());

        Livewire::test(ListPatients::class)
            ->filterTable('district', 'Miraflores')
            ->assertCanSeeTableRecords([$miraflores, $referred])
            ->assertCanNotSeeTableRecords([$lince])
            ->filterTable('origin', AppointmentOrigin::Instagram->value)
            ->assertCanSeeTableRecords([$miraflores])
            ->assertCanNotSeeTableRecords([$lince, $referred]);
    }

    public function test_the_admin_downloads_the_list_as_it_is_seen_with_all_its_data(): void
    {
        $account = Account::factory()->create(['phone' => '+51987654321']);
        $rosa = Patient::factory()->for($account)->create([
            'first_name' => 'Rosa María', 'last_name' => 'Quispe', 'document_type' => DocumentType::Dni, 'document_number' => '45678912',
            'birth_date' => '1990-11-02', 'district' => 'San Isidro', 'origin' => AppointmentOrigin::Instagram, 'email' => 'rosa@correo.pe',
            'emergency_contact_name' => 'Luis Quispe', 'emergency_contact_phone' => '+51911222333',
            'first_visit_at' => '2025-01-10 09:00', 'last_visit_at' => '2026-10-20 10:00',
        ]);
        Patient::factory()->dependentOf($account)->create(['first_name' => 'Mateo', 'last_name' => 'Quispe']);
        Patient::factory()->create(['first_name' => 'Ana', 'last_name' => 'Torres']);
        Appointment::factory()->for($rosa)->for(Treatment::factory())->at('2026-11-04 10:00')->confirmed()->create();
        Charge::factory()->for($rosa)->create(['amount' => 120]);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        // Lo buscado se respeta: sale la familia Quispe, no Ana.
        $page = Livewire::test(ListPatients::class)
            ->searchTable('Quispe')
            ->callAction('exportPatients')
            ->assertFileDownloaded('pacientes_2026-11-02.xlsx');

        // En el orden de la lista: por apellido y nombre.
        $rows = $this->rows(base64_decode($page->effects['download']['content']));
        [$header, $son, $mother] = $rows;

        $this->assertCount(3, $rows);
        $this->assertSame(['Apellidos', 'Nombres', 'Documento', 'N.º de documento', 'Fecha de nacimiento', 'Edad', 'Sexo', 'Celular', 'De quién es el celular'], array_slice($header, 0, 9));
        $this->assertSame(['Quispe', 'Rosa María', 'DNI', '45678912', '02/11/1990', 36], [...array_slice($mother, 0, 4), $mother[4]->format('d/m/Y'), $mother[5]]);
        $this->assertSame(['987 654 321', 'Suyo', 'rosa@correo.pe', 'San Isidro', 'Instagram'], [$mother[7], $mother[8], $mother[9], $mother[11], $mother[13]]);
        $this->assertSame(['20/10/2026', '04/11/2026', '10:00', 120.0], [$mother[15]->format('d/m/Y'), $mother[16]->format('d/m/Y'), $mother[17], (float) $mother[18]]);
        $this->assertSame(['Luis Quispe', '911 222 333'], [$mother[19], $mother[21]]);
        $this->assertSame(['Mateo', '987 654 321', 'Hijo(a)'], [$son[1], $son[7], $son[8]]);

        // Queda en la auditoría quién la descargó.
        $this->assertTrue(AuditLog::query()->where('event', ExportPatientsAction::EVENT)->where('user_id', $admin->id)->exists());
    }

    public function test_only_the_admin_can_download_everyone_s_data(): void
    {
        $this->actingAs(User::factory()->reception()->create());

        Livewire::test(ListPatients::class)
            ->assertActionHidden('exportPatients');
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
