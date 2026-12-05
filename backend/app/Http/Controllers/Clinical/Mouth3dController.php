<?php

namespace App\Http\Controllers\Clinical;

use App\Filament\Resources\Patients\PatientResource;
use App\Http\Controllers\Controller;
use App\Models\Patient;
use App\Services\Clinical\Mouth3d;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * "Ver en 3D": la boca del paciente para girarla y explicarle, con lo que tiene cada pieza y su implante paso a paso.
 * Como "Mostrar al paciente", lleva lo que dice su historia: lo ve quien ve lo clínico.
 */
class Mouth3dController extends Controller
{
    public function show(Request $request, Patient $patient, Mouth3d $mouth): View
    {
        abort_unless(auth()->user()->can('viewClinical', $patient), 403);

        $implantTooth = filter_var($request->query('implante'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 11, 'max_range' => 85]]);

        return view('filament.patients.mouth-3d', [
            'patient' => $patient,
            'mouth' => $mouth->for($patient, $implantTooth === false ? null : $implantTooth),
            'openImplant' => $implantTooth !== false,
            'backUrl' => PatientResource::getUrl('clinical', ['record' => $patient]),
        ]);
    }
}
