<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\CategoriaGasto;
use App\Models\Gasto;
use App\Models\MetodoPago;
use App\Services\CajaService;
use Database\Seeders\CajaSeeder;
use Illuminate\Support\Str;
use Tests\TestCase;

// En los historiales por fecha el mesero ve solo lo que registró él y solo 7 días; el admin ve todo.
// El mesero paga gastos siempre de la caja, en efectivo y con fecha de hoy.
class HistorialPropioTest extends TestCase
{
    protected bool $turnoSigueAlUsuario = true;

    private Caja $caja;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CajaSeeder::class);
        $this->caja = Caja::first();
        CajaService::abrir($this->caja->id, 100, $this->crearUsuario('admin')->id);
    }

    // Pide «fuera de caja» con transferencia y otra fecha: para el mesero no cuenta
    private function gasto(string $descripcion)
    {
        return $this->postJson('/api/gastos', [
            'uuid'           => (string) Str::uuid(),
            'fecha'          => today()->subDays(3)->toDateString(),
            'categoria_id'   => CategoriaGasto::where('nombre', 'Gas')->value('id'),
            'descripcion'    => $descripcion,
            'monto'          => 10,
            'origen'         => 'externo',
            'caja_id'        => $this->caja->id,
            'metodo_pago_id' => MetodoPago::where('nombre', 'Transferencia')->value('id'), 'referencia' => 'TR-1',
        ])->assertCreated();
    }

    public function test_mesero_ve_solo_lo_suyo_y_el_admin_todo(): void
    {
        $this->actuarComo('mesero', ['nombre' => 'Ana']);
        $this->gasto('Gas de Ana');

        $this->actuarComo('mesero', ['nombre' => 'Luis']);
        $this->gasto('Gas de Luis');

        $this->getJson('/api/gastos')->assertOk()
            ->assertJsonCount(1, 'gastos')
            ->assertJsonPath('gastos.0.descripcion', 'Gas de Luis')
            ->assertJsonPath('total_monto', 10);
        $this->getJson('/api/pos/ventas')->assertOk();
        $this->getJson('/api/produccion')->assertOk();
        $this->getJson('/api/compras')->assertOk();

        $this->actuarComo('admin');
        $this->getJson('/api/gastos')->assertOk()->assertJsonCount(2, 'gastos');
    }

    public function test_mesero_ve_maximo_7_dias_y_su_gasto_es_de_hoy_de_la_caja_y_en_efectivo(): void
    {
        $mesero = $this->actuarComo('mesero', ['nombre' => 'Ana']);
        $this->gasto('Gas')->assertJsonPath('gasto.fecha', today()->toDateString());

        $gasto = Gasto::first();
        $this->assertSame('caja', $gasto->origen);
        $this->assertSame(MetodoPago::efectivo()->id, $gasto->metodo_pago_id);
        $this->assertNull($gasto->referencia);

        // Uno suyo de hace 10 días ya no aparece, ni pidiendo el mes completo
        $gasto->replicate()->fill([
            'numero' => 'G-VIEJO', 'uuid' => (string) Str::uuid(), 'fecha' => today()->subDays(10), 'usuario_id' => $mesero->id,
        ])->save();

        $this->getJson('/api/gastos?desde=' . today()->subDays(30)->toDateString())->assertOk()
            ->assertJsonCount(1, 'gastos')->assertJsonPath('total_monto', 10);

        $this->actuarComo('admin');
        $this->getJson('/api/gastos?desde=' . today()->subDays(30)->toDateString())->assertOk()->assertJsonCount(2, 'gastos');
    }
}
