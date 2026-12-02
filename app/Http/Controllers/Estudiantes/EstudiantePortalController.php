<?php

namespace App\Http\Controllers\Estudiantes;

use App\Http\Controllers\Controller;
use App\Models\Carrera;
use App\Models\GestionAcademica;
use App\Models\Persona;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class EstudiantePortalController extends Controller
{
    /**
     * Muestra el historial de inscripciones y las materias de una gestión elegida.
     * Los parámetros recibidos por URL se contrastan con las opciones del estudiante
     * para evitar mostrar una carrera o gestión ajena a su historial.
     */
    public function estadoInscripcion(Request $request): View
    {
        $persona = $this->personaAutenticada();
        $inscripciones = collect();
        $carreras = collect();
        $gestiones = collect();
        $materias = collect();
        $inscripcionSeleccionada = null;
        $nivel = null;

        if ($persona?->estudiante) {
            // Se conserva el historial completo, incluidas las inscripciones reemplazadas,
            // para que el estudiante pueda reconocer los cambios de carrera.
            $inscripciones = DB::table('inscrito as i')
                ->join('carreras as c', 'c.id_carrera', '=', 'i.id_carrera')
                ->join('gestionacademica as ga', 'ga.id_gestionacademica', '=', 'i.id_gestionacademica')
                ->leftJoin('inscrito as ir', 'ir.id_inscrito', '=', 'i.id_inscrito_reemplazo')
                ->leftJoin('carreras as cr', 'cr.id_carrera', '=', 'ir.id_carrera')
                ->leftJoin('cursa as cu', function ($join): void {
                    $join->on('cu.id_persona', '=', 'i.id_persona')
                        ->on('cu.id_carrera', '=', 'i.id_carrera')
                        ->on('cu.id_gestionacademica', '=', 'i.id_gestionacademica');
                })
                ->where('i.id_persona', $persona->id_persona)
                ->where('i.activo', true)
                ->orderByDesc('ga.gestion')
                ->orderByDesc('ga.periodo')
                ->orderByDesc('i.id_gestionacademica')
                ->distinct()
                ->get([
                    'i.id_carrera',
                    'c.nombre as carrera',
                    'c.resolucionministerial1',
                    'c.resolucionministerial2',
                    'c.resolucionministerial3',
                    'c.regimen',
                    'i.id_gestionacademica',
                    'ga.gestion',
                    'ga.periodo',
                    'cu.nivelinicio',
                    'i.id_inscrito_reemplazo',
                    'cr.nombre as carrera_reemplazo',
                    'cr.resolucionministerial1 as resolucion_reemplazo1',
                    'cr.resolucionministerial2 as resolucion_reemplazo2',
                    'cr.resolucionministerial3 as resolucion_reemplazo3',
                ])
                ->map(function (object $inscripcion): object {
                    // Añade las resoluciones al nombre para identificar formalmente la carrera.
                    $inscripcion->carrera = Carrera::formatearNombreConResolucion(
                        $inscripcion->carrera,
                        $inscripcion->resolucionministerial1,
                        $inscripcion->resolucionministerial2,
                        $inscripcion->resolucionministerial3
                    );
                    if ($inscripcion->carrera_reemplazo !== null) {
                        $inscripcion->carrera_reemplazo = Carrera::formatearNombreConResolucion(
                            $inscripcion->carrera_reemplazo,
                            $inscripcion->resolucion_reemplazo1,
                            $inscripcion->resolucion_reemplazo2,
                            $inscripcion->resolucion_reemplazo3
                        );
                    }

                    return $inscripcion;
                });

            // Las opciones de consulta usan solo inscripciones vigentes; las reemplazadas
            // permanecen arriba como parte del historial, pero no se ofrecen para selección.
            $inscripcionesVigentes = $inscripciones->whereNull('id_inscrito_reemplazo')->values();
            $carrerasPorId = Carrera::whereIn('id_carrera', $inscripcionesVigentes->pluck('id_carrera')->unique())
                ->get()
                ->keyBy('id_carrera');
            $carreras = $inscripcionesVigentes->unique('id_carrera')
                ->map(fn (object $inscripcion): ?Carrera => $carrerasPorId->get($inscripcion->id_carrera))
                ->filter()
                ->values();
            $idCarrera = (int) $request->query('id_carrera', $carreras->first()->id_carrera ?? 0);
            if (! $carreras->contains(fn ($carrera): bool => (int) $carrera->id_carrera === $idCarrera)) {
                $idCarrera = (int) ($carreras->first()->id_carrera ?? 0);
            }

            // La gestión seleccionada debe pertenecer a la carrera escogida.
            $gestiones = GestionAcademica::query()
                ->whereIn(
                    'id_gestionacademica',
                    $inscripcionesVigentes->where('id_carrera', $idCarrera)->pluck('id_gestionacademica')
                )
                ->orderByDesc('gestion')
                ->orderByDesc('periodo')
                ->get();
            $idGestion = (int) $request->query('id_gestionacademica', $gestiones->first()->id_gestionacademica ?? 0);
            if (! $gestiones->contains(fn ($gestion): bool => (int) $gestion->id_gestionacademica === $idGestion)) {
                $idGestion = (int) ($gestiones->first()->id_gestionacademica ?? 0);
            }

            if ($idCarrera && $idGestion) {
                $inscripcionSeleccionada = DB::table('inscrito as i')
                    ->join('gestionacademica as ga', 'ga.id_gestionacademica', '=', 'i.id_gestionacademica')
                    ->join('carreras as c', 'c.id_carrera', '=', 'i.id_carrera')
                    ->where('i.id_persona', $persona->id_persona)
                    ->where('i.id_carrera', $idCarrera)
                    ->where('i.id_gestionacademica', $idGestion)
                    ->where('i.activo', true)
                    ->whereNull('i.id_inscrito_reemplazo')
                    ->first([
                        'i.id_inscrito',
                        'i.id_carrera',
                        'i.id_gestionacademica',
                        'c.regimen',
                        'ga.gestion',
                        'ga.periodo',
                    ]);

                if ($inscripcionSeleccionada) {
                    // Las materias y los datos del grupo se consultan para la inscripción elegida.
                    $materias = DB::table('inscrito_materia as im')
                        ->join('materia as m', 'm.id_materia', '=', 'im.id_materia')
                        ->leftJoin('grupo as g', 'g.id_grupo', '=', 'im.id_grupo')
                        ->leftJoin('empleados as e', 'e.id_persona', '=', 'g.id_persona')
                        ->leftJoin('personas as docente', 'docente.id_persona', '=', 'e.id_persona')
                        ->where('im.id_inscrito', $inscripcionSeleccionada->id_inscrito)
                        ->orderBy('m.nivel')
                        ->orderBy('m.numero')
                        ->orderBy('m.nombre')
                        ->get([
                            'm.nivel',
                            'm.numero',
                            'm.codigo',
                            'm.nombre',
                            'g.codigo as paralelo',
                            'g.turno',
                            'docente.nombre as docente_nombre',
                            'docente.primerapellido as docente_primerapellido',
                            'docente.segundoapellido as docente_segundoapellido',
                        ]);

                    $nivel = DB::table('cursa')
                        ->where('id_persona', $persona->id_persona)
                        ->where('id_carrera', $idCarrera)
                        ->where('id_gestionacademica', $idGestion)
                        ->value('nivelinicio');

                    if ($nivel === null) {
                        // Si no existe un nivel guardado para esta gestión, se estima según
                        // la cantidad de gestiones previas de la misma carrera.
                        $nivel = DB::table('inscrito as i')
                            ->join('gestionacademica as ga', 'ga.id_gestionacademica', '=', 'i.id_gestionacademica')
                            ->where('i.id_persona', $persona->id_persona)
                            ->where('i.id_carrera', $idCarrera)
                            ->where('i.activo', true)
                            ->whereNull('i.id_inscrito_reemplazo')
                            ->where(function ($query) use ($inscripcionSeleccionada): void {
                                $query->where('ga.gestion', '<', $inscripcionSeleccionada->gestion)
                                    ->orWhere(function ($query) use ($inscripcionSeleccionada): void {
                                        $query->where('ga.gestion', $inscripcionSeleccionada->gestion)
                                            ->where('ga.periodo', '<', $inscripcionSeleccionada->periodo);
                                    })
                                    ->orWhere(function ($query) use ($inscripcionSeleccionada): void {
                                        $query->where('ga.gestion', $inscripcionSeleccionada->gestion)
                                            ->where('ga.periodo', $inscripcionSeleccionada->periodo)
                                            ->where('i.id_gestionacademica', '<', $inscripcionSeleccionada->id_gestionacademica);
                                    });
                            })
                            ->distinct()
                            ->count('i.id_gestionacademica') + 1;
                    }
                }
            }
        }

        return view('estudiantes.estado_inscripcion.index', compact(
            'persona',
            'inscripciones',
            'carreras',
            'gestiones',
            'inscripcionSeleccionada',
            'materias',
            'nivel'
        ));
    }

    /**
     * Consulta los pagos vinculados a los comprobantes de inscripción del estudiante.
     * Este método solo prepara información para mostrar; no registra ni crea pagos.
     */
    public function historialEconomico(Request $request): View
    {
        $persona = $this->personaAutenticada();
        $carreras = collect();
        $pagos = collect();
        $carreraSeleccionada = null;

        if ($persona?->estudiante) {
            // Solo se permiten carreras con inscripciones vigentes del estudiante.
            $carreras = Carrera::whereIn(
                'id_carrera',
                DB::table('inscrito')
                    ->where('id_persona', $persona->id_persona)
                    ->where('activo', true)
                    ->whereNull('id_inscrito_reemplazo')
                    ->select('id_carrera')
            )->orderBy('nombre')->get();

            $idCarrera = (int) $request->query('id_carrera', $request->query('carreras', 0));
            $carreraSeleccionada = $carreras->contains(
                fn ($carrera): bool => (int) $carrera->id_carrera === $idCarrera
            )
                ? $idCarrera
                : (int) ($carreras->first()->id_carrera ?? 0);

            // Sigue los reemplazos hacia atrás para mostrar el pago original en la carrera vigente.
            $inscripcionesRelacionadas = DB::table('inscrito')
                ->where('id_persona', $persona->id_persona)
                ->where('id_carrera', $carreraSeleccionada)
                ->where('activo', true)
                ->whereNull('id_inscrito_reemplazo')
                ->pluck('id_inscrito')
                ->map(fn ($id): int => (int) $id);
            $inscripcionesPendientes = $inscripcionesRelacionadas;

            while ($inscripcionesPendientes->isNotEmpty()) {
                $antecesoras = DB::table('inscrito')
                    ->where('id_persona', $persona->id_persona)
                    ->whereIn('id_inscrito_reemplazo', $inscripcionesPendientes)
                    ->pluck('id_inscrito')
                    ->map(fn ($id): int => (int) $id);
                $nuevasAntecesoras = $antecesoras->diff($inscripcionesRelacionadas)->values();

                if ($nuevasAntecesoras->isEmpty()) {
                    break;
                }

                $inscripcionesRelacionadas = $inscripcionesRelacionadas
                    ->merge($nuevasAntecesoras)
                    ->unique()
                    ->values();
                $inscripcionesPendientes = $nuevasAntecesoras;
            }

            // Se agrupan los detalles por pago para presentar un único importe y concepto.
            $detalles = DB::table('detalle')
                ->select('id_pago')
                ->selectRaw('SUM(monto) as monto')
                ->selectRaw('MAX(nombre) as nombre')
                ->groupBy('id_pago');
            $pagosPorInscripcion = DB::table('pago as pago')
                ->leftJoinSub($detalles, 'detalle', 'detalle.id_pago', '=', 'pago.id_pago')
                ->select('pago.id_inscrito', 'pago.id_postulante')
                ->selectRaw('SUM(COALESCE(detalle.monto, pago.monto, 0)) as monto')
                ->selectRaw('MAX(detalle.nombre) as concepto')
                ->selectRaw('MIN(pago.pagado) as pagado')
                ->groupBy('pago.id_inscrito', 'pago.id_postulante');

            // El historial se arma desde comprobantes existentes y se relaciona con pagos
            // por inscripción o por postulante; aquí no se inserta ni modifica ningún pago.
            $pagos = DB::table('comprobante as cb')
                ->join('gestionacademica as ga', 'ga.id_gestionacademica', '=', 'cb.id_gestionacademica')
                ->join('carreras as c', 'c.id_carrera', '=', 'cb.id_carrera')
                ->leftJoin('inscrito as i', 'i.id_inscrito', '=', 'cb.id_inscrito')
                ->leftJoinSub($pagosPorInscripcion, 'pa', function ($join): void {
                    $join->on('pa.id_inscrito', '=', 'cb.id_inscrito')
                        ->orOn('pa.id_postulante', '=', 'cb.id_postulante');
                })
                ->where('cb.id_estudiante', $persona->id_persona)
                ->where('cb.activo', true)
                ->where(function ($query) use ($inscripcionesRelacionadas, $carreraSeleccionada): void {
                    $query->whereIn('cb.id_inscrito', $inscripcionesRelacionadas)
                        ->orWhere(function ($sinInscripcion) use ($carreraSeleccionada): void {
                            $sinInscripcion->whereNull('cb.id_inscrito')
                                ->where('cb.id_carrera', $carreraSeleccionada);
                        });
                })
                ->orderByDesc('ga.gestion')
                ->orderByDesc('ga.periodo')
                ->orderByDesc('cb.id_comprobante')
                ->get([
                    'cb.id_comprobante as id_pago',
                    DB::raw('COALESCE(pa.monto, 0) as monto'),
                    'pa.concepto',
                    'pa.pagado',
                    'cb.fecha',
                    'cb.id_gestionacademica',
                    'ga.gestion',
                    'ga.periodo',
                    'c.nombre as carrera',
                    'i.codigo',
                    'cb.deposito as comprobante',
                ]);
        }

        return view('estudiantes.historial_economico.index', compact(
            'persona',
            'carreras',
            'pagos',
            'carreraSeleccionada'
        ));
    }

    /**
     * Abre la ficha personal con los datos de la persona autenticada.
     */
    public function fileEstudiante(): View
    {
        $persona = $this->personaAutenticada();

        return view('estudiantes.file_estudiante.index', compact('persona'));
    }

    /**
     * Valida y guarda los datos editables de contacto y antecedentes escolares.
     * Los cambios en la persona y en su ficha de estudiante se realizan juntos.
     */
    public function actualizarFile(Request $request): RedirectResponse
    {
        $persona = $this->personaAutenticada();
        // Evita actualizar información de una cuenta que no tenga ficha de estudiante.
        abort_unless($persona?->estudiante, 403, 'La cuenta no está vinculada a una ficha de estudiante.');

        // Los límites y opciones permitidas se validan antes de iniciar la actualización.
        $datos = $request->validate([
            'direccion' => ['required', 'string', 'max:255'],
            'telefono' => ['nullable', 'string', 'max:20'],
            'celular' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:255'],
            'nombrecontacto' => ['nullable', 'string', 'max:255'],
            'celularcontacto' => ['nullable', 'string', 'max:20'],
            'parentescocontacto' => ['nullable', 'string', 'max:255'],
            'nombrecolegio' => ['nullable', 'string', 'max:255'],
            'caractercolegio' => ['nullable', 'in:Fiscal,Particular,Convenio'],
            'egresocolegio' => ['nullable', 'integer', 'between:1900,2100'],
        ]);

        // La transacción evita guardar solo una parte de los datos si ocurre un error.
        DB::transaction(function () use ($persona, $datos): void {
            $persona->update([
                'direccion' => $datos['direccion'],
                'telefono' => $datos['telefono'] ?? null,
                'celular' => $datos['celular'] ?? null,
                'email' => $datos['email'] ?? null,
            ]);

            $persona->estudiante->update([
                'nombrecontacto' => $datos['nombrecontacto'] ?? null,
                'celularcontacto' => $datos['celularcontacto'] ?? null,
                'parentescocontacto' => $datos['parentescocontacto'] ?? null,
                'nombrecolegio' => $datos['nombrecolegio'] ?? null,
                'caractercolegio' => $datos['caractercolegio'] ?? null,
                'egresocolegio' => $datos['egresocolegio'] ?? null,
            ]);
        });

        return redirect()
            ->route('estudiantes.file_estudiante')
            ->with('success', 'Tus datos se actualizaron correctamente.');
    }

    /**
     * Obtiene la persona de la sesión junto con su ficha de estudiante, si existe.
     */
    private function personaAutenticada(): ?Persona
    {
        $idPersona = request()->user()?->id_persona;
        if (! $idPersona) {
            return null;
        }

        return Persona::query()
            ->with('estudiante')
            ->find($idPersona);
    }
}
