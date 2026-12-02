<?php

namespace App\Http\Controllers\Inscripciones;

use App\Http\Controllers\Controller;
use App\Models\Carrera;
use App\Models\Cuenta;
use App\Models\GestionAcademica;
use App\Models\Rol;
use App\Models\User;
use App\Services\Inscripciones\CredencialesEstudiante;
use App\Services\Inscripciones\DisponibilidadTurnos;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class EstudianteNuevoController extends Controller
{
    /**
     * Recibe el servicio que calcula los turnos y paralelos con cupos disponibles.
     */
    public function __construct(
        private DisponibilidadTurnos $disponibilidadTurnos,
        private CredencialesEstudiante $credencialesEstudiante
    ) {
    }

    /**
     * Prepara el formulario con la gestión vigente, las carreras habilitadas y sus grupos disponibles.
     * Solo ofrece carreras y niveles que tienen al menos una combinación de turno y paralelo disponible.
     */
    public function index()
    {
        $gestionVigente = GestionAcademica::habilitadas()
            ->orderByDesc('id_gestionacademica')
            ->first();
        $gestiones = $gestionVigente ? collect([$gestionVigente]) : collect();
        $opcionesTurnosCarrera = [];
        $carreras = collect();

        if ($gestionVigente) {
            $carrerasActivas = Carrera::activas()->orderBy('nombre')->get();
            $opcionesTurnosCarrera = $carrerasActivas
                ->mapWithKeys(function (Carrera $carrera) use ($gestionVigente): array {
                    $opcionesPorNivel = [];

                    foreach (Carrera::nivelesPorRegimen((int) $carrera->regimen) as $nivel) {
                        $opciones = $this->disponibilidadTurnos->opciones(
                            (int) $carrera->id_carrera,
                            (int) $gestionVigente->id_gestionacademica,
                            null,
                            $nivel
                        );

                        if ($opciones !== []) {
                            $opcionesPorNivel[$nivel] = $opciones;
                        }
                    }

                    return [$carrera->id_carrera => $opcionesPorNivel];
                })
                ->filter(fn (array $opciones): bool => $opciones !== [])
                ->all();

            $carreras = $carrerasActivas
                ->filter(fn (Carrera $carrera): bool =>
                    isset($opcionesTurnosCarrera[$carrera->id_carrera])
                )
                ->values();
        }

        return view('Inscripciones.estudiante_nuevo.index', compact(
            'gestiones',
            'gestionVigente',
            'carreras',
            'opcionesTurnosCarrera'
        ));
    }

    /**
     * Busca una ficha de estudiante por CI para precargar sus datos en el formulario.
     * Si no encuentra una ficha, devuelve null y el formulario permite ingresar los datos manualmente;
     * al guardar, el sistema vuelve a comprobar que el CI pueda registrarse.
     */
    public function buscar(Request $request)
    {
        $ci = preg_replace('/[^A-Za-z0-9-]/', '', (string) $request->query('ci', ''));
        if ($ci === '') {
            return response()->json(['estudiante' => null]);
        }

        $persona = DB::table('personas as p')
            ->join('estudiante as e', 'e.id_persona', '=', 'p.id_persona')
            ->where('p.ci', $ci)
            ->first([
                'p.id_persona',
                'p.nombre',
                'p.primerapellido',
                'p.segundoapellido',
                'p.ci',
                'p.lugarexpedicion',
                'p.fechanacimiento',
                'p.lugarnacimiento',
                'p.nacionalidad',
                'p.sexo',
                'p.direccion',
                'p.telefono',
                'p.celular',
                'p.email',
                'e.nombrecontacto',
                'e.celularcontacto',
                'e.parentescocontacto',
                'e.nombrecolegio',
                'e.caractercolegio',
                'e.egresocolegio',
            ]);

        return response()->json(['estudiante' => $persona]);
    }

    /**
     * Valida y registra una inscripción inicial, reutilizando la ficha si el CI ya pertenece a un estudiante.
     * Para una ficha nueva guarda también los documentos requeridos; luego registra la inscripción,
     * su comprobante y los datos de pago dentro de una transacción.
     */
    public function store(Request $request)
    {
        $ci = preg_replace('/[^A-Za-z0-9-]/', '', (string) $request->input('ci', ''));
        $request->merge(['ci' => $ci]);
        $personaExistente = $ci !== '' ? DB::table('personas')->where('ci', $ci)->first() : null;
        $estudianteExistente = $personaExistente && DB::table('estudiante')
            ->where('id_persona', $personaExistente->id_persona)
            ->exists();
        $gestionVigenteId = GestionAcademica::habilitadas()
            ->orderByDesc('id_gestionacademica')
            ->value('id_gestionacademica');

        if ($personaExistente && ! $estudianteExistente) {
            return back()->withInput()->withErrors([
                'ci' => 'Este CI ya pertenece a otra persona del sistema y no está vinculada a una ficha de estudiante.',
            ]);
        }

        $rules = [
            'fecha' => 'required|date',
            'becado' => 'nullable|boolean',
            'deposito' => 'required|string|max:255',
            'id_gestionacademica' => [
                'required',
                'integer',
                Rule::in($gestionVigenteId ? [(int) $gestionVigenteId] : []),
            ],
            'traspaso_convalidacion' => 'nullable|boolean',
            'id_carrera' => [
                'required',
                Rule::exists('carreras', 'id_carrera')->where('activo', true),
            ],
            'nivelinicio' => [
                'required',
                'integer',
                Rule::in(Carrera::nivelesPorRegimen(
                    Carrera::whereKey($request->input('id_carrera'))->value('regimen')
                )),
            ],
            'turno' => ['required', 'integer', 'in:1,2,3'],
            'paralelo' => ['required', 'string', 'max:20'],
            'path_bth' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:350',
        ];

        if (! $estudianteExistente) {
            $rules = [
                ...$rules,
                'nombre' => 'required|string|max:255',
                'primerapellido' => 'required|string|max:255',
                'segundoapellido' => 'nullable|string|max:255',
                'ci' => 'required|string|max:30|unique:personas,ci',
                'lugarexpedicion' => 'nullable|string|max:20',
                'fechanacimiento' => 'required|date',
                'lugarnacimiento' => 'required|string|max:255',
                'nacionalidad' => 'required|string|max:255',
                'sexo' => 'required|in:M,F',
                'direccion' => 'required|string|max:255',
                'telefono' => 'nullable|string|max:20',
                'celular' => 'nullable|string|max:20',
                'email' => 'required|email|max:255',
                'nombrecontacto' => 'required|string|max:255',
                'celularcontacto' => 'required|string|max:20',
                'parentescocontacto' => 'required|string|max:255',
                'nombrecolegio' => 'required|string|max:255',
                'caractercolegio' => 'required|in:Fiscal,Particular,Convenio',
                'egresocolegio' => 'required|integer|between:1900,2100',
                'diplomabachiller' => 'required|in:0,1',
                'path_ci_frontal' => 'required|image|mimes:jpg,jpeg,png,webp|max:350',
                'path_ci_reverso' => 'required|image|mimes:jpg,jpeg,png,webp|max:350',
                'path_nacimiento' => 'required|image|mimes:jpg,jpeg,png,webp|max:350',
                'path_diploma' => 'required|image|mimes:jpg,jpeg,png,webp|max:350',
            ];
        } else {
            $rules['ci'] = 'required|string|max:30|in:'.$personaExistente->ci;
        }

        $validated = $request->validate($rules, [
            'nombre.required' => 'Te faltó ingresar tu nombre.',
            'primerapellido.required' => 'Te faltó ingresar tu primer apellido.',
            'ci.required' => 'Te faltó ingresar tu CI.',
            'ci.unique' => 'Este CI ya está registrado en el sistema.',
            'fechanacimiento.required' => 'Te faltó indicar tu fecha de nacimiento.',
            'lugarnacimiento.required' => 'Te faltó ingresar tu lugar de nacimiento.',
            'nacionalidad.required' => 'Te faltó ingresar tu nacionalidad.',
            'sexo.required' => 'Te faltó seleccionar tu sexo.',
            'direccion.required' => 'Te faltó ingresar tu dirección.',
            'email.required' => 'Te faltó ingresar tu correo electrónico.',
            'email.email' => 'Ingresa un correo electrónico válido.',
            'nombrecontacto.required' => 'Te faltó ingresar el nombre de tu contacto.',
            'celularcontacto.required' => 'Te faltó ingresar el celular de contacto.',
            'parentescocontacto.required' => 'Te faltó indicar el parentesco del contacto.',
            'nombrecolegio.required' => 'Te faltó ingresar el nombre del colegio.',
            'caractercolegio.required' => 'Te faltó seleccionar el carácter del colegio.',
            'egresocolegio.required' => 'Te faltó indicar el año de egreso del colegio.',
            'fecha.required' => 'Te faltó indicar la fecha de inscripción.',
            'diplomabachiller.required' => 'Te faltó indicar si cuentas con diploma de bachiller.',
            'deposito.required' => 'Te faltó ingresar el número de comprobante del depósito.',
            'id_gestionacademica.required' => 'Te faltó seleccionar la gestión académica.',
            'id_gestionacademica.in' => 'Solo se permiten inscripciones en la gestión vigente.',
            'id_carrera.required' => 'Te faltó seleccionar una carrera.',
            'turno.required' => 'Selecciona un turno con cupos disponibles para la carrera y nivel elegidos.',
            'paralelo.required' => 'Selecciona un paralelo disponible para el turno elegido.',
            'path_ci_frontal.required' => 'Te faltó adjuntar el CI por el anverso.',
            'path_ci_frontal.image' => 'El CI por el anverso debe ser una imagen.',
            'path_ci_frontal.mimes' => 'El CI por el anverso debe estar en formato JPG, PNG o WebP.',
            'path_ci_frontal.max' => 'El CI por el anverso no debe superar 350 KB.',
            'path_ci_reverso.required' => 'Te faltó adjuntar el CI por el reverso.',
            'path_ci_reverso.image' => 'El CI por el reverso debe ser una imagen.',
            'path_ci_reverso.mimes' => 'El CI por el reverso debe estar en formato JPG, PNG o WebP.',
            'path_ci_reverso.max' => 'El CI por el reverso no debe superar 350 KB.',
            'path_nacimiento.required' => 'Te faltó adjuntar el certificado de nacimiento.',
            'path_nacimiento.image' => 'El certificado de nacimiento debe ser una imagen.',
            'path_nacimiento.mimes' => 'El certificado de nacimiento debe estar en formato JPG, PNG o WebP.',
            'path_nacimiento.max' => 'El certificado de nacimiento no debe superar 350 KB.',
            'path_diploma.required' => 'Te faltó adjuntar el diploma de bachiller.',
            'path_diploma.image' => 'El diploma de bachiller debe ser una imagen.',
            'path_diploma.mimes' => 'El diploma de bachiller debe estar en formato JPG, PNG o WebP.',
            'path_diploma.max' => 'El diploma de bachiller no debe superar 350 KB.',
            'path_bth.image' => 'El certificado BTH debe ser una imagen.',
            'path_bth.mimes' => 'El certificado BTH debe estar en formato JPG, PNG o WebP.',
            'path_bth.max' => 'El certificado BTH no debe superar 350 KB.',
            'nivelinicio.required' => 'Selecciona el nivel que cursará en esta carrera.',
        ]);

        $camposDocumento = [
            'path_ci_frontal' => 'path_ci',
            'path_ci_reverso' => 'path_ci_reverso',
            'path_nacimiento' => 'path_nacimiento',
            'path_diploma' => 'path_diploma',
            'path_bth' => 'path_bth',
        ];
        // Controla el tamaño conjunto de los archivos, con un límite distinto si ya existe la ficha.
        $pesoTotal = collect(array_keys($camposDocumento))
            ->filter(fn (string $campo): bool => $request->hasFile($campo))
            ->sum(fn (string $campo): int => $request->file($campo)->getSize());

        $limiteTotal = $estudianteExistente ? 350 : 1750;
        if ($pesoTotal > $limiteTotal * 1024) {
            return back()->withInput()->withErrors([
                'documentos' => "El total de los documentos no debe superar {$limiteTotal} KB.",
            ]);
        }

        $turno = isset($validated['turno']) ? (int) $validated['turno'] : null;
        $paralelo = $validated['paralelo'] ?? null;
        // Los archivos se guardan antes de la transacción; si el registro falla, los bloques de error los eliminan.
        $archivosGuardados = [];
        try {
            foreach ($camposDocumento as $campo => $columna) {
                if (! $request->hasFile($campo)) {
                    continue;
                }
                if ($estudianteExistente && $campo !== 'path_bth') {
                    continue;
                }

                $ruta = $request->file($campo)->store('estudiantes/'.now()->format('Y'), 'public');
                if (! $ruta) {
                    throw new \RuntimeException('No fue posible guardar uno de los documentos del estudiante.');
                }
                $archivosGuardados[$columna] = $ruta;
            }

            // La transacción comprueba nuevamente la gestión, los grupos y los comprobantes antes de insertar.
            $credenciales = DB::transaction(function () use (
                $validated,
                $archivosGuardados,
                $estudianteExistente,
                $turno,
                $paralelo
            ): ?array {
                $ahora = now();
                $gestionVigente = DB::table('gestionacademica')
                    ->where('vigente', true)
                    ->where('activo', true)
                    ->orderByDesc('id_gestionacademica')
                    ->lockForUpdate()
                    ->first();

                if (! $gestionVigente
                    || (int) $gestionVigente->id_gestionacademica !== (int) $validated['id_gestionacademica']) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'id_gestionacademica' => 'Solo se permiten inscripciones en la gestión vigente.',
                    ]);
                }

                $idPersona = DB::table('personas')->where('ci', $validated['ci'])->lockForUpdate()->value('id_persona');
                if ($idPersona && DB::table('inscrito')
                    ->where('id_persona', $idPersona)
                    ->where('id_carrera', $validated['id_carrera'])
                    ->where('id_gestionacademica', $validated['id_gestionacademica'])
                    ->where('activo', true)
                    ->whereNull('id_inscrito_reemplazo')
                    ->exists()) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'id_carrera' => 'Esta persona ya está inscrita en esa carrera durante la gestión seleccionada.',
                    ]);
                }
                if (DB::table('postulante')
                    ->where('ci', $validated['ci'])
                    ->where('id_carrera', $validated['id_carrera'])
                    ->where('id_gestionacademica', $validated['id_gestionacademica'])
                    ->exists()) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'id_carrera' => 'Esta persona ya tiene una postulación para esa carrera en la gestión seleccionada.',
                    ]);
                }
                if ($turno !== null && $paralelo !== null) {
                    $this->validarTurnoNoRepetido(
                        $idPersona ? (int) $idPersona : null,
                        $validated['ci'],
                        (int) $validated['id_gestionacademica'],
                        (int) $turno
                    );
                    $this->disponibilidadTurnos->validarDisponible(
                        (int) $validated['id_carrera'],
                        (int) $validated['id_gestionacademica'],
                        (int) $turno,
                        (string) $paralelo,
                        nivel: (int) $validated['nivelinicio']
                    );
                }
                if (DB::table('inscrito')
                    ->where('id_gestionacademica', $validated['id_gestionacademica'])
                    ->where('activo', true)
                    ->whereRaw('LOWER(deposito) = ?', [mb_strtolower(trim($validated['deposito']))])
                    ->exists()) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'deposito' => 'Este comprobante ya está registrado en la gestión seleccionada.',
                    ]);
                }
                if (DB::table('comprobante')
                    ->where('id_gestionacademica', $validated['id_gestionacademica'])
                    ->where('activo', true)
                    ->whereRaw('LOWER(deposito) = ?', [mb_strtolower(trim($validated['deposito']))])
                    ->exists()) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'deposito' => 'Este comprobante ya está registrado en la gestión seleccionada.',
                    ]);
                }

                // Crea la persona solo cuando el CI todavía no está registrado.
                if (! $idPersona) {
                    $idPersona = DB::table('personas')->insertGetId([
                    'nombre' => $validated['nombre'],
                    'primerapellido' => $validated['primerapellido'],
                    'segundoapellido' => $validated['segundoapellido'] ?? null,
                    'ci' => $validated['ci'],
                    'lugarexpedicion' => $validated['lugarexpedicion'] ?? null,
                    'fechanacimiento' => $validated['fechanacimiento'],
                    'lugarnacimiento' => $validated['lugarnacimiento'],
                    'nacionalidad' => $validated['nacionalidad'],
                    'sexo' => $validated['sexo'],
                    'direccion' => $validated['direccion'],
                    'telefono' => $validated['telefono'] ?? null,
                    'celular' => $validated['celular'] ?? null,
                    'email' => $validated['email'],
                    'tipo' => 'Estudiante',
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ]);
                }

                // Crea la ficha académica si falta; para una ficha existente solo actualiza el certificado BTH opcional.
                if (! DB::table('estudiante')->where('id_persona', $idPersona)->exists()) {
                    DB::table('estudiante')->insert([
                    'id_persona' => $idPersona,
                    'fecha' => $validated['fecha'],
                    'diplomabachiller' => (int) $validated['diplomabachiller'],
                    'nombrecontacto' => $validated['nombrecontacto'],
                    'celularcontacto' => $validated['celularcontacto'],
                    'parentescocontacto' => $validated['parentescocontacto'],
                    'nombrecolegio' => $validated['nombrecolegio'],
                    'caractercolegio' => $validated['caractercolegio'],
                    'egresocolegio' => $validated['egresocolegio'],
                    'becado' => (int) ($validated['becado'] ?? 0),
                    'deposito' => $validated['deposito'],
                    'traspaso_convalidacion' => (int) ($validated['traspaso_convalidacion'] ?? 0),
                    'id_carrera' => $validated['id_carrera'],
                    'id_gestionacademica' => $validated['id_gestionacademica'],
                    'matricula' => random_int(1000, 9999),
                    ...$archivosGuardados,
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ]);
                } elseif (isset($archivosGuardados['path_bth'])) {
                    DB::table('estudiante')->where('id_persona', $idPersona)->update([
                        'path_bth' => $archivosGuardados['path_bth'],
                        'updated_at' => $ahora,
                    ]);
                }

                $inscripcionesPrevias = DB::table('inscrito')
                    ->where('id_persona', $idPersona)
                    ->where('id_carrera', $validated['id_carrera'])
                    ->count();

                DB::table('cursa')->updateOrInsert(
                    [
                        'id_persona' => $idPersona,
                        'id_carrera' => $validated['id_carrera'],
                        'id_gestionacademica' => $validated['id_gestionacademica'],
                    ],
                    ['nivelinicio' => $validated['nivelinicio'], 'created_at' => $ahora, 'updated_at' => $ahora]
                );

                // Registra la inscripción y vincula su comprobante y pago a la misma operación.
                $idInscrito = DB::table('inscrito')->insertGetId([
                    'codigo' => date('Y').$idPersona,
                    'fecha' => $validated['fecha'],
                    'numero' => $inscripcionesPrevias + 1,
                    'tipo' => $estudianteExistente ? 2 : 1,
                    'becado' => (int) ($validated['becado'] ?? 0),
                    'deposito' => $validated['deposito'],
                    'id_carrera' => $validated['id_carrera'],
                    'id_persona' => $idPersona,
                    'id_gestionacademica' => $validated['id_gestionacademica'],
                    'turno' => $turno,
                    'paralelo' => $paralelo,
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ]);

                $monto = $this->montoInscripcion(
                    (int) $validated['id_carrera'],
                    (int) $validated['id_gestionacademica'],
                    (int) $validated['nivelinicio']
                );
                $idPago = DB::table('pago')->insertGetId([
                    'concepto' => null,
                    'monto' => $monto,
                    'pagado' => false,
                    'estado' => true,
                    'id_inscrito' => $idInscrito,
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ]);
                DB::table('comprobante')->insert([
                    'deposito' => trim($validated['deposito']),
                    'fecha' => $validated['fecha'],
                    'valido' => false,
                    'id_inscrito' => $idInscrito,
                    'id_usuario' => auth()->id(),
                    'id_estudiante' => $idPersona,
                    'id_carrera' => $validated['id_carrera'],
                    'id_gestionacademica' => $validated['id_gestionacademica'],
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ]);
                DB::table('detalle')->insert([
                    'nombre' => 'Inscripción',
                    'monto' => $monto,
                    'id_pago' => $idPago,
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ]);

                $rolEstudiante = Rol::firstOrCreate(['nombre' => 'Estudiante']);
                $usuario = User::where('id_persona', $idPersona)
                    ->lockForUpdate()
                    ->first();

                if (! $usuario) {
                    $credencialesNuevas = $this->credencialesEstudiante->crear($idPersona, $rolEstudiante);

                    return [
                        'usuario' => $credencialesNuevas['usuario'],
                        'contrasena' => $credencialesNuevas['contrasena'],
                        'rol' => $rolEstudiante,
                        'persona' => DB::table('personas')->where('id_persona', $idPersona)->first(),
                        'carrera' => DB::table('carreras')
                            ->where('id_carrera', $validated['id_carrera'])
                            ->value('nombre'),
                    ];
                }

                if (! Cuenta::where('id_persona', $idPersona)
                    ->where('id_rol', $rolEstudiante->id_rol)
                    ->exists()) {
                    Cuenta::create([
                        'id_persona' => $idPersona,
                        'id_rol' => $rolEstudiante->id_rol,
                        'usuario' => $usuario->usuario,
                        'password' => $usuario->password,
                    ]);
                }

                return null;
            });

            if ($credenciales) {
                $datosPdf = [
                    'titulo' => 'COMPROBANTE DE CREDENCIALES DE ACCESO',
                    'user' => (object) [
                        'name' => trim(implode(' ', array_filter([
                            $credenciales['persona']->nombre,
                            $credenciales['persona']->primerapellido,
                            $credenciales['persona']->segundoapellido,
                        ]))),
                        'ci' => $credenciales['persona']->ci,
                        'role' => $credenciales['rol']->nombre,
                        'carrera' => $credenciales['carrera'] ?? '-',
                        'email' => $credenciales['persona']->email,
                        'username' => $credenciales['usuario']->usuario,
                    ],
                    'plainPassword' => $credenciales['contrasena'],
                    'fecha' => now()->format('d/m/Y H:i'),
                ];

                return Pdf::loadView('pdf.credenciales', $datosPdf)
                    ->stream('credenciales_'.$credenciales['usuario']->usuario.'.pdf');
            }

            $mensaje = $estudianteExistente
                ? 'La inscripción se registró usando la ficha existente del estudiante. Se conservaron sus credenciales.'
                : 'Estudiante registrado correctamente.';

            return redirect()->route('estudiante_nuevo.index')->with('success', $mensaje);
        } catch (\Illuminate\Validation\ValidationException $exception) {
            // Evita dejar archivos huérfanos si la validación transaccional detecta un conflicto.
            Storage::disk('public')->delete(array_values($archivosGuardados));
            throw $exception;
        } catch (\Throwable $exception) {
            Storage::disk('public')->delete(array_values($archivosGuardados));
            report($exception);

            return back()->withInput()->withErrors([
                'error' => 'No se pudo completar el registro. Verifica los datos e inténtalo nuevamente.',
            ]);
        }
    }

    /**
     * Impide asignar a la misma persona más de una inscripción o postulación en el mismo turno y gestión.
     */
    private function validarTurnoNoRepetido(?int $idPersona, string $ci, int $gestionId, int $turno): void
    {
        $inscritoEnElTurno = $idPersona !== null && DB::table('inscrito')
            ->where('id_persona', $idPersona)
            ->where('id_gestionacademica', $gestionId)
            ->where('turno', $turno)
            ->where('activo', true)
            ->whereNull('id_inscrito_reemplazo')
            ->exists();

        $postulanteEnElTurno = DB::table('postulante')
            ->where('ci', $ci)
            ->where('id_gestionacademica', $gestionId)
            ->where('turno', $turno)
            ->exists();

        if ($inscritoEnElTurno || $postulanteEnElTurno) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'turno' => 'La persona ya tiene una inscripción o postulación en ese turno para la gestión vigente.',
            ]);
        }
    }
}