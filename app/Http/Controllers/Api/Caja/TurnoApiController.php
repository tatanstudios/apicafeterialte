<?php

namespace App\Http\Controllers\Api\Caja;

use App\Http\Controllers\Controller;
use App\Models\Caja;
use App\Models\Comanda;
use App\Models\Compra;
use App\Models\ConfiguracionNegocio;
use App\Models\EntradaInventario;
use App\Models\Gasto;
use App\Models\Merma;
use App\Models\MovimientoCaja;
use App\Models\OrdenCompra;
use App\Models\Produccion;
use App\Models\TurnoCaja;
use App\Services\AuditoriaService;
use App\Services\AutorizacionService;
use App\Services\CajaService;
use App\Http\Controllers\Api\Mesas\MesaApiController;
use App\Services\InventarioService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TurnoApiController extends Controller
{
    private function errorValidacion($validator)
    {
        return response()->json([
            'success' => 0,
            'message' => $validator->errors()->first(),
            'errors'  => $validator->errors(),
        ], 422);
    }

    // Cierre ciego: quien no supervisa cajas no ve el efectivo esperado del turno abierto
    private function ocultarEsperado(Request $request): bool
    {
        return CajaService::ocultarEsperado();
    }

    private function formatoMovimiento(MovimientoCaja $m): array
    {
        return [
            'id'               => $m->id,
            'uuid'             => $m->uuid,
            'fecha'            => $m->created_at->format('Y-m-d H:i'),
            'tipo'             => $m->tipo,
            'tipo_texto'       => MovimientoCaja::TIPOS[$m->tipo] ?? $m->tipo,
            'entrada'          => $m->esEntrada(),
            'metodo_pago'      => $m->metodoPago?->nombre,
            'monto'            => (float) $m->monto,
            'concepto'         => $m->concepto,
            'referencia'       => $m->referencia,
            'documento_tipo'   => $m->documento_tipo,
            'documento_id'     => $m->documento_id,
            'usuario'          => $m->usuario?->nombre,
            'anulado'          => $m->anulado,
            'anulado_por'      => $m->anuladoPor?->nombre,
            'motivo_anulacion' => $m->motivo_anulacion,
            'manual'           => in_array($m->tipo, MovimientoCaja::TIPOS_MANUALES, true),
        ];
    }

    private function formatoTurno(TurnoCaja $t): array
    {
        return [
            'id'                     => $t->id,
            'caja_id'                => $t->caja_id,
            'caja'                   => $t->caja?->nombre,
            'estado'                 => $t->estado,
            'abierto_at'             => $t->abierto_at->format('Y-m-d H:i'),
            'cerrado_at'             => $t->cerrado_at?->format('Y-m-d H:i'),
            'usuario_apertura_id'    => $t->usuario_apertura_id,
            'usuario_apertura'       => $t->usuarioApertura?->nombre,
            'usuario_cierre'         => $t->usuarioCierre?->nombre,
            'fondo_inicial'          => (float) $t->fondo_inicial,
            'total_ventas'           => (float) $t->total_ventas,
            'total_ingresos'         => (float) $t->total_ingresos,
            'total_egresos'          => (float) $t->total_egresos,
            'efectivo_esperado'      => $t->efectivo_esperado !== null ? (float) $t->efectivo_esperado : null,
            'efectivo_contado'       => $t->efectivo_contado !== null ? (float) $t->efectivo_contado : null,
            'diferencia'             => $t->diferencia !== null ? (float) $t->diferencia : null,
            'observaciones_apertura' => $t->observaciones_apertura,
            'observaciones_cierre'   => $t->observaciones_cierre,
        ];
    }

    // Lo que se registró durante el turno fuera de la caja: compras, gastos, inventario, producción, mermas
    private function registros(TurnoCaja $turno): array
    {
        $fila = fn (string $tipo, $r, ?string $numero, string $descripcion, ?float $monto, bool $anulado = false) => [
            'tipo'        => $tipo,
            'id'          => $r->id,
            'numero'      => $numero,
            'descripcion' => $descripcion,
            'monto'       => $monto,
            'usuario'     => $r->usuario?->nombre,
            'fecha'       => $r->created_at->format('Y-m-d H:i'),
            'anulado'     => $anulado,
        ];
        $de = fn (string $modelo, array $con = []) => $modelo::where('turno_id', $turno->id)->with(['usuario:id,nombre', ...$con])->get();

        return collect()
            ->concat($de(OrdenCompra::class, ['proveedor:id,nombre'])->map(fn ($o) => $fila('Orden de compra', $o, $o->numero, $o->proveedor?->nombre ?? '', (float) $o->total, $o->estado === 'cancelada')))
            ->concat($de(Compra::class, ['proveedor:id,nombre'])->map(fn ($c) => $fila('Compra', $c, $c->numero, $c->proveedor?->nombre ?? '', (float) $c->total, $c->estado === 'anulada')))
            ->concat($de(Gasto::class)->map(fn ($g) => $fila('Gasto', $g, $g->numero, $g->descripcion ?? '', (float) $g->monto, (bool) $g->anulado)))
            ->concat($de(EntradaInventario::class)->map(fn ($e) => $fila('Entrada de inventario', $e, null, $e->descripcion ?? '', null)))
            ->concat($de(Produccion::class, ['producto:id,nombre'])->map(fn ($p) => $fila('Producción', $p, $p->numero, $p->producto?->nombre . ' × ' . (float) $p->cantidad_producida, (float) $p->costo_total, $p->estado === 'anulada')))
            ->concat($de(Merma::class, ['producto:id,nombre'])->map(fn ($m) => $fila('Merma', $m, null, $m->producto?->nombre . ' × ' . (float) $m->cantidad, (float) $m->costo_total, (bool) $m->anulada)))
            ->sortBy('fecha')->values()->all();
    }

    // Detalle completo: datos, resumen, movimientos y arqueos
    private function detalle(TurnoCaja $turno, bool $ocultarEsperado = false): array
    {
        $turno->load(['caja', 'usuarioApertura:id,nombre', 'usuarioCierre:id,nombre']);

        // Un turno cerrado usa su foto; uno abierto se calcula en vivo
        $resumen = CajaService::resumen($turno);

        $arqueos = $turno->arqueos()->with('usuario:id,nombre')->orderBy('id')->get()
            ->map(fn ($a) => [
                'id'                => $a->id,
                'tipo'              => $a->tipo,
                'fecha'             => $a->created_at->format('Y-m-d H:i'),
                'denominaciones'    => $a->denominaciones,
                'total_contado'     => (float) $a->total_contado,
                'efectivo_esperado' => $ocultarEsperado ? null : (float) $a->efectivo_esperado,
                'diferencia'        => $ocultarEsperado ? null : (float) $a->diferencia,
                'observaciones'     => $a->observaciones,
                'usuario'           => $a->usuario?->nombre,
            ]);

        $movimientos = $turno->movimientos()
            ->with(['metodoPago:id,nombre', 'usuario:id,nombre', 'anuladoPor:id,nombre'])
            ->orderByDesc('id')
            ->get()
            ->map(fn ($m) => $this->formatoMovimiento($m));

        if ($ocultarEsperado) {
            $resumen['efectivo_esperado'] = null;
        }

        return [
            'turno'       => $this->formatoTurno($turno),
            'resumen'     => $resumen,
            'movimientos' => $movimientos,
            'arqueos'     => $arqueos,
            'registros'   => $this->registros($turno),
            'cierre_ciego' => $ocultarEsperado,
        ];
    }

    private function turnoAbiertoOFalla(TurnoCaja $turno)
    {
        if (!$turno->estaAbierto()) {
            return response()->json(['success' => 0, 'status' => 'BUSINESS_RULE', 'message' => 'El turno de caja está cerrado'], 422);
        }
        return null;
    }

    // GET /caja/turno-actual?caja_id=
    public function actual(Request $request)
    {
        $validator = validator($request->all(), ['caja_id' => 'required|integer|exists:cajas,id'], [
            'caja_id.required' => 'Selecciona la caja de este dispositivo',
            'caja_id.exists'   => 'La caja seleccionada no existe',
        ]);
        if ($validator->fails()) {
            return $this->errorValidacion($validator);
        }

        $caja  = Caja::find($request->caja_id);
        $turno = TurnoCaja::where('caja_id', $caja->id)->where('estado', 'abierto')->first();

        // Turno de otra persona que se fue sin cerrarlo: solo se puede cerrar (ver CajaService::exigirTurnoPropio)
        $usuario = $request->user();
        $ajeno = $turno && !CajaService::puedeOperarEn($turno, $usuario);

        return response()->json([
            'success'     => 1,
            'caja'        => ['id' => $caja->id, 'nombre' => $caja->nombre, 'activo' => $caja->activo],
            'turno_ajeno' => $ajeno,
            // Datos del negocio → «Avisar si no alcanza el cambio» (lo usa la ventana de cobro)
            'aviso_cambio' => (bool) ConfiguracionNegocio::actual()->aviso_cambio,
        ] + ($turno ? $this->detalle($turno, $this->ocultarEsperado($request)) : ['turno' => null] + $this->alAbrir($caja)));
    }

    /**
     * Lo que ve quien recibe la caja antes de abrir: quién la cerró y qué quedó por comprar
     * (en vivo, por si alguien ya compró algo después del cierre).
     */
    private function alAbrir(Caja $caja): array
    {
        $anterior = TurnoCaja::with('usuarioCierre:id,nombre')->where('caja_id', $caja->id)
            ->where('estado', 'cerrado')->latest('cerrado_at')->first();

        return [
            'turno_anterior' => $anterior ? [
                'id'               => $anterior->id,
                'cerrado_at'       => $anterior->cerrado_at?->format('Y-m-d H:i'),
                'cerro'            => $anterior->usuarioCierre?->nombre,
                'efectivo_contado' => $anterior->efectivo_contado !== null ? (float) $anterior->efectivo_contado : null,
            ] : null,
            // El efectivo no se retira al cerrar: lo contado queda como fondo del siguiente turno
            'fondo_sugerido' => CajaService::efectivoQueQuedo($caja->id),
            'por_comprar' => InventarioService::productosEnAlerta(true),
            // Con «Permitir vender sin existencia» la lista sale en gris: las existencias pueden no ser reales
            'stock_negativo' => (bool) ConfiguracionNegocio::actual()->permitir_stock_negativo,
        ];
    }

    // POST /caja/turnos/abrir
    public function abrir(Request $request)
    {
        $validator = validator($request->all(), [
            'caja_id'        => 'required|integer|exists:cajas,id',
            'fondo_inicial'  => 'nullable|numeric|min:0|max:99999',
            'denominaciones' => 'nullable|array',
            'observaciones'  => 'nullable|string|max:500',
        ], [
            'caja_id.required'       => 'Selecciona la caja',
            'fondo_inicial.min'      => 'El fondo inicial no puede ser negativo',
        ]);
        if ($validator->fails()) {
            return $this->errorValidacion($validator);
        }

        // Sin «caja.elegir_caja» solo se abre en la caja asignada al usuario
        CajaService::exigirCajaPermitida((int) $request->caja_id, $request->user());

        // Lo que quedó en la gaveta al cerrar el turno anterior pasa al nuevo turno
        $queQuedo = CajaService::efectivoQueQuedo((int) $request->caja_id);

        // Si se contó por denominaciones, manda el conteo del servidor; sin monto, lo que quedó
        $fondo = $request->filled('denominaciones')
            ? CajaService::totalDenominaciones(array_filter($request->denominaciones, fn ($c) => (int) $c > 0))
            : ($request->filled('fondo_inicial') ? (float) $request->fondo_inicial : ($queQuedo ?? 0.0));

        // Abrir con otro monto (ej. el dueño se llevó dinero sin registrarlo) pide explicar por qué
        // y, a quien no tiene «caja.cambiar_fondo» (el mesero), el código de seguridad del administrador
        // La primera vez de la caja (no hay turno anterior) el fondo base es $0: el mesero no
        // abre con el monto que quiera sin el código del administrador
        $autorizoFondo = null;
        if ($queQuedo === null && abs($fondo) >= 0.005) {
            $autorizoFondo = AutorizacionService::autorizar($request->user(), 'caja.cambiar_fondo',
                'Es el primer turno de esta caja. Abrir con fondo inicial necesita el código de seguridad del administrador');
        }
        if ($queQuedo !== null && abs($fondo - $queQuedo) >= 0.005) {
            if (!trim((string) $request->observaciones)) {
                return response()->json([
                    'success' => 0,
                    'status'  => 'BUSINESS_RULE',
                    'message' => 'En la caja quedaron $' . number_format($queQuedo, 2) . ' del turno anterior. Si abres con otro monto, escribe en observaciones por qué.',
                ], 422);
            }
            $autorizoFondo = AutorizacionService::autorizar($request->user(), 'caja.cambiar_fondo',
                'En la caja quedaron $' . number_format($queQuedo, 2) . '. Abrir con otro monto necesita el código de seguridad del administrador');
        }

        // El turno es de quien inició sesión: cada empleado entra con su usuario y abre su turno
        $responsable = $request->user();
        $turno = CajaService::abrir($request->caja_id, $fondo, $responsable->id, $request->observaciones);

        AuditoriaService::registrar('caja', 'abrir_turno', $turno, null, [
            'responsable'    => $responsable->nombre,
            'caja_id'        => $turno->caja_id,
            'fondo_inicial'  => $fondo,
            'fondo_anterior' => $queQuedo,
            'denominaciones' => $request->denominaciones,
            // Quién autorizó abrir con otro monto (si no fue el mismo responsable)
            'fondo_autorizado_por' => $autorizoFondo && $autorizoFondo->id !== $responsable->id ? $autorizoFondo->nombre : null,
        ], $request->observaciones);

        return response()->json([
            'success' => 1,
            'message' => 'Turno abierto',
        ] + $this->detalle($turno, $this->ocultarEsperado($request)), 201);
    }

    // POST /caja/turnos/{turno}/movimientos — ingresos y egresos manuales
    public function movimiento(Request $request, TurnoCaja $turno)
    {
        $validator = validator($request->all(), [
            'uuid'           => 'nullable|uuid',
            'tipo'           => ['required', Rule::in(MovimientoCaja::TIPOS_MANUALES)],
            'monto'          => 'required|numeric|gt:0|max:99999',
            'concepto'       => 'required|string|max:300',
            'metodo_pago_id' => 'nullable|integer|exists:metodos_pago,id',
            'referencia'     => 'nullable|string|max:100',
        ], [
            'tipo.in'           => 'Solo se pueden registrar ingresos o egresos',
            'monto.required'    => 'Indica el monto',
            'monto.gt'          => 'El monto debe ser mayor a 0',
            'concepto.required' => 'Indica el concepto',
        ]);
        if ($validator->fails()) {
            return $this->errorValidacion($validator);
        }

        if ($error = $this->turnoAbiertoOFalla($turno)) {
            return $error;
        }
        // Quien supervisa las cajas (monitor de cajas) registra ingresos y egresos en el turno de
        // cualquiera sin entrar a ese turno; los demás, solo en el suyo (o el que comparten)
        if (!$request->user()->can('caja.historial')) {
            CajaService::exigirTurnoPropio($turno);
        }

        // Sin el permiso caja.movimientos lo autoriza el administrador con su código de seguridad
        $autorizo = AutorizacionService::autorizar($request->user(), 'caja.movimientos',
            ($request->tipo === 'ingreso' ? 'Registrar un ingreso' : 'Registrar un egreso') . ' necesita el código de seguridad del administrador');

        $mov = CajaService::registrarMovimiento(
            turno:        $turno,
            tipo:         $request->tipo,
            monto:        (float) $request->monto,
            concepto:     $request->concepto,
            usuarioId:    $request->user()->id,
            metodoPagoId: $request->metodo_pago_id,
            referencia:   $request->referencia,
            uuid:         $request->uuid,
        );

        if ($mov->wasRecentlyCreated) {
            AuditoriaService::registrar('caja', $mov->tipo, $mov, null, $mov->toArray() + [
                'autorizado_por' => $autorizo->id !== $request->user()->id ? $autorizo->nombre : null,
            ], $mov->concepto);
        }

        return response()->json([
            'success'    => 1,
            'message'    => $mov->tipo === 'ingreso' ? 'Ingreso registrado' : 'Egreso registrado',
            'movimiento' => $this->formatoMovimiento($mov->load(['metodoPago', 'usuario'])),
        ], $mov->wasRecentlyCreated ? 201 : 200);
    }

    // POST /caja/movimientos/{movimiento}/anular
    public function anularMovimiento(Request $request, MovimientoCaja $movimiento)
    {
        $validator = validator($request->all(), ['motivo' => 'required|string|max:300'], [
            'motivo.required' => 'Indica el motivo de la anulación',
        ]);
        if ($validator->fails()) {
            return $this->errorValidacion($validator);
        }

        $autorizo = AutorizacionService::autorizar($request->user(), 'caja.movimientos',
            'Anular un ingreso o egreso necesita el código de seguridad del administrador');

        $mov = CajaService::anularMovimiento($movimiento, $request->motivo, $request->user()->id);

        AuditoriaService::registrar('caja', 'anular_movimiento', $mov,
            ['anulado' => false], ['anulado' => true, 'monto' => (float) $mov->monto, 'tipo' => $mov->tipo,
                'autorizado_por' => $autorizo->id !== $request->user()->id ? $autorizo->nombre : null], $request->motivo);

        return response()->json(['success' => 1, 'message' => 'Movimiento anulado']);
    }

    private function reglasConteo(): array
    {
        return [
            'denominaciones'   => 'nullable|array',
            'denominaciones.*' => 'integer|min:0',
            'efectivo_contado' => 'nullable|required_without:denominaciones|numeric|min:0|max:999999',
            'observaciones'    => 'nullable|string|max:500',
        ];
    }

    private function mensajesConteo(): array
    {
        return [
            'denominaciones.*.integer'          => 'Las cantidades de billetes y monedas deben ser números enteros',
            'efectivo_contado.required_without' => 'Indica el efectivo contado',
        ];
    }

    // POST /caja/turnos/{turno}/arqueos
    public function arqueo(Request $request, TurnoCaja $turno)
    {
        $validator = validator($request->all(), $this->reglasConteo(), $this->mensajesConteo());
        if ($validator->fails()) {
            return $this->errorValidacion($validator);
        }

        $arqueo = CajaService::arqueo(
            $turno,
            $request->denominaciones,
            $request->filled('efectivo_contado') ? (float) $request->efectivo_contado : null,
            $request->user()->id,
            $request->observaciones,
        );

        AuditoriaService::registrar('caja', 'arqueo', $turno, null, $arqueo->toArray());

        $ocultar = $this->ocultarEsperado($request);

        return response()->json([
            'success'       => 1,
            'message'       => 'Arqueo registrado',
            'total_contado' => (float) $arqueo->total_contado,
            'diferencia'    => $ocultar ? null : (float) $arqueo->diferencia,
        ], 201);
    }

    // POST /caja/turnos/{turno}/cerrar
    public function cerrar(Request $request, TurnoCaja $turno)
    {
        // Sin «caja.contar_cierre» (el mesero) no escribe el efectivo contado: se cierra con lo esperado
        // y lo que traiga la petición se ignora
        $usarEsperado = !$request->user()->can('caja.contar_cierre');

        $reglas = $this->reglasConteo();
        if ($usarEsperado) {
            $reglas['efectivo_contado'] = 'nullable';
        }
        $validator = validator($request->all(), $reglas, $this->mensajesConteo());
        if ($validator->fails()) {
            return $this->errorValidacion($validator);
        }

        $turno = CajaService::cerrar(
            $turno,
            $request->denominaciones,
            $request->filled('efectivo_contado') ? (float) $request->efectivo_contado : null,
            $request->user()->id, // lo cierra quien tiene la sesión
            $request->observaciones,
            $usarEsperado,
        );

        AuditoriaService::registrar('caja', 'cerrar_turno', $turno, null, $this->formatoTurno($turno));

        // Ya cerrado se muestra todo, también en cierre ciego
        return response()->json([
            'success' => 1,
            'message' => 'Turno cerrado',
        ] + $this->detalle($turno));
    }

    // POST /caja/turnos/{turno}/reabrir
    public function reabrir(Request $request, TurnoCaja $turno)
    {
        $validator = validator($request->all(), ['motivo' => 'required|string|max:300'], [
            'motivo.required' => 'Indica el motivo para reabrir el turno',
        ]);
        if ($validator->fails()) {
            return $this->errorValidacion($validator);
        }

        $antes = $this->formatoTurno($turno);
        $turno = CajaService::reabrir($turno);

        AuditoriaService::registrar('caja', 'reabrir_turno', $turno, $antes, $this->formatoTurno($turno), $request->motivo);

        return response()->json(['success' => 1, 'message' => 'Turno reabierto'] + $this->detalle($turno));
    }

    // GET /caja/turnos/{turno} — reporte del turno
    public function mostrar(Request $request, TurnoCaja $turno)
    {
        $usuario = $request->user();

        // Sin permiso de historial, solo los turnos que el usuario abrió o cerró, o el abierto que comparte
        if (!$usuario->can('caja.historial')
            && $turno->usuario_apertura_id !== $usuario->id
            && $turno->usuario_cierre_id !== $usuario->id
            && !($turno->estaAbierto() && CajaService::puedeOperarEn($turno, $usuario))) {
            return response()->json(['success' => false, 'status' => 'FORBIDDEN', 'message' => 'No tienes permisos para ver este turno.'], 403);
        }

        $ocultar = $turno->estaAbierto() && $this->ocultarEsperado($request);

        return response()->json(['success' => 1] + $this->detalle($turno, $ocultar));
    }

    /**
     * GET /caja/monitor — cómo van todas las cajas ahora mismo (para el administrador):
     * cada caja con su turno abierto en vivo (o lo que quedó al cerrar), el dinero de hoy
     * de todas las cajas por forma de pago y los últimos cierres con su diferencia.
     */
    public function monitor(Request $request)
    {
        $metodos = \App\Models\MetodoPago::orderBy('orden')->get()->keyBy('id');

        // Neto por método de una colección de movimientos vigentes
        $porMetodo = fn ($movs) => $movs->groupBy('metodo_pago_id')->map(function ($grupo, $id) use ($metodos) {
            $m = $metodos->get($id);
            $entradas = (float) $grupo->filter(fn ($x) => $x->esEntrada())->sum('monto');
            $salidas  = (float) $grupo->reject(fn ($x) => $x->esEntrada())->sum('monto');

            return [
                'metodo_pago_id'  => $id ? (int) $id : null,
                'nombre'          => $m?->nombre ?? 'Sin forma de pago',
                'afecta_efectivo' => (bool) ($m?->afecta_efectivo ?? false),
                'entradas'        => round($entradas, 2),
                'salidas'         => round($salidas, 2),
                'neto'            => round($entradas - $salidas, 2),
                'orden'           => $m?->orden ?? 999,
            ];
        })->sortBy('orden')->map(fn ($f) => collect($f)->except('orden')->all())->values();

        $suma = fn ($movs, string $tipo) => round((float) $movs->where('tipo', $tipo)->sum('monto'), 2);
        $totales = fn ($movs) => [
            'ventas'       => $suma($movs, 'venta'),
            'devoluciones' => $suma($movs, 'devolucion'),
            'ingresos'     => round($suma($movs, 'ingreso') + $suma($movs, 'abono') + $suma($movs, 'anticipo'), 2),
            'egresos'      => round($suma($movs, 'egreso') + $suma($movs, 'gasto') + $suma($movs, 'pago_proveedor'), 2),
            'num_ventas'   => $movs->where('tipo', 'venta')->count(),
        ];

        $cajas = Caja::with(['turnoAbierto.usuarioApertura:id,nombre'])->orderByDesc('activo')->orderBy('nombre')->get()
            ->map(function (Caja $caja) use ($porMetodo, $totales) {
                $turno = $caja->turnoAbierto;

                $ultimoCierre = TurnoCaja::with('usuarioCierre:id,nombre')->where('caja_id', $caja->id)
                    ->where('estado', 'cerrado')->latest('cerrado_at')->latest('id')->first();
                $cierre = $ultimoCierre ? [
                    'id'               => $ultimoCierre->id,
                    'cerrado_at'       => $ultimoCierre->cerrado_at?->format('Y-m-d H:i'),
                    'cerro'            => $ultimoCierre->usuarioCierre?->nombre,
                    'total_ventas'     => (float) $ultimoCierre->total_ventas,
                    'efectivo_contado' => $ultimoCierre->efectivo_contado !== null ? (float) $ultimoCierre->efectivo_contado : null,
                    'diferencia'       => $ultimoCierre->diferencia !== null ? (float) $ultimoCierre->diferencia : null,
                ] : null;

                $enCurso = null;
                if ($turno) {
                    $movs = MovimientoCaja::with('usuario:id,nombre')->where('turno_id', $turno->id)->where('anulado', false)->get();
                    $metodosTurno = $porMetodo($movs);
                    $esperado = round((float) $turno->fondo_inicial + $metodosTurno->where('afecta_efectivo', true)->sum('neto'), 2);
                    $arqueo = $turno->arqueos()->latest('id')->first();

                    $enCurso = [
                        'id'                => $turno->id,
                        'usuario_apertura'  => $turno->usuarioApertura?->nombre,
                        'abierto_at'        => $turno->abierto_at->format('Y-m-d H:i'),
                        'fondo_inicial'     => (float) $turno->fondo_inicial,
                        'efectivo_esperado' => $esperado,
                        'por_metodo'        => $metodosTurno,
                        'ventas_por_usuario' => $movs->where('tipo', 'venta')->groupBy('usuario_id')
                            ->map(fn ($g) => ['usuario' => $g->first()->usuario?->nombre, 'cantidad' => $g->count(), 'total' => round((float) $g->sum('monto'), 2)])
                            ->sortByDesc('total')->values(),
                        'ultimo_arqueo'     => $arqueo ? [
                            'fecha'         => $arqueo->created_at->format('Y-m-d H:i'),
                            'total_contado' => (float) $arqueo->total_contado,
                            'diferencia'    => (float) $arqueo->diferencia,
                        ] : null,
                        'ultimo_movimiento' => $movs->max('created_at')?->format('Y-m-d H:i'),
                    ] + $totales($movs);
                }

                return [
                    'id'     => $caja->id,
                    'nombre' => $caja->nombre,
                    'activo' => $caja->activo,
                    'estado' => $turno ? 'abierta' : 'cerrada',
                    // Lo que debería haber en la gaveta: en vivo si está abierta; si no, lo contado al cerrar
                    'efectivo_en_gaveta' => $enCurso ? $enCurso['efectivo_esperado'] : ($cierre['efectivo_contado'] ?? null),
                    'turno'         => $enCurso,
                    'ultimo_cierre' => $cierre,
                ];
            });

        // Hoy, en todas las cajas (turnos abiertos y cerrados): lo que entró por cada forma de pago
        $movsHoy = MovimientoCaja::where('anulado', false)->whereDate('created_at', today())->get();

        $cierres = TurnoCaja::with(['caja:id,nombre', 'usuarioApertura:id,nombre', 'usuarioCierre:id,nombre'])
            ->where('estado', 'cerrado')->latest('cerrado_at')->limit(8)->get()
            ->map(fn ($t) => $this->formatoTurno($t));

        return response()->json([
            'success'  => 1,
            'fecha'    => today()->toDateString(),
            'generado' => now()->format('Y-m-d H:i:s'),
            'resumen'  => [
                'cajas_abiertas'     => $cajas->where('estado', 'abierta')->count(),
                'cajas'              => $cajas->where('activo', true)->count(),
                'efectivo_en_cajas'  => round((float) $cajas->sum('efectivo_en_gaveta'), 2),
                'por_metodo_hoy'     => $porMetodo($movsHoy),
            ] + collect($totales($movsHoy))->mapWithKeys(fn ($v, $k) => ["{$k}_hoy" => $v])->all(),
            'cajas'    => $cajas->values(),
            'cierres_recientes' => $cierres,
        ]);
    }

    /**
     * GET /caja/turnos/{turno}/comandas?terminal_id=&area_id=&usuario_id=&estado=&buscar=
     * Las comandas que se enviaron a cocina o barra mientras el turno estuvo abierto: de las mesas
     * del salón y de la venta rápida de esa caja, de la más reciente a la más vieja. Trae también las opciones de los filtros.
     */
    public function comandas(Request $request, TurnoCaja $turno)
    {
        $validator = validator($request->all(), [
            'terminal_id' => 'nullable|integer',
            'area_id'     => 'nullable|integer',
            'usuario_id'  => 'nullable|integer',
            'estado'      => 'nullable|in:activas,cancelada',
            'buscar'      => 'nullable|string|max:80',
        ]);
        if ($validator->fails()) {
            return $this->errorValidacion($validator);
        }

        $delTurno = Comanda::query()
            // Las mesas sin caja asignada son de todo el salón; la venta rápida y las mesas con caja, de esa caja
            ->whereHas('orden.terminal', fn ($q) => $q->where(fn ($w) => $w->whereNull('caja_id')->orWhere('caja_id', $turno->caja_id)))
            ->where('enviada_at', '>=', $turno->abierto_at)
            ->when($turno->cerrado_at, fn ($q) => $q->where('enviada_at', '<=', $turno->cerrado_at));

        $comandas = (clone $delTurno)
            ->with(['area', 'orden.terminal', 'usuario:id,nombre', 'items.ticket:id,nombre'])
            ->when($request->filled('terminal_id'), fn ($q) => $q->whereHas('orden', fn ($o) => $o->where('terminal_id', $request->terminal_id)))
            ->when($request->filled('area_id'), fn ($q) => $q->where('area_id', $request->area_id))
            ->when($request->filled('usuario_id'), fn ($q) => $q->where('usuario_id', $request->usuario_id))
            ->when($request->estado === 'cancelada', fn ($q) => $q->where('estado', 'cancelada'))
            ->when($request->estado === 'activas', fn ($q) => $q->where('estado', '!=', 'cancelada'))
            // Número de comanda, producto, extra o nota («#12», «sodas», «uva», «sin hielo»)
            ->when($request->filled('buscar'), function ($q) use ($request) {
                $texto = trim(ltrim(trim($request->buscar), '#'));
                $like = '%' . mb_strtolower($texto) . '%';
                $q->where(fn ($w) => $w->where('numero', $texto)->orWhere('numero', 'like', '%' . $texto)
                    ->orWhereHas('items', fn ($i) => $i->where(fn ($x) => $x->where('nombre_producto', 'like', '%' . $texto . '%')
                        ->orWhere('notas', 'like', '%' . $texto . '%')
                        // Los extras se guardan en JSON: «Uva», «Leche deslactosada»
                        ->orWhereRaw('LOWER(CAST(modificadores AS CHAR)) LIKE ?', [$like]))));
            })
            ->orderByDesc('enviada_at')->orderByDesc('id')
            ->limit(300)->get();

        // Opciones de los filtros: solo lo que aparece en las comandas del turno
        $todas = (clone $delTurno)->with(['area:id,nombre', 'orden.terminal:id,nombre', 'usuario:id,nombre'])->get();

        return response()->json([
            'success'  => 1,
            'turno'    => ['id' => $turno->id, 'caja' => $turno->caja?->nombre, 'abierto_at' => $turno->abierto_at?->format('Y-m-d H:i:s'),
                'cerrado_at' => $turno->cerrado_at?->format('Y-m-d H:i:s')],
            'comandas' => $comandas->map(fn ($c) => MesaApiController::formatoComanda($c))->values(),
            'filtros'  => [
                'terminales' => $todas->map(fn ($c) => $c->orden?->terminal)->filter()->unique('id')->sortBy('nombre')
                    ->map(fn ($t) => ['id' => $t->id, 'nombre' => $t->nombre])->values(),
                'areas'      => $todas->map->area->filter()->unique('id')->sortBy('nombre')
                    ->map(fn ($a) => ['id' => $a->id, 'nombre' => $a->nombre])->values(),
                'usuarios'   => $todas->map->usuario->filter()->unique('id')->sortBy('nombre')
                    ->map(fn ($u) => ['id' => $u->id, 'nombre' => $u->nombre])->values(),
            ],
        ]);
    }

    // GET /caja/turnos?desde=&hasta=&caja_id=&usuario_id=&estado=&page=
    public function historial(Request $request)
    {
        $validator = validator($request->all(), [
            'desde'      => 'nullable|date',
            'hasta'      => 'nullable|date|after_or_equal:desde',
            'caja_id'    => 'nullable|integer',
            'usuario_id' => 'nullable|integer',
            'estado'     => 'nullable|in:abierto,cerrado',
        ]);
        if ($validator->fails()) {
            return $this->errorValidacion($validator);
        }

        $hasta = $request->filled('hasta') ? Carbon::parse($request->hasta)->endOfDay() : now()->endOfDay();
        $desde = \App\Support\HistorialPropio::recortarDesde($request->filled('desde') ? Carbon::parse($request->desde)->startOfDay() : $hasta->copy()->subDays(29)->startOfDay());

        $consulta = TurnoCaja::with(['caja:id,nombre', 'usuarioApertura:id,nombre', 'usuarioCierre:id,nombre'])
            ->whereBetween('abierto_at', [$desde, $hasta])
            ->when($request->filled('caja_id'), fn ($q) => $q->where('caja_id', $request->caja_id))
            ->when($request->filled('usuario_id'), fn ($q) => $q->where(fn ($w) => $w
                ->where('usuario_apertura_id', $request->usuario_id)
                ->orWhere('usuario_cierre_id', $request->usuario_id)))
            ->when($request->filled('estado'), fn ($q) => $q->where('estado', $request->estado));

        $totales = (clone $consulta)->where('estado', 'cerrado')->selectRaw('
                COUNT(*) as turnos,
                COALESCE(SUM(total_ventas), 0) as ventas,
                COALESCE(SUM(CASE WHEN diferencia < 0 THEN diferencia ELSE 0 END), 0) as faltantes,
                COALESCE(SUM(CASE WHEN diferencia > 0 THEN diferencia ELSE 0 END), 0) as sobrantes
            ')->first();

        $turnos = $consulta->orderByDesc('abierto_at')->paginate($request->integer('per_page', 25));

        return response()->json([
            'success'       => 1,
            'desde'         => $desde->toDateString(),
            'hasta'         => $hasta->toDateString(),
            'turnos'        => collect($turnos->items())->map(fn ($t) => $this->formatoTurno($t)),
            'totales'       => [
                'turnos'    => (int) $totales->turnos,
                'ventas'    => round((float) $totales->ventas, 2),
                'faltantes' => round((float) $totales->faltantes, 2),
                'sobrantes' => round((float) $totales->sobrantes, 2),
            ],
            'usuarios'      => \App\Models\Administrador::whereIn('id', TurnoCaja::select('usuario_apertura_id')
                ->union(TurnoCaja::whereNotNull('usuario_cierre_id')->select('usuario_cierre_id')))
                ->orderBy('nombre')->get(['id', 'nombre']),
            'pagina'        => $turnos->currentPage(),
            'total_paginas' => $turnos->lastPage(),
            'total'         => $turnos->total(),
        ]);
    }
}
