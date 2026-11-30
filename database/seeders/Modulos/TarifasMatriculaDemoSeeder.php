<?php

namespace Database\Seeders\Modulos;

use App\Models\Carrera;
use App\Models\GestionAcademica;
use App\Models\TarifaMatricula;
use Illuminate\Database\Seeder;
use RuntimeException;

class TarifasMatriculaDemoSeeder extends Seeder
{
    private const MONTOS_POR_GESTION = [
        2024 => 100,
        2025 => 200,
        2026 => 250,
    ];

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Este seeder contiene tarifas de demostración y no debe ejecutarse en producción.');
        }

        GestionAcademica::firstOrCreate(
            ['gestion' => 2025, 'periodo' => 1],
            [
                'regimen' => Carrera::REGIMEN_ANUAL,
                'inicio' => '2025-01-01',
                'fin' => '2025-12-31',
                'vigente' => false,
                'activo' => false,
                'modalidadevaluacion' => 1,
            ]
        );

        $carreras = Carrera::query()->where('activo', true)->get(['id_carrera', 'regimen']);
        $gestiones = GestionAcademica::query()
            ->whereIn('gestion', array_keys(self::MONTOS_POR_GESTION))
            ->get(['id_gestionacademica', 'gestion']);

        foreach ($gestiones as $gestion) {
            foreach ($carreras as $carrera) {
                $montoBase = self::MONTOS_POR_GESTION[(int) $gestion->gestion];
                TarifaMatricula::updateOrCreate(
                    [
                        'id_gestionacademica' => $gestion->id_gestionacademica,
                        'id_carrera' => $carrera->id_carrera,
                        'nivel' => 0,
                    ],
                    ['monto' => $montoBase]
                );

                foreach (Carrera::nivelesPorRegimen($carrera->regimen) as $nivel) {
                    TarifaMatricula::updateOrCreate(
                        [
                            'id_gestionacademica' => $gestion->id_gestionacademica,
                            'id_carrera' => $carrera->id_carrera,
                            'nivel' => $nivel,
                        ],
                        ['monto' => $montoBase + (20 * ($nivel - 1))]
                    );
                }
            }
        }
    }
}
