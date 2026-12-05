<?php

namespace Tests\Feature\Filament;

use App\Enums\DocumentType;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Settings;
use App\Filament\Resources\Doctors\Pages\CreateDoctor;
use App\Filament\Resources\Patients\Pages\CreatePatient;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Los campos le dicen al navegador qué piden (auditoría de diciembre de 2026): 389 de 392 no lo hacían. El navegador
 * ofrecía el nombre o el celular de quien atiende en los datos del paciente, y el DNI, el RUC y el COP abrían el
 * teclado de letras en el celular.
 */
class FieldsAskForTheRightKeyboardTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_patient_fields_do_not_offer_what_the_browser_remembers(): void
    {
        $this->actingAs(User::factory()->reception()->create());

        $html = Livewire::test(CreatePatient::class)->html();

        preg_match_all('/<(?:input|textarea)\b[^>]*>/', $html, $fields);
        $typed = array_filter($fields[0], fn (string $field): bool => preg_match('/type="(?:hidden|checkbox|radio|file)"/', $field) !== 1);

        $this->assertNotEmpty($typed);
        $this->assertSame([], array_values(array_filter($typed, fn (string $field): bool => ! str_contains($field, 'autocomplete="off"'))));
    }

    public function test_signing_in_still_offers_the_saved_email_and_password(): void
    {
        Livewire::test(Login::class)
            ->assertSeeHtml('autocomplete="on"')
            ->assertSeeHtml('autocomplete="current-password"');
    }

    public function test_the_dni_opens_the_number_keyboard_and_a_passport_the_one_with_letters(): void
    {
        $this->actingAs(User::factory()->reception()->create());

        $page = Livewire::test(CreatePatient::class);

        $this->assertStringContainsString('inputmode="numeric"', $this->field($page->html(), 'document_number'));

        $page->fillForm(['document_type' => DocumentType::Passport->value]);

        $this->assertStringNotContainsString('inputmode', $this->field($page->html(), 'document_number'));
    }

    public function test_the_ruc_and_the_professional_numbers_open_the_number_keyboard(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->assertStringContainsString('inputmode="numeric"', $this->field(Livewire::test(Settings::class)->html(), 'clinic.ruc'));

        $doctor = Livewire::test(CreateDoctor::class)->html();

        $this->assertStringContainsString('inputmode="numeric"', $this->field($doctor, 'cop_number'));
        $this->assertStringContainsString('inputmode="numeric"', $this->field($doctor, 'rne_number'));
    }

    /** La etiqueta <input> del campo, tal como llega al navegador. */
    private function field(string $html, string $name): string
    {
        $this->assertSame(1, preg_match('/<input\b[^>]*id="[^"]*'.preg_quote($name, '/').'"[^>]*>/', $html, $found), "No está el campo {$name}.");

        return $found[0];
    }
}
