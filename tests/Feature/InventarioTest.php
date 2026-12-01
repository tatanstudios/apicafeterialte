<?php

namespace Tests\Feature;

use App\Models\ConfiguracionNegocio;
use App\Models\Inventario;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\UnidadesMedida;
use Tests\TestCase;

class InventarioTest extends TestCase
{
    private function crearProducto(float $stock = 0): Producto
    {
        $unidad = UnidadesMedida::create(['nombre' => 'Unidad', 'estado' => true]);

        $producto = Producto::create([
            'nombre'           => 'Pan francés',
            'tipo'             => 'bien',
            'costo_unitario'   => 0.05,
            'unidad_medida_id' => $unidad->id,
        ]);

        Inventario::create(['producto_id' => $producto->id, 'stock_actual' => $stock, 'stock_minimo' => 0]);

        return $producto;
    }

    private function registrar(Producto $producto, string $tipo, float $cantidad)
    {
        return $this->postJson('/api/inventario/entradas/registrar', [
            'fecha' => now()->toDateString(),
            'tipo'  => $tipo,
            'items' => [['producto_id' => $producto->id, 'cantidad' => $cantidad]],
        ]);
    }

    public function test_entradas_y_salidas_tienen_cada_una_su_permiso(): void
    {
        $producto = $this->crearProducto(10);

        // El mesero hace las dos de entrada; si el administrador le quita las salidas, solo entra
        $mesero = $this->actuarComo('mesero');
        $this->assertTrue($mesero->can('inventario.registrar') && $mesero->can('inventario.salidas'));
        \Spatie\Permission\Models\Role::findByName('mesero', 'api')->revokePermissionTo('inventario.salidas');
        $mesero->unsetRelation('roles')->unsetRelation('permissions');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $this->registrar($producto, 'entrada', 5)->assertOk();
        $this->registrar($producto, 'salida', 2)->assertStatus(403);
        $this->assertEquals(15, (float) Inventario::where('producto_id', $producto->id)->value('stock_actual'));

        // Varias líneas a la vez (entrada por categoría)
        $otro = Producto::create(['nombre' => 'Concha', 'tipo' => 'bien', 'costo_unitario' => 0.10, 'unidad_medida_id' => $producto->unidad_medida_id]);
        Inventario::create(['producto_id' => $otro->id, 'stock_actual' => 0, 'stock_minimo' => 0]);
        $this->postJson('/api/inventario/entradas/registrar', [
            'fecha' => now()->toDateString(), 'tipo' => 'entrada', 'descripcion' => 'Ingreso del día',
            'items' => [['producto_id' => $producto->id, 'cantidad' => 20], ['producto_id' => $otro->id, 'cantidad' => 12]],
        ])->assertOk();
        $this->assertEquals(35, (float) Inventario::where('producto_id', $producto->id)->value('stock_actual'));
        $this->assertEquals(12, (float) Inventario::where('producto_id', $otro->id)->value('stock_actual'));
    }

    public function test_el_mesero_registra_la_entrada_solo_con_cantidad_y_descripcion(): void
    {
        $producto = $this->crearProducto(10);

        // Aunque mande costo y otra fecha, va con fecha de hoy y sin costo
        $this->actuarComo('mesero');
        $this->postJson('/api/inventario/entradas/registrar', [
            'fecha' => now()->subDays(3)->toDateString(), 'tipo' => 'entrada', 'descripcion' => 'Lo trajo don Juan',
            'items' => [['producto_id' => $producto->id, 'cantidad' => 5, 'costo_unitario' => 99]],
        ])->assertOk();

        $entrada = \App\Models\EntradaInventario::latest('id')->first();
        $this->assertSame(now()->toDateString(), $entrada->fecha->toDateString());
        $this->assertSame('Lo trajo don Juan', $entrada->descripcion);
        $this->assertEquals(15, (float) Inventario::where('producto_id', $producto->id)->value('stock_actual'));
        $this->assertEquals(0.05, (float) $producto->fresh()->costo_unitario);

        // Con «inventario.entrada_completa» el costo sí entra al costo promedio
        $this->actuarComo('encargado_inventario');
        $this->postJson('/api/inventario/entradas/registrar', [
            'fecha' => now()->toDateString(), 'tipo' => 'entrada',
            'items' => [['producto_id' => $producto->id, 'cantidad' => 5, 'costo_unitario' => 0.25]],
        ])->assertOk();
        $this->assertNotEquals(0.05, (float) $producto->fresh()->costo_unitario);
    }

