<?php

namespace Tests\Feature\Filament;

use App\Enums\MessageTemplateKey;
use App\Filament\Resources\MessageTemplates\Pages\ManageMessageTemplates;
use App\Models\MessageTemplate;
use App\Models\Setting;
use App\Models\User;
use App\Services\WhatsApp\WhatsAppOutbox;
use Database\Seeders\CatalogSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NoticeTextsPanelTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_editing_a_notice_explains_only_the_data_that_notice_can_fill(): void
    {
        $this->seed(CatalogSeeder::class);
        $this->actingAs(User::factory()->admin()->create());
        $reminder = MessageTemplate::where('key', MessageTemplateKey::Reminder)->sole();
        $prescription = MessageTemplate::where('key', MessageTemplateKey::Prescription)->sole();

        Livewire::test(ManageMessageTemplates::class)
            ->mountAction(TestAction::make('edit')->table($reminder))
            ->assertMountedActionModalSee(['En este aviso puedes usar:', '{donde}', 'la dirección del consultorio', '{indicaciones}', '{enlace}'])
            ->assertMountedActionModalDontSee(['{receta}', '{cuota}', '{cobrado}']);

        Livewire::test(ManageMessageTemplates::class)
            ->mountAction(TestAction::make('edit')->table($prescription))
            ->assertMountedActionModalSee(['{receta}', 'los medicamentos con sus indicaciones'])
            ->assertMountedActionModalDontSee(['{donde}', '{cuando}', '{enlace}']);
    }

    public function test_editing_a_notice_shows_how_it_reaches_the_patient_with_example_data(): void
    {
        $this->seed(CatalogSeeder::class);
        Setting::set('clinic.name', 'Clínica Sonrisa');
        Setting::set('clinic.address', 'Jr. Apurímac 648');
        $this->actingAs(User::factory()->admin()->create());
        $scheduled = MessageTemplate::where('key', MessageTemplateKey::AppointmentScheduled)->sole();

        Livewire::test(ManageMessageTemplates::class)
            ->mountAction(TestAction::make('edit')->table($scheduled))
            ->assertMountedActionModalSee([
                'Así le llega al paciente',
                'Hola María, te escribimos de Clínica Sonrisa.',
                'Tu próxima cita de limpieza dental es el lunes 16 de noviembre a las 4:00',
                'con Dra. Ana Torres.',
                'Te esperamos en Jr. Apurímac 648',
                'Con datos de ejemplo.',
            ])
            ->assertMountedActionModalDontSee('no es un dato de este aviso')
            // Lo que se escribe se ve enseguida, y una palabra mal escrita se avisa: saldría tal cual.
            ->fillForm(['body' => 'Hola {nonbre}, te esperamos el {fecha}. {total}'])
            ->assertMountedActionModalSee([
                'Hola {nonbre}, te esperamos el lunes 16 de noviembre. {total}',
                '{nonbre}, {total} no son datos de este aviso: saldrían tal cual.',
            ]);
    }

    public function test_each_data_of_a_notice_is_added_with_a_button_where_the_cursor_is(): void
    {
        $this->seed(CatalogSeeder::class);
        $this->actingAs(User::factory()->admin()->create());
        $receipt = MessageTemplate::where('key', MessageTemplateKey::PaymentReceipt)->sole();

        $window = Livewire::test(ManageMessageTemplates::class)
            ->mountAction(TestAction::make('edit')->table($receipt))
            ->assertMountedActionModalSee('Agregar un dato:');

        $html = html_entity_decode($window->getMountedActionModalHtml(), ENT_QUOTES);

        // Cada botón escribe su dato en el cuadro de su mismo campo, y solo están los de este aviso.
        foreach (array_keys(MessageTemplateKey::PaymentReceipt->placeholders()) as $placeholder) {
            $this->assertStringContainsString("setRangeText('{$placeholder}'", $html);
        }

        $this->assertStringNotContainsString("setRangeText('{receta}'", $html);
    }

    public function test_the_block_of_the_official_connection_only_shows_when_the_clinic_has_it(): void
    {
        $this->seed(CatalogSeeder::class);
        $this->actingAs(User::factory()->admin()->create());
        $reminder = MessageTemplate::where('key', MessageTemplateKey::Reminder)->sole();

        Livewire::test(ManageMessageTemplates::class)
            ->mountAction(TestAction::make('edit')->table($reminder))
            ->assertMountedActionModalDontSee(['Conexión oficial de WhatsApp', 'Nombre de la plantilla aprobada', 'API', 'etapa 2']);

        config(['consultorio.whatsapp.driver' => 'cloud_api']);

        Livewire::test(ManageMessageTemplates::class)
            ->mountAction(TestAction::make('edit')->table($reminder))
            ->assertMountedActionModalSee(['Conexión oficial de WhatsApp', 'Nombre de la plantilla aprobada'])
            ->assertMountedActionModalDontSee(['API', 'etapa 2']);
    }

    #[DataProvider('notices')]
    public function test_the_original_text_of_every_notice_is_shown_whole_with_its_example_data(MessageTemplateKey $key): void
    {
        Setting::set('clinic.name', 'Clínica Sonrisa');

        $example = app(WhatsAppOutbox::class)->example($key, $key->defaultBody());

        $this->assertSame([], $key->unknownPlaceholders($key->defaultBody()));
        $this->assertDoesNotMatchRegularExpression('/\{\w+\}/', $example);
        $this->assertStringNotContainsString(MessageTemplateKey::EXAMPLE_SITE, $example);
        // Sin dirección en Ajustes, {donde} no pone nada y no deja un hueco de líneas en blanco.
        $this->assertStringNotContainsString("\n\n\n", $example);
    }

    /** @return array<string, array{MessageTemplateKey}> */
    public static function notices(): array
    {
        return collect(MessageTemplateKey::cases())->mapWithKeys(fn (MessageTemplateKey $key) => [$key->value => [$key]])->all();
    }

    public function test_the_address_alone_still_works_in_the_notices_of_an_appointment(): void
    {
        Setting::set('clinic.address', 'Jr. Apurímac 648');

        $this->assertSame([], MessageTemplateKey::Reminder->unknownPlaceholders('Te esperamos en {direccion}.'));
        $this->assertSame('Te esperamos en Jr. Apurímac 648.', app(WhatsAppOutbox::class)->example(MessageTemplateKey::Reminder, 'Te esperamos en {direccion}.'));
        $this->assertSame(['{direccion}'], MessageTemplateKey::Birthday->unknownPlaceholders('Te esperamos en {direccion}.'));
        $this->assertSame('Te esperamos en {direccion}.', app(WhatsAppOutbox::class)->example(MessageTemplateKey::Birthday, 'Te esperamos en {direccion}.'));
    }
}
