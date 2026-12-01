<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

/**
 * Historiales por fecha (ventas, compras, gastos, producción, mermas, kárdex, cierres):
 * quien no tiene «historial.ver_todo» (los meseros) ve solo lo que registró él mismo
 * y solo de los últimos DIAS días (hoy incluido). El admin pasa siempre (Gate::before).
 */
class HistorialPropio
{
    public const DIAS = 7;

    public static function aplicar(Builder $consulta, string $columna = 'usuario_id', ?string $columnaFecha = null): Builder
    {
        $usuario = auth()->user();

        if ($usuario && !$usuario->can('historial.ver_todo')) {
            $consulta->where($consulta->getModel()->qualifyColumn($columna), $usuario->id);
        }

        return $columnaFecha ? self::limitarDias($consulta, $columnaFecha) : $consulta;
    }

    /** Primer día que puede ver el usuario actual (null = sin límite) */
    public static function desdeMinimo(): ?Carbon
    {
        $usuario = auth()->user();

        return $usuario && !$usuario->can('historial.ver_todo') ? today()->subDays(self::DIAS - 1) : null;
    }

    /** Solo los registros de los últimos DIAS días para quien no tiene «historial.ver_todo» */
    public static function limitarDias(Builder $consulta, string $columnaFecha): Builder
    {
        if ($minimo = self::desdeMinimo()) {
            $consulta->where($consulta->getModel()->qualifyColumn($columnaFecha), '>=', $minimo);
        }

        return $consulta;
    }

    /** Sube la fecha inicial de un rango al mínimo permitido (para resúmenes y kárdex) */
    public static function recortarDesde(Carbon $desde): Carbon
    {
        $minimo = self::desdeMinimo();

        return $minimo && $desde->lt($minimo) ? $minimo->copy() : $desde;
    }
}
