<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Proveedor extends Model
{
    use SoftDeletes;

    protected $table = 'proveedores';

    protected $fillable = [
        'nombre',
        'nit',
        'nrc',
        'contacto',
        'telefono',
        'correo',
        'direccion',
        'dias_credito',
        'saldo',
        'notas',
        'activo',
    ];

    protected $casts = [
        'dias_credito' => 'integer',
        'saldo' => 'decimal:2',
        'activo' => 'boolean',
    ];

    /**
     * Proveedor de las compras de contado en que no se eligió uno (se compró en la tienda
     * de la esquina). Se crea la primera vez que hace falta.
     */
    public static function sinProveedor(): self
    {
        return self::firstOrCreate(['nombre' => 'Sin proveedor'], ['dias_credito' => 0, 'saldo' => 0, 'activo' => true]);
    }

    public function compras()
    {
        return $this->hasMany(Compra::class);
    }

    public function cuentas()
    {
        return $this->hasMany(CuentaPagar::class);
    }

    public function pagos()
    {
        return $this->hasMany(PagoProveedor::class);
    }
}
