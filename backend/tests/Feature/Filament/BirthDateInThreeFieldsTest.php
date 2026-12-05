<?php

namespace Tests\Feature\Filament;

use App\Filament\Forms\BirthDateInput;
use App\Filament\Resources\Patients\Pages\CreatePatient;
use App\Filament\Resources\Patients\Pages\EditPatient;
use App\Filament\Resources\Reviews\Pages\ManageReviews;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesAgenda;
use Tests\TestCase;

/**
 * La fecha de nacimiento se escribe en día, mes y año, como en la reserva de la web (auditoría de diciembre de 2026).
 * Con el calendario del navegador, en una computadora en inglés se leía mm/dd/aaaa y llegar a 1985 tomaba decenas de
 * toques. Las demás fechas usan el calendario del panel, que se lee igual en cualquier computadora.
 */
class BirthDateInThreeFieldsTest extends TestCase
{
    use CreatesAgenda, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeMonday();
    }

    public function test_the_birth_date_is_asked_as_day_month_and_year(): void
    {
        $this->actingAs(User::factory()->reception()->create());

        Livewire::test(CreatePatient::class)
            ->assertSeeHtmlInOrder(['aria-label="Día"', 'aria-label="Mes"', '<option value="4">Abril</option>', 'aria-label="Año"'])
            ->assertDontSeeHtml('type="date"');
    }

    public function test_a_saved_birth_date_comes_back_in_its_three_fields_and_is_saved_the_same(): void
    {
        $rosa = Patient::factory()->create(['birth_date' => '1956-01-20']);
        $this->actingAs(User::factory()->reception()->create());

        Livewire::test(EditPatient::class, ['record' => $rosa->getRouteKey()])
            ->assertSchemaStateSet(['birth_date' => '1956-01-20'])
            ->assertSee('20 de enero de 1956 · 70 años')
            ->fillForm(['birth_date' => '1956-02-20'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('1956-02-20', $rosa->refresh()->birth_date->toDateString());
    }

    public function test_leaving_the_three_fields_empty_saves_no_birth_date(): void
    {
        $rosa = Patient::factory()->create(['birth_date' => '1956-01-20']);
        $this->actingAs(User::factory()->reception()->create());

        Livewire::test(EditPatient::class, ['record' => $rosa->getRouteKey()])
            ->fillForm(['birth_date' => null])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($rosa->refresh()->birth_date);
    }

    #[DataProvider('datesThatCannotBeSaved')]
    public function test_a_birth_date_that_cannot_be_is_not_saved_and_says_what_to_fix(string $typed, string $message): void
    {
        $this->actingAs(User::factory()->reception()->create());

        Livewire::test(CreatePatient::class)
            ->fillForm(['first_name' => 'Lucía', 'last_name' => 'Quispe', 'birth_date' => $typed])
            // A medio escribir o imposible, no se lee en palabras ni cuenta para pedir apoderado.
            ->assertDontSee('años')
            ->call('create')
            ->assertHasFormErrors(['birth_date' => $message]);

        $this->assertSame(0, Patient::query()->count());
    }

    /** @return array<string, array{string, string}> */
    public static function datesThatCannotBeSaved(): array
    {
        return [
            'the year is missing' => [BirthDateInput::INCOMPLETE, 'Completa el día, el mes y el año, o deja los tres vacíos.'],
            '31 of february' => ['1985-02-31', 'Esa fecha no existe. Revisa el día y el mes.'],
            'tomorrow' => ['2026-11-03', 'La fecha de nacimiento no puede ser futura.'],
            'a year with a typo' => ['0985-04-12', 'Revisa el año. Va con sus cuatro cifras.'],
        ];
    }

    public function test_the_other_dates_use_the_calendar_of_the_panel(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(ManageReviews::class)
            ->mountAction('create')
            ->assertDontSeeHtml('type="date"');
    }
}
