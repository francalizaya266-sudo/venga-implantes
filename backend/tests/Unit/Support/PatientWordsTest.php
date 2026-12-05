<?php

namespace Tests\Unit\Support;

use App\Support\PatientWords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PatientWordsTest extends TestCase
{
    /** @return array<string, array{0: int, 1: string}> */
    public static function places(): array
    {
        return [
            'primer molar inferior izquierdo' => [36, 'Muela de abajo, lado izquierdo'],
            'segundo molar superior derecho' => [17, 'Muela de arriba, lado derecho'],
            'incisivo central superior izquierdo' => [21, 'Diente de adelante de arriba, lado izquierdo'],
            'canino inferior derecho' => [43, 'Colmillo de abajo, lado derecho'],
            'molar de leche inferior derecho' => [85, 'Muela de leche de abajo, lado derecho'],
        ];
    }

    #[DataProvider('places')]
    public function test_each_tooth_is_placed_the_way_the_patient_says_it(int $tooth, string $place): void
    {
        $this->assertSame($place, PatientWords::place($tooth));
    }

    public function test_a_finding_says_what_it_is_what_happens_if_left_and_what_we_will_do(): void
    {
        // La sigla de la caries dice cuán profunda es.
        $this->assertSame([
            'what' => 'Una caries pequeña, solo en la capa de afuera del diente.',
            'risk' => 'Avanza hacia adentro y empieza a doler con lo frío o lo dulce.',
            'fix' => 'Limpiamos la caries y rellenamos con resina del color del diente, en una sola cita.',
        ], PatientWords::finding('caries', 'CE', 'Caries'));

        // Sin sigla, o con una que no tiene texto propio, lo general del hallazgo.
        $this->assertSame('Una caries en este diente.', PatientWords::finding('caries', null, 'Caries')['what']);
        $this->assertSame('Una caries en este diente.', PatientWords::finding('caries', 'XX', 'Caries')['what']);

        // Un hallazgo sin palabras propias lleva su nombre y lo explica el doctor.
        $this->assertSame(
            ['what' => 'Diastema.', 'risk' => null, 'fix' => 'El doctor le explica qué conviene hacer.'],
            PatientWords::finding('diastema', null, 'Diastema'),
        );
    }

    public function test_the_teeth_of_a_treatment_are_named_with_their_place(): void
    {
        $this->assertSame('Pieza 36: muela de abajo, lado izquierdo', PatientWords::teeth(['36']));
        $this->assertSame('Piezas 17, 26 y 36', PatientWords::teeth(['17', '26', '36', '26']));
        // Lo que no es una pieza va tal cual; sin nada anotado, nada.
        $this->assertSame('Arcada superior', PatientWords::teeth(['Arcada superior']));
        $this->assertNull(PatientWords::teeth([null, '']));
    }
}
