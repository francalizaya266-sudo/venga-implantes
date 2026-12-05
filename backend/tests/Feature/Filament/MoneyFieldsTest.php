<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Settings;
use App\Filament\Resources\Expenses\Pages\ManageExpenses;
use App\Models\Expense;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Finder\SplFileInfo;
use Tests\TestCase;

/**
 * Los montos en soles son campos de texto con teclado numérico (MoneyInput) y no campos de tipo número: la rueda del
 * mouse y las flechas ya no cambian la cifra (al cobrar, 4148 pasaba a 4147), y al salir del campo se ven con
 * separador de miles (number-fields.js). El servidor sigue recibiendo y revisando el número solo.
 */
class MoneyFieldsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_an_amount_is_a_text_field_with_the_numeric_keyboard(): void
    {
        $this->actingAs(User::factory()->reception()->create());

        Livewire::test(ManageExpenses::class)
            ->mountAction('create')
            ->assertMountedActionModalSeeHtml(['type="text" wire:model="mountedActions.0.data.amount"', 'inputmode="decimal"', 'data-money="2"']);
    }

    public function test_an_amount_in_whole_soles_is_shown_without_cents(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(Settings::class)->assertSeeHtml('data-money="0"');
    }

    public function test_an_amount_with_cents_is_saved_as_typed(): void
    {
        $this->actingAs(User::factory()->reception()->create());

        Livewire::test(ManageExpenses::class)
            ->callAction('create', ['description' => 'Corona de Rosa Quispe', 'amount' => '1500.50'])
            ->assertHasNoActionErrors();

        $this->assertSame('1500.50', Expense::sole()->amount);
    }

    #[DataProvider('amountsThatAreNotANumber')]
    public function test_an_amount_that_is_not_a_plain_number_is_rejected_and_says_how_to_write_it(string $amount, string $message): void
    {
        $this->actingAs(User::factory()->reception()->create());

        Livewire::test(ManageExpenses::class)
            ->callAction('create', ['description' => 'Corona de Rosa Quispe', 'amount' => $amount])
            ->assertHasActionErrors(['amount' => $message]);

        $this->assertSame(0, Expense::count());
    }

    /** @return array<string, array{string, string}> */
    public static function amountsThatAreNotANumber(): array
    {
        return [
            'con separador de miles' => ['1,500.50', 'Escribe el monto solo con números y sin separador de miles, por ejemplo 1500.50.'],
            'con letras' => ['mil quinientos', 'Escribe el monto solo con números y sin separador de miles, por ejemplo 1500.50.'],
            'con tres decimales' => ['12.345', 'Escribe el monto con dos decimales como máximo, por ejemplo 1500.50.'],
        ];
    }

    public function test_every_amount_in_soles_of_the_panel_is_a_money_field(): void
    {
        $filesWithAPlainSolesField = collect(File::allFiles(app_path('Filament')))
            ->reject(fn (SplFileInfo $file) => $file->getFilename() === 'MoneyInput.php')
            ->filter(fn (SplFileInfo $file) => str_contains($file->getContents(), "->prefix('S/')"))
            ->map(fn (SplFileInfo $file) => $file->getRelativePathname())
            ->values()
            ->all();

        $this->assertSame([], $filesWithAPlainSolesField);
    }

    public function test_every_panel_screen_brings_the_script_that_keeps_the_mouse_wheel_from_changing_numbers(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get(Settings::getUrl())
            ->assertOk()
            ->assertSee('js/number-fields.js');

        $script = (string) file_get_contents(public_path('js/number-fields.js'));

        $this->assertStringContainsString("addEventListener('wheel'", $script);
        $this->assertStringContainsString('window.moneyField', $script);
    }
}
