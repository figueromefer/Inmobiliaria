<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Movimiento;
use App\Models\ReporteEntrega;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReporteEntregaTest extends TestCase
{
    use RefreshDatabase;

    public function test_entrega_bloquea_solo_movimientos_incluidos_y_conserva_snapshot_hasta_reapertura(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $agent = User::factory()->create(['role' => User::ROLE_AGENT]);
        $cliente = Cliente::create(['nombre' => 'Cliente reporte', 'rfc' => '', 'domicilio' => '']);
        $included = $this->movement($cliente, '2026-11-05', '1000');
        $excluded = $this->movement($cliente, '2026-12-05', '500');
        $params = ['cliente_id' => $cliente->pk_cliente, 'mes' => '2026-11', 'fecha_desde' => '2026-11-01', 'fecha_hasta' => '2026-11-30'];
        $this->actingAs($agent)->get(route('reportes.mensual', $params))->assertSee('Marcar reporte como entregado')->assertSee('quedarán bloqueados');
        $this->post(route('reportes.mensual.cerrar'), $params)->assertRedirect();
        $entrega = ReporteEntrega::sole();
        $this->assertSame('2026-11-01', $entrega->fecha_desde->format('Y-m-d'));
        $this->assertSame('2026-11-30', $entrega->fecha_hasta->format('Y-m-d'));
        $this->assertEquals([$included->id], $entrega->movimientos->modelKeys());
        $this->post(route('reportes.mensual.cerrar'), $params)->assertRedirect();
        $this->assertSame(1, ReporteEntrega::count());
        $this->assertDatabaseHas('activity_logs', ['model_id' => $entrega->id, 'action' => 'report_delivered', 'user_id' => $agent->id]);
        $payload = ['asignado_a_tipo' => 'cliente', 'cliente_id' => $cliente->pk_cliente, 'concepto' => 'gasto', 'fecha' => '2026-11-05', 'importe' => '999', 'forma_pago' => 'efectivo', 'estado_pago' => 'liquidado', 'afecta_saldo_cliente' => '1'];
        $this->put(route('movimientos.update', $included), $payload)->assertSessionHasErrors('movimiento');
        $this->actingAs($admin)->delete(route('movimientos.destroy', $included))->assertSessionHasErrors('movimiento');
        $this->assertSame('1000.00', $included->fresh()->importe);
        $this->put(route('movimientos.update', $excluded), $payload)->assertSessionHasNoErrors();
        $this->assertSame('999.00', $excluded->fresh()->importe);
        $this->post(route('movimientos.store'), $payload)->assertSessionHasNoErrors();
        $this->get(route('reportes.mensual', $params))->assertSee('Reporte cerrado / entregado')->assertSee('1,000.00')->assertDontSee('999.00');
        $this->get(route('reportes.mensual.pdf', $params))->assertOk();
        $this->actingAs($agent)->post(route('reportes.mensual.reabrir', $entrega))->assertForbidden();
        $this->actingAs($admin)->post(route('reportes.mensual.reabrir', $entrega))->assertRedirect();
        $this->post(route('reportes.mensual.reabrir', $entrega))->assertRedirect();
        $this->assertDatabaseHas('activity_logs', ['model_id' => $entrega->id, 'action' => 'report_reopened', 'user_id' => $admin->id]);
        $this->assertDatabaseCount('reporte_entregas', 1);
        $this->delete(route('movimientos.destroy', $included))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('movimientos', ['id' => $included->id]);
    }

    public function test_renta_adelantada_se_bloquea_mientras_cualquiera_de_dos_reportes_siga_cerrado(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $cliente = Cliente::create(['nombre' => 'Cliente renta', 'rfc' => '', 'domicilio' => '']);
        $rent = $this->movement($cliente, '2026-12-05', '500');
        $rent->forceFill(['concepto' => 'renta', 'created_at' => '2026-11-20 10:00:00'])->save();
        $this->actingAs($admin)->post(route('reportes.mensual.cerrar'), ['cliente_id' => $cliente->pk_cliente, 'mes' => '2026-11', 'fecha_desde' => '2026-11-01', 'fecha_hasta' => '2026-11-30'])->assertRedirect();
        $nov = ReporteEntrega::where('mes_referencia', '2026-11')->sole();
        $this->assertContains($rent->id, $nov->movimientos->modelKeys());
        $this->post(route('reportes.mensual.cerrar'), ['cliente_id' => $cliente->pk_cliente, 'mes' => '2026-12', 'fecha_desde' => '2026-12-01', 'fecha_hasta' => '2026-12-31'])->assertRedirect();
        $dec = ReporteEntrega::where('mes_referencia', '2026-12')->sole();
        $this->assertContains($rent->id, $dec->movimientos->modelKeys());
        $this->post(route('reportes.mensual.reabrir', $nov))->assertRedirect();
        $this->delete(route('movimientos.destroy', $rent))->assertSessionHasErrors('movimiento');
        $this->post(route('reportes.mensual.reabrir', $dec))->assertRedirect();
        $this->delete(route('movimientos.destroy', $rent))->assertSessionHasNoErrors();
    }

    public function test_eliminacion_de_iguala_automatica_no_elude_el_cierre(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $cliente = Cliente::create(['nombre' => 'Cliente iguala', 'rfc' => '', 'domicilio' => '']);
        $rent = $this->movement($cliente, '2026-11-05', '1000');
        $rent->update(['concepto' => 'renta']);
        $charge = $this->movement($cliente, '2026-11-05', '100');
        $charge->update(['concepto' => 'iguala', 'source_movimiento_id' => $rent->id, 'auto_generated' => true]);
        $this->actingAs($admin)->post(route('reportes.mensual.cerrar'), ['cliente_id' => $cliente->pk_cliente, 'mes' => '2026-11', 'fecha_desde' => '2026-11-01', 'fecha_hasta' => '2026-11-30'])->assertRedirect();
        try {
            \Illuminate\Support\Facades\DB::transaction(fn () => app(\App\Services\AutomaticContractChargeService::class)->removeOrCancelForSource($rent));
            $this->fail('Una iguala incluida no debe eliminarse.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertDatabaseHas('movimientos', ['id' => $charge->id]);
        }
    }

    private function movement(Cliente $cliente, string $date, string $amount): Movimiento
    {
        return Movimiento::create(['cliente_id' => $cliente->pk_cliente, 'asignado_a_tipo' => 'cliente', 'concepto' => 'gasto', 'fecha' => $date, 'importe' => $amount, 'forma_pago' => 'efectivo', 'approval_status' => 'approved', 'estado_pago' => 'liquidado', 'afecta_saldo_cliente' => true]);
    }
}
