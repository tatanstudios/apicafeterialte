<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Modificador extends Model
{
    protected $table = 'modificadores';

    protected $fillable = [
        'grupo_id',
        'nombre',
        'precio',
        'cantidad_maxima',
        'obligatorio',
        'exclusiva',
        'ocultar_ticket',
        'producto_id',
        'cantidad',
        'unidad_medida_id',
        'orden',
        'activo',
        'eliminada',
    ];

    protected $casts = [
        'precio' => 'decimal:2',
        'cantidad' => 'decimal:4',
        'cantidad_maxima' => 'integer',
        'orden' => 'integer',
        'activo' => 'boolean',
        'obligatorio' => 'boolean',
        'exclusiva' => 'boolean',
        'ocultar_ticket' => 'boolean',
        'eliminada' => 'boolean',
    ];

    public function grupo()
    {
        return $this->belongsTo(GrupoModificador::class, 'grupo_id');
    }

    // Insumo que se descuenta al vender la opción
    public function insumo()
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }

    public function unidad()
    {
        return $this->belongsTo(UnidadesMedida::class, 'unidad_medida_id');
    }

    /**
     * Ids de los extras elegidos, repitiendo los que se pidieron más de una vez
     * (Huevo extra ×2 → [7, 7]): así se cuentan el precio y el insumo.
     * @param array|null $elegidos [['id', 'opcion', 'precio', 'cantidad'?], ...] como se guardan en la orden
     */
    public static function ids(?array $elegidos): array
    {
        return collect($elegidos ?? [])->flatMap(fn ($m) => !empty($m['id'])
            ? array_fill(0, max(1, (int) ($m['cantidad'] ?? 1)), (int) $m['id']) : [])->values()->all();
    }

    /** Texto de cada extra para ticket, comanda y pantalla: «Huevo extra ×2», «Deslactosada» */
    public static function textos(?array $elegidos): array
    {
        return collect($elegidos ?? [])->map(fn ($m) => ($m['opcion'] ?? '')
            . ((int) ($m['cantidad'] ?? 1) > 1 ? ' ×' . (int) $m['cantidad'] : ''))->filter()->values()->all();
    }

    // ── «No va en el ticket» ────────────────────────────────────
    // Sale en la comanda («Salsa aparte» para cocina) pero no en el ticket ni la precuenta del cliente

    /** La opción no se imprime en el ticket del cliente. Las líneas guardadas antes se buscan por su id */
    public static function esOculta(array $m): bool
    {
        if (array_key_exists('oculto', $m)) {
            return (bool) $m['oculto'];
        }
        return !empty($m['id']) && in_array((int) $m['id'], self::idsOcultos(), true);
    }

    /** Los textos de los extras que no van en el ticket del cliente («Salsa aparte») */
    public static function ocultos(?array $elegidos): array
    {
        return self::textos(array_values(array_filter($elegidos ?? [], fn ($m) => !self::esPieza($m) && self::esOculta($m))));
    }

    private static function idsOcultos(): array
    {
        return once(fn () => self::where('ocultar_ticket', true)->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    // ── Bloque «por pieza» ──────────────────────────────────────
    // Su opción es la pieza misma (Soda de Pepsi): va en el nombre, «Soda · Pepsi», no como extra con «*»

    /** La opción elegida es de un bloque «por pieza». Las líneas de antes de marcarlo se buscan por su id */
    public static function esPieza(array $m): bool
    {
        if (array_key_exists('pieza', $m)) {
            return (bool) $m['pieza'];
        }
        return !empty($m['id']) && in_array((int) $m['id'], self::idsPieza(), true);
    }

    /** Los extras para ticket y comanda, sin la opción «por pieza» (esa va en el nombre) */
    public static function extras(?array $elegidos): array
    {
        return self::textos(array_values(array_filter($elegidos ?? [], fn ($m) => !self::esPieza($m))));
    }

    /** «Soda» con Pepsi por pieza → «Soda · Pepsi». Sin opción por pieza queda igual */
    public static function nombre(string $nombre, ?array $elegidos): string
    {
        $piezas = collect($elegidos ?? [])->filter(fn ($m) => self::esPieza($m))->pluck('opcion')->filter()->join(', ');
        return $piezas !== '' ? "{$nombre} · {$piezas}" : $nombre;
    }

    /**
     * Del nombre guardado en la venta («Soda · Pepsi (Hielo)»), el nombre con su pieza: «Soda · Pepsi».
     * Si después de «Soda · » no viene una opción «por pieza» (es una nota), queda «Soda».
     */
    public static function nombreConPieza(string $guardado, string $base): string
    {
        if (!str_starts_with($guardado, "{$base} · ")) {
            return $base;
        }
        $resto = mb_substr($guardado, mb_strlen($base) + 3);
        $nombres = self::nombresPieza();
        usort($nombres, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        foreach ($nombres as $pieza) {
            if ($resto === $pieza || str_starts_with($resto, "{$pieza} (") || str_starts_with($resto, "{$pieza} · ")) {
                return "{$base} · {$pieza}";
            }
        }
        return $base;
    }

    private static function idsPieza(): array
    {
        return once(fn () => self::whereHas('grupo', fn ($q) => $q->where('por_pieza', true))
            ->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    private static function nombresPieza(): array
    {
        return once(fn () => self::whereHas('grupo', fn ($q) => $q->where('por_pieza', true))
            ->pluck('nombre')->unique()->values()->all());
    }
}
