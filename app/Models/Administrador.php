<?php

namespace App\Models;

use App\Notifications\ResetPasswordAdministrador;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Notifications\Notifiable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Auth\Passwords\CanResetPassword as ResetPasswordTrait;
use Spatie\Permission\Traits\HasRoles;

class Administrador extends Authenticatable
{
    use HasApiTokens, Notifiable, ResetPasswordTrait, HasRoles;
    protected $table = 'administradores'; // Asegúrate de tener el nombre correcto de la tabla

    protected $guard_name = 'api';

    protected $fillable = [
        'nombre',
        'email',
        'password',
        'estado',
        'caja_id',
        'ultimo_acceso',
        'pin',
        'pin_actualizado_at',
        'codigo_seguridad',
        'codigo_seguridad_actualizado_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'pin',
        'codigo_seguridad',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'estado' => 'boolean',
        'ultimo_acceso' => 'datetime',
        'pin' => 'hashed',
        'pin_actualizado_at' => 'datetime',
        'codigo_seguridad' => 'hashed',
        'codigo_seguridad_actualizado_at' => 'datetime',
    ];

    // Caja fija del usuario (ver CajaService::cajaDeUsuario)
    public function caja()
    {
        return $this->belongsTo(Caja::class);
    }

    public function sendPasswordResetNotification($token)
    {
        $this->notify(new ResetPasswordAdministrador($token));
    }


}
