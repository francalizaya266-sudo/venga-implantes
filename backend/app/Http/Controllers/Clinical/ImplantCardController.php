<?php

namespace App\Http\Controllers\Clinical;

use App\Filament\Resources\Consultations\ConsultationResource;
use App\Http\Controllers\Controller;
use App\Models\Patient;
use App\Services\Clinical\ImplantCard;
use App\Services\Web\ClinicInfo;
use App\Services\WhatsApp\WhatsAppOutbox;
use App\Support\Phone;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * El carné de implantes: la hoja para imprimir, con el carné para recortar y llevar en la billetera, y el envío por
 * WhatsApp con el texto ya escrito. Lleva datos de su historia (piezas e implantes): lo ve quien ve lo clínico.
 */
class ImplantCardController extends Controller
{
    public function show(Patient $patient, ImplantCard $cards, ClinicInfo $info): View
    {
        abort_unless(auth()->user()->can('viewClinical', $patient), 403);

        $implants = $cards->implants($patient);
        abort_if($implants === [], 404);

        $patient->loadMissing('account');
        $last = $implants[array_key_last($implants)];

        return view('print.implants', [
            'patient' => $patient,
            'implants' => $implants,
            // Firma quien colocó el último.
            'doctor' => $last['doctor'],
            // Lo que falta anotar, con el enlace a su atención: se ve en la pantalla y no sale impreso.
            'incomplete' => collect($implants)
                ->filter(fn (array $implant) => $implant['missing'] !== [])
                ->map(fn (array $implant) => [
                    'when' => $implant['date']->format('d/m/Y').($implant['tooth'] ? ', pieza '.$implant['tooth'] : ''),
                    'missing' => ImplantCard::missingText($implant['missing']),
                    'url' => ConsultationResource::getUrl('view', ['record' => $implant['consultation']]),
                ])
                ->values()
                ->all(),
            // El carné para la billetera lleva el logo (o el diente de la web) y a dónde escribir.
            'clinic' => [
                'name' => $info->name(),
                'logo' => $info->logoUrl(),
                'contact' => collect([
                    $info->whatsapp() ? 'WhatsApp '.Phone::display($info->whatsapp()) : null,
                    $info->phone() ? 'Tel. '.$info->phone() : null,
                ])->filter()->implode(' · ') ?: null,
            ],
            'whatsappUrl' => $patient->account
                ? Filament::getPanel('admin')->route('print.implants.whatsapp', ['patient' => $patient])
                : null,
        ]);
    }

    /** Abre WhatsApp con el carné escrito; queda registrado en Avisos › Enviados. */
    public function whatsapp(Patient $patient, ImplantCard $cards, WhatsAppOutbox $outbox): RedirectResponse
    {
        abort_unless(auth()->user()->can('viewClinical', $patient), 403);

        $message = $cards->whatsappDraft($patient);
        abort_if($message === null, 404);

        $message->save();

        return redirect()->away($outbox->clickToChatUrl($message, auth()->user()));
    }
}
