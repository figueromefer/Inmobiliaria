<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Movimiento;
use App\Models\ReporteEntrega;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReporteRangoTest extends TestCase
{
    use RefreshDatabase;

    public function test_reporte_usa_rango_y_mes_independientes_y_cierra_solo_los_incluidos(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $cliente = Cliente::create(['nombre' => 'Cliente rango', 'rfc' => '', 'domicilio' => '']);
        $a = $this->mov($cliente, '2026-10-28', 1000);
        $b = $this->mov($cliente, '2026-11-30', 2000);
        $outside = $this->mov($cliente, '2026-10-27', 7000);
        $params = ['cliente_id' => $cliente->pk_cliente, 'mes' => '2026-11', 'fecha_desde' => '2026-10-28', 'fecha_hasta' => '2026-11-30'];
        $response = $this->actingAs($user)->get(route('reportes.mensual', $params))->assertOk()->assertSee('Mes de referencia: 2026-11')->assertSee('2026-10-28 a 2026-11-30');
        $this->assertSame(3000.0, (float) $response->viewData('resumen')['resultado_generado']);
        $this->get(route('reportes.mensual.pdf', $params))->assertOk();
        $this->post(route('reportes.mensual.cerrar'), $params)->assertSessionHasNoErrors();
        $report = ReporteEntrega::sole();
        $this->assertSame('2026-11', $report->mes_referencia);
        $this->assertSame('2026-10-28', $report->fecha_desde->toDateString());
        $this->assertSame('2026-11-30', $report->fecha_hasta->toDateString());
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $report->movimientos->modelKeys());
        $this->assertStringContainsString('28/10/2026 a 30/11/2026', $report->html_snapshot);
        $this->assertStringContainsString('noviembre 2026', mb_strtolower($report->html_snapshot));
        $this->delete(route('movimientos.destroy', $outside))->assertSessionHasNoErrors();
        $this->delete(route('movimientos.destroy', $a))->assertSessionHasErrors('movimiento');
        $this->get(route('reportes.mensual', $params))->assertSee('28/10/2026 a 30/11/2026');
        $bad = array_replace($params, ['fecha_desde' => '2026-11-01']);
        $this->post(route('reportes.mensual.cerrar'), $bad)->assertSessionHasErrors('fecha_desde');
        $this->get(route('reportes.mensual', $bad))->assertSessionHasErrors('fecha_desde');
    }

    public function test_mes_de_referencia_define_atribucion_de_pago_aunque_rango_empiece_en_octubre(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $cliente = Cliente::create(['nombre' => 'Cliente pago', 'rfc' => '', 'domicilio' => '']);
        $this->mov($cliente, '2026-11-01', 1000);
        $this->actingAs($user)->post(route('movimientos.store'), ['cliente_id' => $cliente->pk_cliente, 'asignado_a_tipo' => 'cliente', 'concepto' => 'pago_cliente', 'fecha' => '2026-11-09', 'importe' => 400, 'forma_pago' => 'efectivo', 'estado_pago' => 'liquidado', 'afecta_saldo_cliente' => 1, 'periodo_pago_modo' => 'periodo', 'periodo_pago_mes' => '2026-11', 'periodo_pago_saldo' => 1000])->assertSessionHasNoErrors();
        $params = ['cliente_id' => $cliente->pk_cliente, 'mes' => '2026-11', 'fecha_desde' => '2026-10-28', 'fecha_hasta' => '2026-11-30'];
        $response = $this->get(route('reportes.mensual', $params))->assertOk();
        $this->assertEquals(600, $response->viewData('resumen')['total_mes']);
        $this->assertEquals(0, $response->viewData('resumen')['pagos_anteriores']);
        $this->post(route('reportes.mensual.cerrar'), $params)->assertSessionHasNoErrors();
        $this->assertEquals(600, ReporteEntrega::sole()->atribucion_snapshot['resultado_generado'] - 400);
        $this->get(route('reportes.mensual', $params))->assertSee('Pagos aplicados al periodo: -$400.00');
    }

    public function test_rechaza_rangos_incompletos_invalidos_o_invertidos(): void
    {
        $cliente = Cliente::create(['nombre' => 'Cliente', 'rfc' => '', 'domicilio' => '']);
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $base = ['cliente_id' => $cliente->pk_cliente, 'mes' => '2026-11'];
        $this->post(route('reportes.mensual.cerrar'), $base)->assertSessionHasErrors(['fecha_desde', 'fecha_hasta']);
        $this->get(route('reportes.mensual', $base + ['fecha_desde' => '2026-11-01']))->assertSessionHasErrors('fecha_hasta');
        $this->post(route('reportes.mensual.cerrar'), $base + ['fecha_desde' => '2026-11-30', 'fecha_hasta' => '2026-10-28'])->assertSessionHasErrors('fecha_hasta');
        $this->post(route('reportes.mensual.cerrar'), $base + ['fecha_desde' => '2026-02-30', 'fecha_hasta' => '2026-11-30'])->assertSessionHasErrors('fecha_desde');
        $this->assertDatabaseCount('reporte_entregas', 0);
    }

    private function mov(Cliente $cliente, string $date, int $amount): Movimiento
    {
        return Movimiento::create(['cliente_id' => $cliente->pk_cliente, 'asignado_a_tipo' => 'cliente', 'concepto' => 'renta', 'fecha' => $date, 'importe' => $amount, 'forma_pago' => 'efectivo', 'approval_status' => 'approved', 'estado_pago' => 'liquidado', 'afecta_saldo_cliente' => true]);
    }
}
