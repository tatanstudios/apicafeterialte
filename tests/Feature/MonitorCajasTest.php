<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\MetodoPago;
use App\Models\TurnoCaja;
use Database\Seeders\CajaSeeder;
use Tests\TestCase;

// Monitor de cajas: el administrador ve cómo va el dinero de todas las cajas en vivo
class MonitorCajasTest extends TestCase
{
    public function test_admin_ve_cajas_abiertas_y_cerradas_con_su_dinero(): void
    {
        $this->seed(CajaSeeder::class);
        $principal = Caja::first();
        $otra = Caja::create(['nombre' => 'Caja 2', 'activo' => true]);
        $tarjeta = MetodoPago::where('afecta_efectivo', false)->firstOrFail();

        $this->actuarComo('admin');

        // Caja 2: turno cerrado con $30 contados (faltaron $5)
        $t2 = $this->postJson('/api/caja/turnos/abrir', ['caja_id' => $otra->id, 'fondo_inicial' => 35])->json('turno.id');
        $this->postJson("/api/caja/turnos/{$t2}/cerrar", ['efectivo_contado' => 30])->assertOk();

        // Caja principal: abierta con fondo 50, ingreso 20 en efectivo y egreso 10, ingreso 15 con tarjeta
        $t1 = $this->postJson('/api/caja/turnos/abrir', ['caja_id' => $principal->id, 'fondo_inicial' => 50])->json('turno.id');
        $this->postJson("/api/caja/turnos/{$t1}/movimientos", ['tipo' => 'ingreso', 'monto' => 20, 'concepto' => 'Cambio'])->assertCreated();
        $this->postJson("/api/caja/turnos/{$t1}/movimientos", ['tipo' => 'egreso', 'monto' => 10, 'concepto' => 'Hielo'])->assertCreated();
        $this->postJson("/api/caja/turnos/{$t1}/movimientos", ['tipo' => 'ingreso', 'monto' => 15, 'concepto' => 'Tarjeta', 'metodo_pago_id' => $tarjeta->id])->assertCreated();

        $r = $this->getJson('/api/caja/monitor')->assertOk()
            ->assertJsonPath('resumen.cajas_abiertas', 1)
            ->assertJsonPath('resumen.ingresos_hoy', 35)
            ->assertJsonPath('resumen.egresos_hoy', 10);

        $cajas = collect($r->json('cajas'))->keyBy('id');
        $this->assertSame('abierta', $cajas[$principal->id]['estado']);
        $this->assertEquals(60, $cajas[$principal->id]['turno']['efectivo_esperado']); // 50 + 20 − 10
        $this->assertEquals(60, $cajas[$principal->id]['efectivo_en_gaveta']);
        $this->assertSame('cerrada', $cajas[$otra->id]['estado']);
        $this->assertEquals(30, $cajas[$otra->id]['efectivo_en_gaveta']);
        $this->assertEquals(-5, $cajas[$otra->id]['ultimo_cierre']['diferencia']);
        $this->assertEquals(90, $r->json('resumen.efectivo_en_cajas'));
        $this->assertSame($t2, $r->json('cierres_recientes.0.id'));
        $this->assertSame(1, TurnoCaja::where('estado', 'abierto')->count());
    }

    public function test_mesero_no_ve_el_monitor(): void
    {
        $this->actuarComo('mesero');
        $this->getJson('/api/caja/monitor')->assertForbidden();
    }
}