    public function test_entrada_aumenta_stock_y_registra_usuario_y_auditoria(): void
    {
        $usuario  = $this->actuarComo('encargado_inventario');
        $producto = $this->crearProducto(10);

        $this->registrar($producto, 'entrada', 5)->assertOk()->assertJsonPath('success', 1);

        $this->assertEquals(15, (float) $producto->inventario()->first()->stock_actual);

        $movimiento = MovimientoInventario::first();
        $this->assertSame($usuario->id, $movimiento->usuario_id);
        $this->assertSame('entrada_inventario', $movimiento->referencia_tipo);
        $this->assertEquals(10, (float) $movimiento->stock_anterior);

        $this->assertDatabaseHas('auditorias', ['modulo' => 'inventario', 'accion' => 'entrada', 'usuario_id' => $usuario->id]);
    }

    public function test_listado_de_entradas_muestra_nombre_del_usuario(): void
    {
        $this->actuarComo('encargado_inventario', ['nombre' => 'Rosa Encargada']);
        $producto = $this->crearProducto(0);
        $this->registrar($producto, 'entrada', 3)->assertOk();

        $this->getJson('/api/inventario/entradas')
            ->assertOk()
            ->assertJsonPath('0.usuario', 'Rosa Encargada');
    }

    public function test_salida_bloqueada_si_no_se_permite_stock_negativo(): void
    {
        ConfiguracionNegocio::actual()->update(['permitir_stock_negativo' => false]);
        $this->actuarComo('encargado_inventario');
        $producto = $this->crearProducto(2);

        $this->registrar($producto, 'salida', 5)
            ->assertStatus(422)
            ->assertJsonPath('status', 'BUSINESS_RULE');

        // Nada cambió: la transacción se revirtió completa
        $this->assertEquals(2, (float) $producto->inventario()->first()->stock_actual);
        $this->assertSame(0, MovimientoInventario::count());
    }

    public function test_salida_permitida_con_stock_negativo_si_la_configuracion_lo_permite(): void
    {
        $this->actuarComo('encargado_inventario');
        $producto = $this->crearProducto(2);

        $this->registrar($producto, 'salida', 5)->assertOk();

        $this->assertEquals(-3, (float) $producto->inventario()->first()->stock_actual);
    }

    public function test_cajero_no_registra_ni_ajusta_inventario(): void
    {
        $this->actuarComo('cajero'); // tiene inventario.ver, no registrar ni ajustar
        $producto = $this->crearProducto(2);

        $this->registrar($producto, 'ajuste', 10)->assertStatus(403);
        $this->registrar($producto, 'entrada', 10)->assertStatus(403);
    }

    public function test_ajuste_sin_permiso_de_ajustar_se_rechaza(): void
    {
        $usuario = $this->actuarComo('encargado_inventario');
        $usuario->roles()->first()->revokePermissionTo('inventario.ajustar');
        $producto = $this->crearProducto(2);

        $this->registrar($producto, 'ajuste', 10)->assertStatus(403);
        $this->registrar($producto, 'entrada', 1)->assertOk();
    }

    public function test_crear_producto_crea_su_fila_de_inventario(): void
    {
        $this->actuarComo('encargado_inventario');
        $unidad = UnidadesMedida::create(['nombre' => 'Unidad', 'estado' => true]);

        $id = $this->postJson('/api/productos/registro', [
            'nombre'           => 'Concha',
            'clase'            => 'producto_terminado',
            'se_vende'         => true,
            'controla_stock'   => true,
            'permite_fraccion' => false,
            'costo_unitario'   => 0.10,
            'precio_venta'     => 0.35,
            'stock_minimo'     => 20,
            'unidad_medida_id' => $unidad->id,
        ])->assertOk()->json('id');

        $this->assertDatabaseHas('inventario', ['producto_id' => $id, 'stock_actual' => 0, 'stock_minimo' => 20]);
        $this->assertDatabaseHas('productos', ['id' => $id, 'tipo' => 'bien', 'precio_venta' => 0.35]);
        $this->assertDatabaseHas('auditorias', ['modulo' => 'productos', 'accion' => 'crear', 'entidad_id' => $id]);
    }
}
