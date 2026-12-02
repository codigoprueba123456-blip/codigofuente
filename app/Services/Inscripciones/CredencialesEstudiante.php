<?php

namespace App\Services\Inscripciones;

use App\Models\Cuenta;
use App\Models\Rol;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class CredencialesEstudiante
{
    /**
     * Crea el usuario y la cuenta de estudiante, y devuelve la contraseña solo para mostrarla una vez.
     */
    public function crear(int $idPersona, Rol $rol): array
    {
        $anio = now()->format('Y');
        $ultimoUsuario = User::where('usuario', 'LIKE', $anio.'%')
            ->orderByDesc('usuario')
            ->lockForUpdate()
            ->first();
        $contador = $ultimoUsuario
            ? ((int) substr($ultimoUsuario->usuario, 4)) + 1
            : 1;
        $nombreUsuario = $anio.str_pad($contador, 4, '0', STR_PAD_LEFT);
        $contrasena = Str::password(10, letters: true, numbers: true, symbols: false, spaces: false);
        $contrasenaHash = Hash::make($contrasena);
        $usuario = User::create([
            'id_persona' => $idPersona,
            'usuario' => $nombreUsuario,
            'password' => $contrasenaHash,
        ]);

        if (! Cuenta::where('id_persona', $idPersona)
            ->where('id_rol', $rol->id_rol)
            ->exists()) {
            Cuenta::create([
                'id_persona' => $idPersona,
                'id_rol' => $rol->id_rol,
                'usuario' => $usuario->usuario,
                'password' => $contrasenaHash,
            ]);
        }

        return [
            'usuario' => $usuario,
            'contrasena' => $contrasena,
        ];
    }
}
