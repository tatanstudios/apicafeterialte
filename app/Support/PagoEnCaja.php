<?php

namespace App\Support;

use App\Models\MetodoPago;

/**
 * Gastos, compras de contado y pagos a proveedores: quien no tiene «pagos.fuera_de_caja»
 * (los meseros) siempre paga con dinero de la caja y en efectivo, aunque mande otra cosa.
 * El admin pasa siempre (Gate::before).
 */
class PagoEnCaja
{
    public static function aplica(): bool
    {
        $usuario = auth()->user();

        return $usuario && !$usuario->can('pagos.fuera_de_caja');
    }

    /** Cambia origen y forma de pago de $datos (o de $datos[$clave]) a caja + efectivo */
    public static function forzar(array $datos, ?string $clave = null): array
    {
        if (!self::aplica()) {
            return $datos;
        }

        $pago = $clave ? ($datos[$clave] ?? []) : $datos;
        $pago['origen'] = 'caja';
        $pago['metodo_pago_id'] = MetodoPago::efectivo()?->id;
        unset($pago['referencia']);

        if ($clave) {
            $datos[$clave] = $pago;
            return $datos;
        }

        return $pago;
    }
}
