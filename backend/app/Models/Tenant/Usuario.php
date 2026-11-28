<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['nombre', 'apellido_paterno', 'apellido_materno', 'telefono', 'email', 'password', 'rol', 'estado', 'origen'])]
#[Hidden(['password'])]
class Usuario extends Authenticatable
{
    use HasApiTokens, Notifiable;

    protected $table = 'usuarios';

    protected $primaryKey = 'id_usuario';

    /**
     * Igual que el default de la columna, para que un usuario recién creado ya lo traiga sin
     * volver a leerlo (spec tenant/037).
     *
     * @var array<string, string>
     */
    protected $attributes = ['origen' => 'Panel'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'ultimo_acceso' => 'datetime',
            'autorizado_en' => 'datetime',
            'bienvenida_enviada_en' => 'datetime',
        ];
    }

    /**
     * Solicitudes de registro desde la app que nadie ha atendido (spec tenant/037, RN-13).
     */
    public static function solicitudesPendientes(): int
    {
        return self::where('origen', 'App')->where('estado', 'Pendiente')->count();
    }

    public function ciudades(): BelongsToMany
    {
        return $this->belongsToMany(Ciudad::class, 'usuario_ciudades', 'id_usuario', 'id_ciudad');
    }

    /**
     * Perfil de conductor del usuario (solo aplica cuando `rol = 'Conductor'`), usado por la app
     * panda_express para resolver el conductor autenticado sin pedir su id explícitamente
     * (spec tenant/013).
     */
    public function conductor(): HasOne
    {
        return $this->hasOne(Conductor::class, 'id_usuario', 'id_usuario');
    }
}
