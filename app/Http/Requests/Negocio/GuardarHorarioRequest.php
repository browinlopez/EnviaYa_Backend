<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio;

use App\Services\Negocios\HorarioDelNegocio;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

// Forma `{"semana": {"1": [{"abre": "07:00", "cierra": "13:00"}]}}`; un día ausente es cerrado.
class GuardarHorarioRequest extends FormRequest
{
    // `HH:MM`, más `24:00` para la medianoche del final.
    private const HORA = 'regex:/^(([01]\d|2[0-3]):[0-5]\d|24:00)$/';

    // Con tope: sin él una petición deja miles de filas que el escaparate recorre por tienda.
    private const FRANJAS_POR_DIA = 4;

    // El permiso lo resuelve el middleware `negocio` de la ruta, como en el resto del grupo.
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'semana' => ['present', 'array'],
            'semana.*' => ['array', 'max:'.self::FRANJAS_POR_DIA],
            'semana.*.*.abre' => ['required', 'string', self::HORA],
            'semana.*.*.cierra' => ['required', 'string', self::HORA],
        ];
    }

    public function messages(): array
    {
        return [
            'semana.*.max' => 'Un día no puede tener más de '.self::FRANJAS_POR_DIA.' horarios.',
            'semana.*.*.abre.regex' => 'La hora de apertura tiene que ser como «07:00».',
            'semana.*.*.cierra.regex' => 'La hora de cierre tiene que ser como «13:00» (o «24:00» para medianoche).',
        ];
    }

    public function withValidator(Validator $validador): void
    {
        $validador->after(function (Validator $v): void {
            // `after` corre aunque el regex falle; con una hora mal escrita daría un 500.
            if ($v->errors()->isNotEmpty()) {
                return;
            }

            $semana = $this->input('semana');

            if (! is_array($semana)) {
                return;
            }

            foreach (array_keys($semana) as $dia) {
                if (! is_numeric($dia) || (int) $dia < HorarioDelNegocio::LUNES || (int) $dia > HorarioDelNegocio::DOMINGO) {
                    $v->errors()->add('semana', 'Los días van del 1 (lunes) al 7 (domingo).');

                    return;
                }
            }

            $this->revisarQueNoSePisen($v, $semana);
        });
    }

    // La base solo impide dos que empiecen igual; se marcan los minutos de la semana circular.
    /** @param  array<array-key, mixed>  $semana */
    private function revisarQueNoSePisen(Validator $v, array $semana): void
    {
        $minutos = array_fill(0, 7 * 1440, false);

        foreach ($semana as $dia => $franjas) {
            if (! is_array($franjas)) {
                continue;
            }

            foreach ($franjas as $franja) {
                if (! is_array($franja) || ! isset($franja['abre'], $franja['cierra'])) {
                    continue;
                }

                $abre = $this->enMinutos((string) $franja['abre']);
                $cierra = $this->enMinutos((string) $franja['cierra']);

                // «Cierro a las 00:00» es medianoche, igual que en el servicio.
                if ($cierra === 0) {
                    $cierra = 1440;
                }

                if ($abre === $cierra) {
                    $v->errors()->add('semana', 'Un horario que abre y cierra a la misma hora no dice nada. '
                        .'Para abrir todo el día, de 00:00 a 24:00.');

                    return;
                }

                // Cierre antes de la apertura: cruza la medianoche.
                $cuanto = $cierra > $abre ? $cierra - $abre : (1440 - $abre) + $cierra;
                $desde = ((int) $dia - 1) * 1440 + $abre;

                for ($m = 0; $m < $cuanto; $m++) {
                    $donde = ($desde + $m) % (7 * 1440);

                    if ($minutos[$donde]) {
                        $v->errors()->add('semana', 'Tienes dos horarios que se pisan. '
                            .'Revisa que uno no empiece antes de que acabe el otro.');

                        return;
                    }

                    $minutos[$donde] = true;
                }
            }
        }
    }

    private function enMinutos(string $hora): int
    {
        [$h, $m] = array_map('intval', explode(':', $hora));

        return $h * 60 + $m;
    }
}
