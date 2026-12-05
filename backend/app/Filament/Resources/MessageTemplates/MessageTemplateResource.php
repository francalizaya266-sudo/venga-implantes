<?php

namespace App\Filament\Resources\MessageTemplates;

use App\Enums\MessageChannel;
use App\Enums\MessageTemplateKey;
use App\Filament\Concerns\HasSpanishLabels;
use App\Filament\Resources\MessageTemplates\Pages\ManageMessageTemplates;
use App\Filament\Support\InsertAtCursor;
use App\Models\MessageTemplate;
use App\Services\WhatsApp\WhatsAppOutbox;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/** Textos de los avisos de WhatsApp. Las palabras entre llaves se reemplazan solas. */
class MessageTemplateResource extends Resource
{
    use HasSpanishLabels;

    protected static ?string $slug = 'textos-whatsapp';

    protected static ?string $model = MessageTemplate::class;

    protected static ?string $modelLabel = 'texto de aviso';

    protected static ?string $pluralModelLabel = 'textos de los avisos';

    protected static ?string $navigationParentItem = 'Avisos';

    protected static ?int $navigationSort = 1;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleBottomCenterText;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(['default' => 1, 'lg' => 2])
            ->components([
                // A la izquierda se escribe; a la derecha se ve cómo llega, con datos de ejemplo.
                Textarea::make('body')
                    ->label('Texto')
                    ->rows(12)
                    ->required()
                    // El cursor empieza en el texto, no en el primer botón de arriba.
                    ->autofocus()
                    ->live(debounce: 500)
                    ->aboveContent(fn (?MessageTemplate $record) => self::insertButtons($record))
                    ->helperText(fn (?MessageTemplate $record) => self::placeholdersHelp($record)),
                View::make('filament.forms.message-preview')
                    ->viewData(fn (Get $get, ?MessageTemplate $record) => self::preview($record, (string) $get('body'))),
                Toggle::make('is_active')
                    ->label('Usar este texto')
                    ->helperText('Si lo desactivas, se usa el texto original del sistema.')
                    ->columnSpanFull(),
                // Solo le sirve a quien instaló el envío automático: sin esa conexión, ni se muestra.
                Section::make('Conexión oficial de WhatsApp')
                    ->description('Para el técnico que instaló el envío automático: el nombre con que WhatsApp aprobó este texto.')
                    ->collapsed()
                    ->columns(2)
                    ->columnSpanFull()
                    ->visible(fn () => app(WhatsAppOutbox::class)->channel() === MessageChannel::CloudApi)
                    ->schema([
                        TextInput::make('api_template_name')
                            ->label('Nombre de la plantilla aprobada'),
                        TextInput::make('api_language')
                            ->label('Idioma')
                            ->default('es'),
                    ]),
            ]);
    }

    /**
     * Un botón por cada dato que ese aviso sabe llenar: al tocarlo, lo escribe en el texto donde está el cursor. Así
     * no hay que escribir las llaves a mano ni acordarse de cómo se llama cada dato.
     *
     * @return list<Component|Action>
     */
    private static function insertButtons(?MessageTemplate $record): array
    {
        if ($record === null) {
            return [];
        }

        /** @var MessageTemplateKey $key */
        $key = $record->key;

        return [
            Text::make('Agregar un dato:'),
            ...collect($key->placeholders())
                ->map(fn (string $help, string $placeholder): Action => Action::make('insert_'.trim($placeholder, '{}'))
                    ->label($placeholder)
                    ->tooltip(Str::ucfirst($help))
                    ->button()
                    ->outlined()
                    ->color('gray')
                    ->size(Size::ExtraSmall)
                    ->alpineClickHandler(InsertAtCursor::js($placeholder)))
                ->values()
                ->all(),
        ];
    }

    /**
     * Lo que muestra la vista previa: el texto con datos de ejemplo y las palabras entre llaves que este aviso no
     * sabe llenar.
     *
     * @return array{text: string, unknown: list<string>}
     */
    private static function preview(?MessageTemplate $record, string $body): array
    {
        /** @var MessageTemplateKey|null $key */
        $key = $record?->key;

        return [
            'text' => $key === null ? $body : app(WhatsAppOutbox::class)->example($key, $body),
            'unknown' => $key?->unknownPlaceholders($body) ?? [],
        ];
    }

    /**
     * Debajo del texto: solo los datos entre llaves que ese aviso sabe llenar, uno por línea y con lo que pone cada
     * uno. Antes salía la lista de todos los avisos juntos y no se sabía cuáles servían en el que se estaba editando.
     */
    private static function placeholdersHelp(?MessageTemplate $record): ?HtmlString
    {
        if ($record === null) {
            return null;
        }

        /** @var MessageTemplateKey $key */
        $key = $record->key;
        $lines = collect($key->placeholders())
            ->map(fn (string $help, string $placeholder) => '<strong>'.e($placeholder).'</strong> '.e($help).'.')
            ->implode('<br>');

        return new HtmlString('Las palabras entre llaves se cambian solas al enviar. En este aviso puedes usar:<br>'.$lines);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->stackedOnMobile()
            ->columns([
                TextColumn::make('key')
                    ->label('Aviso')
                    ->weight('medium'),
                TextColumn::make('body')
                    ->label('Texto')
                    ->limit(90)
                    ->wrap(),
                ToggleColumn::make('is_active')
                    ->label('En uso'),
            ])
            ->recordActions([
                EditAction::make()
                    ->modalHeading(fn (MessageTemplate $record) => $record->key->getLabel())
                    ->modalWidth(Width::FiveExtraLarge),
                Action::make('reset')
                    ->label('Texto original')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalHeading('¿Volver al texto original?')
                    ->modalSubmitActionLabel('Volver al original')
                    ->modalDescription(fn (MessageTemplate $record) => $record->key->defaultBody())
                    ->authorize('update')
                    ->visible(fn (MessageTemplate $record) => $record->body !== $record->key->defaultBody())
                    ->action(function (MessageTemplate $record) {
                        $record->update(['body' => $record->key->defaultBody()]);
                        Notification::make()->success()->title('Texto original restaurado')->send();
                    }),
            ])
            ->paginated(false);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageMessageTemplates::route('/'),
        ];
    }
}
