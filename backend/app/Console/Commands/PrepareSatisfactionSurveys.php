<?php

namespace App\Console\Commands;

use App\Services\Patients\SatisfactionSurveys;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('encuestas:preparar')]
#[Description('Prepara en la bandeja de WhatsApp la encuesta de una pregunta para lo atendido hasta ayer')]
class PrepareSatisfactionSurveys extends Command
{
    public function handle(SatisfactionSurveys $surveys): int
    {
        $this->info('Encuestas preparadas: '.$surveys->prepare());

        return self::SUCCESS;
    }
}
