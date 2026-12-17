<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Movimiento;
use App\Models\PagoClientePeriodo;
use App\Models\ReporteEntrega;
use App\Models\User;
use App\Services\PagoClientePeriodoService;
use App\Services\ReporteFinancieroService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PagoClientePeriodoTest extends TestCase
{
    use RefreshDatabase;

    public function test_pago_noviembre_liquida_octubre_sin_reducir_el_resultado_de_noviembre(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $cliente = $this->cliente();
        $this->movement($cliente, 'renta', '2026-10-05', '12030');
        $this->actingAs($admin)->get(route('movimientos.create'))->assertOk()->assertSee('Periodo que liquida el pago');
        $this->actingAs($admin)->post(route('reportes.mensual.cerrar'), ['cliente_id' => $cliente->pk_cliente, 'mes' => '2026-10', 'fecha_desde' => '2026-10-01', 'fecha_hasta' => '2026-10-31'])->assertRedirect();
        $report = ReporteEntrega::sole();
        $this->assertEquals(12030, $report->saldo_disponible_cierre);
        $this->movement($cliente, 'renta', '2026-11-05', '15645');
        $this->movement($cliente, 'gasto', '2026-11-08', '1050');
        $this->movement($cliente, 'iguala', '2026-11-08', '1564.50');
        $this->post(route('movimientos.store'), $this->payment($cliente, '12030') + ['periodo_pago_modo' => 'reporte', 'reporte_entrega_id' => $report->id])->assertSessionHasNoErrors()->assertSessionHas('payment_summary.estado', 'total');
        $payment = Movimiento::where('concepto', 'pago_cliente')->sole();
        $this->assertSame('2026-10', $payment->periodoPago->mes_referencia);
        $reporte = app(ReporteFinancieroService::class)->generarPorCliente($cliente->pk_cliente, '2026-11-01', '2026-11-30');
        $this->assertEquals(13030.50, $reporte['periodo']['resultado_generado']);
        $this->assertEquals(13030.50, $reporte['periodo']['total_pagar_periodo']);
        $this->assertEquals(12030, $reporte['periodo']['pagos_aplicados_anteriores']);
        $this->assertEquals(0, $reporte['periodo']['saldo_anterior_pendiente']);
        $this->assertEquals(13030.50, $reporte['saldo_final']);
        $this->get(route('reportes.mensual', ['cliente_id' => $cliente->pk_cliente, 'mes' => '2026-11']))->assertSee('13,030.50')->assertSee('Periodo que liquida: 2026-10');
        $this->get(route('reportes.mensual.pdf', ['cliente_id' => $cliente->pk_cliente, 'mes' => '2026-11']))->assertOk();
        $this->get(route('reportes.mensual', ['cliente_id' => $cliente->pk_cliente, 'mes' => '2026-10']))->assertSee('Liquidación: Total');
        $this->post(route('reportes.mensual.reabrir', $report))->assertSessionHasErrors('reporte');
    }

    public function test_pagos_parcial_total_excedente_y_periodo_manual(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $cliente = $this->cliente();
        $ref = ['periodo_pago_modo' => 'periodo', 'periodo_pago_mes' => '2026-10', 'periodo_pago_saldo' => '12030'];
        foreach ([['5000', 'parcial', 7030, 0], ['7030', 'total', 0, 0], ['100', 'excedente', 0, 100]] as [$amount, $state, $remaining, $excess]) {
            $this->post(route('movimientos.store'), $this->payment($cliente, $amount) + $ref)->assertSessionHasNoErrors()->assertSessionHas('payment_summary.estado', $state);
            $summary = app(PagoClientePeriodoService::class)->resumen(PagoClientePeriodo::sole());
            $this->assertEquals($remaining, $summary['pendiente']);
            $this->assertEquals($excess, $summary['excedente']);
        }
        $this->assertDatabaseCount('pago_cliente_periodos', 1);
        $this->get(route('movimientos.create'))->assertOk()->assertSee('excedente');
    }

    public function test_reporte_acumulado_refleja_pago_posterior_del_periodo_anterior(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $cliente = $this->cliente();
        $this->movement($cliente, 'renta', '2026-10-05', '12030');
        $this->actingAs($admin)->post(route('reportes.mensual.cerrar'), ['cliente_id' => $cliente->pk_cliente, 'mes' => '2026-10', 'fecha_desde' => '2026-10-01', 'fecha_hasta' => '2026-10-31']);
        $october = ReporteEntrega::where('mes_referencia', '2026-10')->sole();
        $this->movement($cliente, 'renta', '2026-11-05', '15645');
        $this->movement($cliente, 'gasto', '2026-11-08', '1050');
        $this->movement($cliente, 'iguala', '2026-11-08', '1564.50');
        $this->post(route('reportes.mensual.cerrar'), ['cliente_id' => $cliente->pk_cliente, 'mes' => '2026-11', 'fecha_desde' => '2026-11-01', 'fecha_hasta' => '2026-11-30']);
        $november = ReporteEntrega::where('mes_referencia', '2026-11')->sole();
        $octoberPayment = $this->payment($cliente, '12030'); $octoberPayment['fecha'] = '2026-12-05';
        $this->post(route('movimientos.store'), $octoberPayment + ['periodo_pago_modo' => 'reporte', 'reporte_entrega_id' => $october->id])->assertSessionHasNoErrors();
        $this->get(route('reportes.mensual', ['cliente_id' => $cliente->pk_cliente, 'mes' => '2026-11']))
            ->assertSee('Saldo anterior: $12,030.00')->assertSee('Pago aplicado a saldo anterior: -$12,030.00')
            ->assertSee('Saldo anterior pendiente: $0.00')->assertSee('Generado en el periodo: $13,030.50')
            ->assertSee('Saldo pendiente total atribuido: $13,030.50');

        $novemberPayment = $this->payment($cliente, '13030.50'); $novemberPayment['fecha'] = '2026-12-06';
        $this->post(route('movimientos.store'), $novemberPayment + ['periodo_pago_modo' => 'reporte', 'reporte_entrega_id' => $november->id])->assertSessionHasNoErrors()->assertSessionHas('payment_summary.estado', 'total');
    }

    public function test_pago_diciembre_aplicado_a_noviembre_reduce_el_periodo_noviembre(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $cliente = $this->cliente();
        $this->movement($cliente, 'renta', '2026-11-05', '1000');
        $payment = $this->payment($cliente, '400'); $payment['fecha'] = '2026-12-09';
        $this->post(route('movimientos.store'), $payment + ['periodo_pago_modo' => 'periodo', 'periodo_pago_mes' => '2026-11', 'periodo_pago_saldo' => '1000'])->assertSessionHasNoErrors();
        $result = app(ReporteFinancieroService::class)->generarPorCliente($cliente->pk_cliente, '2026-11-01', '2026-11-30');
        $this->assertEquals(1000, $result['periodo']['resultado_generado']);
        $this->assertEquals(400, $result['periodo']['pagos_aplicados_actual']);
        $this->assertEquals(600, $result['periodo']['total_pagar_periodo']);
    }

    public function test_anticipo_de_periodo_futuro_no_se_descuenta_dos_veces_del_saldo_anterior(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $cliente = $this->cliente();
        $this->movement($cliente, 'renta', '2026-10-05', '1000');
        $this->movement($cliente, 'renta', '2026-11-05', '1000');
        $payment = $this->payment($cliente, '400'); $payment['fecha'] = '2026-10-09';
        $this->post(route('movimientos.store'), $payment + ['periodo_pago_modo' => 'periodo', 'periodo_pago_mes' => '2026-11', 'periodo_pago_saldo' => '1000'])->assertSessionHasNoErrors();
        $report = app(ReporteFinancieroService::class)->generarPorCliente($cliente->pk_cliente, '2026-11-01', '2026-11-30');
        $this->assertEquals(1000, $report['periodo']['saldo_anterior_atribuido']);
        $this->assertEquals(400, $report['periodo']['pagos_aplicados_actual']);
        $this->assertEquals(600, $report['periodo']['total_pagar_periodo']);
        $this->assertEquals(1600, $report['periodo']['saldo_atribuido_total']);
    }

    public function test_pago_ya_incluido_en_saldo_no_se_descuenta_dos_veces_y_cambios_exigen_revision(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $cliente = $this->cliente();
        $this->movement($cliente, 'renta', '2026-10-05', '12030');
        $this->actingAs($admin)->post(route('reportes.mensual.cerrar'), ['cliente_id' => $cliente->pk_cliente, 'mes' => '2026-10', 'fecha_desde' => '2026-10-01', 'fecha_hasta' => '2026-10-31']);
        $october = ReporteEntrega::where('mes_referencia', '2026-10')->sole();
        $this->movement($cliente, 'renta', '2026-11-05', '15645');
        $this->movement($cliente, 'gasto', '2026-11-08', '1050');
        $this->movement($cliente, 'iguala', '2026-11-08', '1564.50');
        $this->post(route('movimientos.store'), $this->payment($cliente, '12030') + ['periodo_pago_modo' => 'reporte', 'reporte_entrega_id' => $october->id])->assertSessionHasNoErrors();
        $paidOctober = Movimiento::where('concepto', 'pago_cliente')->sole();
        $this->post(route('reportes.mensual.cerrar'), ['cliente_id' => $cliente->pk_cliente, 'mes' => '2026-11', 'fecha_desde' => '2026-11-01', 'fecha_hasta' => '2026-11-30']);
        $november = ReporteEntrega::where('mes_referencia', '2026-11')->sole();
        $this->assertEquals(13030.50, $november->saldo_disponible_cierre);
        $novPay = $this->payment($cliente, '13030.50'); $novPay['fecha'] = '2026-12-06';
        $this->post(route('movimientos.store'), $novPay + ['periodo_pago_modo' => 'reporte', 'reporte_entrega_id' => $november->id])->assertSessionHas('payment_summary.estado', 'total');
        // Simulate an external historical correction: do not present a stale amount as certain.
        \Illuminate\Support\Facades\DB::table('movimientos')->where('id', $paidOctober->id)->update(['importe' => '10000']);
        $period = PagoClientePeriodo::where('mes_referencia', '2026-11')->sole();
        $summary = app(PagoClientePeriodoService::class)->resumen($period);
        $this->assertSame('requiere revisión', $summary['estado']);
        $this->assertNull($summary['pendiente']);
        $this->get(route('reportes.mensual', ['cliente_id' => $cliente->pk_cliente, 'mes' => '2026-11']))->assertSee('La liquidación requiere revisión');
        $this->post(route('movimientos.store'), $novPay + ['periodo_pago_modo' => 'reporte', 'reporte_entrega_id' => $november->id])->assertSessionHasErrors('periodo_pago_modo');
    }

    public function test_no_se_infiere_periodo_en_historicos_y_no_se_acepta_reporte_de_otro_cliente(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $cliente = $this->cliente();
        $other = Cliente::create(['nombre' => 'Otro', 'rfc' => '', 'domicilio' => '']);
        $legacy = $this->movement($cliente, 'pago_cliente', '2026-11-09', '500');
        $legacy->update(['notas' => 'Octubre']);
        $this->movement($cliente, 'renta', '2026-11-01', '1000');
        $result = app(ReporteFinancieroService::class)->generarPorCliente($cliente->pk_cliente, '2026-11-01', '2026-11-30');
        $this->assertEquals(500, $result['periodo']['pagos_sin_asignar']);
        $this->assertEquals(1000, $result['periodo']['total_pagar_periodo']);
        $this->assertEquals(500, $result['saldo_final']);
        $this->post(route('reportes.mensual.cerrar'), ['cliente_id' => $other->pk_cliente, 'mes' => '2026-10', 'fecha_desde' => '2026-10-01', 'fecha_hasta' => '2026-10-31']);
        $report = ReporteEntrega::sole();
        $this->post(route('movimientos.store'), $this->payment($cliente, '100') + ['periodo_pago_modo' => 'reporte', 'reporte_entrega_id' => $report->id])->assertSessionHasErrors('reporte_entrega_id');
        $this->assertDatabaseCount('pago_cliente_periodos', 0);
    }

    public function test_reporte_anterior_sin_saldo_numerico_exige_confirmacion_y_pago_pendiente_no_cuenta(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $cliente = $this->cliente();
        $this->actingAs($admin)->post(route('reportes.mensual.cerrar'), ['cliente_id' => $cliente->pk_cliente, 'mes' => '2026-10', 'fecha_desde' => '2026-10-01', 'fecha_hasta' => '2026-10-31']);
        $report = ReporteEntrega::sole();
        $report->update(['saldo_disponible_cierre' => null]);
        $data = $this->payment($cliente, '500') + ['periodo_pago_modo' => 'reporte', 'reporte_entrega_id' => $report->id];
        $this->post(route('movimientos.store'), $data)->assertSessionHasErrors('periodo_pago_saldo');
        $this->post(route('movimientos.store'), $data + ['periodo_pago_saldo' => '1000'])->assertSessionHasNoErrors();
        $period = PagoClientePeriodo::sole();
        $this->assertEquals(500, app(PagoClientePeriodoService::class)->resumen($period)['pagado']);
        $pending = $this->payment($cliente, '200');
        $pending['estado_pago'] = 'pendiente';
        $this->post(route('movimientos.store'), $pending + ['periodo_pago_modo' => 'reporte', 'reporte_entrega_id' => $report->id])->assertSessionHasNoErrors();
        $this->assertEquals(500, app(PagoClientePeriodoService::class)->resumen($period)['pagado']);
    }

    public function test_rechaza_cambiar_cliente_de_pago_asignado_sin_conciliar_el_periodo(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $cliente = $this->cliente();
        $other = Cliente::create(['nombre' => 'Otro', 'rfc' => '', 'domicilio' => '']);
        $data = $this->payment($cliente, '100') + ['periodo_pago_modo' => 'periodo', 'periodo_pago_mes' => '2026-10', 'periodo_pago_saldo' => '1000'];
        $this->post(route('movimientos.store'), $data)->assertSessionHasNoErrors();
        $movement = Movimiento::where('concepto', 'pago_cliente')->sole();
        $this->put(route('movimientos.update', $movement), $this->payment($other, '100'))->assertSessionHasErrors('periodo_pago_modo');
        $this->assertEquals($cliente->pk_cliente, $movement->fresh()->cliente_id);
    }

    private function cliente(): Cliente { return Cliente::create(['nombre' => 'Cliente periodo', 'rfc' => '', 'domicilio' => '']); }
    private function movement(Cliente $cliente, string $concept, string $date, string $amount): Movimiento
    {
        return Movimiento::create(['cliente_id' => $cliente->pk_cliente, 'asignado_a_tipo' => 'cliente', 'concepto' => $concept, 'fecha' => $date, 'importe' => $amount, 'forma_pago' => 'efectivo', 'approval_status' => 'approved', 'estado_pago' => 'liquidado', 'afecta_saldo_cliente' => true]);
    }
    private function payment(Cliente $cliente, string $amount): array
    {
        return ['cliente_id' => $cliente->pk_cliente, 'asignado_a_tipo' => 'cliente', 'concepto' => 'pago_cliente', 'fecha' => '2026-11-09', 'importe' => $amount, 'forma_pago' => 'efectivo', 'estado_pago' => 'liquidado', 'afecta_saldo_cliente' => 1];
    }
}
