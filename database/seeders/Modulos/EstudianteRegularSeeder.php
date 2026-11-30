<?php

namespace Database\Seeders\Modulos;

use App\Models\Carrera;
use App\Models\Cuenta;
use App\Models\Cursa;
use App\Models\Estudiante;
use App\Models\GestionAcademica;
use App\Models\Persona;
use App\Models\Rol;
use App\Models\User;
use App\Support\MatriculaAmountService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class EstudianteRegularSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(AcademicoSeeder::class);

        $carrera = Carrera::where('codigo', 'SIS-2023')->firstOrFail();
        $gestion = GestionAcademica::where('gestion', 2025)
            ->where('periodo', 1)
            ->firstOrFail();
        if (! app()->environment('production')) {
            $this->call(TarifasMatriculaDemoSeeder::class);
        }

        $persona = Persona::updateOrCreate(
            ['ci' => '9843201'],
            [
                'tipo' => 'estudiante',
                'nombre' => 'Andrea Camila',
                'primerapellido' => 'Quispe',
                'segundoapellido' => 'Mamani',
                'email' => 'andrea.quispe@example.test',
                'fechanacimiento' => '2004-07-18',
                'lugarnacimiento' => 'Sacaba, Cochabamba',
                'lugarexpedicion' => 'CB',
                'nacionalidad' => 'Boliviana',
                'sexo' => 'FEMENINO',
                'direccion' => 'Zona Central, Sacaba, Cochabamba',
                'telefono' => 4452301,
                'celular' => 70012345,
            ]
        );

        Estudiante::updateOrCreate(
            ['id_persona' => $persona->id_persona],
            [
                'fecha' => '2025-01-15',
                'matricula' => 20250001,
                'diplomabachiller' => true,
                'nombrecontacto' => 'Rosa Mamani',
                'celularcontacto' => 70012346,
                'parentescocontacto' => 'Madre',
                'nombrecolegio' => 'Unidad Educativa 6 de Agosto',
                'caractercolegio' => 'Fiscal',
                'egresocolegio' => 2023,
                'becado' => false,
                'deposito' => 'DEMO-REG-2025-SIS-001',
                'traspaso_convalidacion' => false,
                'id_carrera' => $carrera->id_carrera,
                'id_gestionacademica' => $gestion->id_gestionacademica,
            ]
        );

        $rolEstudiante = Rol::firstOrCreate(['nombre' => 'Estudiante']);
        $password = Hash::make('Andrea2025!');
        $usuario = User::updateOrCreate(
            ['id_persona' => $persona->id_persona],
            [
                'usuario' => $this->studentUsername($persona),
                'password' => $password,
            ]
        );
        Cuenta::updateOrCreate(
            [
                'id_persona' => $persona->id_persona,
                'id_rol' => $rolEstudiante->id_rol,
            ],
            [
                'usuario' => $usuario->usuario,
                'password' => $password,
            ]
        );

        $ahora = now();
        DB::table('inscrito')->updateOrInsert(
            [
                'id_persona' => $persona->id_persona,
                'id_carrera' => $carrera->id_carrera,
                'id_gestionacademica' => $gestion->id_gestionacademica,
            ],
            [
                'codigo' => 20250001,
                'fecha' => '2025-01-15',
                'numero' => 1,
                'tipo' => 1,
                'becado' => false,
                'deposito' => 'DEMO-REG-2025-SIS-001',
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]
        );
        $idInscrito = (int) DB::table('inscrito')
            ->where('id_persona', $persona->id_persona)
            ->where('id_carrera', $carrera->id_carrera)
            ->where('id_gestionacademica', $gestion->id_gestionacademica)
            ->value('id_inscrito');

        Cursa::updateOrCreate(
            [
                'id_persona' => $persona->id_persona,
                'id_carrera' => $carrera->id_carrera,
                'id_gestionacademica' => $gestion->id_gestionacademica,
            ],
            ['nivelinicio' => 2]
        );

        $monto = app(MatriculaAmountService::class)->calcular(
            (int) $carrera->id_carrera,
            (int) $gestion->id_gestionacademica,
            2
        );
        $pagoExistente = DB::table('pago')->where('id_inscrito', $idInscrito)->first();
        if ($pagoExistente) {
            $idPago = (int) $pagoExistente->id_pago;
            DB::table('pago')->where('id_pago', $idPago)->update([
                'monto' => $monto,
                'pagado' => true,
                'estado' => true,
                'updated_at' => $ahora,
            ]);
        } else {
            $idPago = DB::table('pago')->insertGetId([
                'concepto' => 1,
                'monto' => $monto,
                'pagado' => true,
                'estado' => true,
                'id_inscrito' => $idInscrito,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ], 'id_pago');
        }

        DB::table('comprobante')->updateOrInsert(
            ['id_inscrito' => $idInscrito],
            [
                'deposito' => 'DEMO-REG-2025-SIS-001',
                'fecha' => '2025-01-15 10:00:00',
                'valido' => true,
                'activo' => true,
                'id_usuario' => $persona->id_persona,
                'id_estudiante' => $persona->id_persona,
                'id_carrera' => $carrera->id_carrera,
                'id_gestionacademica' => $gestion->id_gestionacademica,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]
        );
        $idComprobante = DB::table('comprobante')
            ->where('id_inscrito', $idInscrito)
            ->value('id_comprobante');
        DB::table('detalle')->updateOrInsert(
            ['id_pago' => $idPago],
            [
                'concepto' => 1,
                'codigo' => 'DEMO-REG-2025-SIS-001',
                'nombre' => 'Inscripción',
                'monto' => $monto,
                'id_comprobante' => $idComprobante,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]
        );
    }

    private function studentUsername(Persona $persona): string
    {
        $existingUsername = User::where('id_persona', $persona->id_persona)->value('usuario');

        if (is_string($existingUsername) && preg_match('/^20\d{6,}$/', $existingUsername)) {
            return $existingUsername;
        }

        $year = now()->format('Y');
        $pattern = '/^'.preg_quote($year, '/').'(\d{4,})$/';
        $usernames = User::where('usuario', 'like', $year.'%')
            ->pluck('usuario')
            ->merge(Cuenta::where('usuario', 'like', $year.'%')->pluck('usuario'));
        $lastNumber = $usernames->reduce(
            static function (int $current, string $username) use ($pattern): int {
                return preg_match($pattern, $username, $matches)
                    ? max($current, (int) $matches[1])
                    : $current;
            },
            0
        );

        do {
            $username = $year.str_pad((string) ++$lastNumber, 4, '0', STR_PAD_LEFT);
        } while (User::where('usuario', $username)->exists()
            || Cuenta::where('usuario', $username)->exists());

        return $username;
    }
}
