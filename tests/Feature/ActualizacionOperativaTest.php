<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Movimiento;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ActualizacionOperativaTest extends TestCase
{
    use RefreshDatabase;

    public function test_listado_muestra_direccion_y_telefono_sin_perder_busqueda_por_correo(): void
    {
        $client = Cliente::create(['nombre' => 'Cliente prueba', 'rfc' => 'XAXX010101000', 'domicilio' => 'Calle 123', 'celular' => '3312345678', 'correo' => 'buscar@example.test', 'notas' => 'Nota privada']);
        $this->actingAs(User::factory()->create())->get(route('clientes.index', ['search' => $client->correo]))
            ->assertOk()->assertSee('Dirección')->assertSee('Teléfono')->assertSee('Calle 123')->assertSee('3312345678')->assertDontSee('Nota privada');
    }

    public function test_cliente_y_movimiento_regresan_a_lista_filtrada_y_rechazan_redireccion_externa(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $client = Cliente::create(['nombre' => 'Cliente filtro', 'rfc' => 'XAXX010101000', 'domicilio' => 'Calle']);
        $url = '/clientes?search=filtro&page=3';
        $this->actingAs($user)->put(route('clientes.update', $client), ['nombre' => 'Cliente filtro', 'rfc' => 'XAXX010101000', 'domicilio' => 'Calle', 'return_url' => $url])
            ->assertRedirect(route('clientes.index').'?search=filtro&page=3#cliente-'.$client->pk_cliente);
        $this->actingAs($user)->put(route('clientes.update', $client), ['nombre' => 'Cliente filtro', 'return_url' => '//evil.test/clientes'])
            ->assertRedirect(route('clientes.index'));
        $movement = Movimiento::create(['cliente_id' => $client->pk_cliente, 'asignado_a_tipo' => 'cliente', 'concepto' => 'gasto_cliente', 'fecha' => '2026-11-01', 'importe' => 100, 'forma_pago' => 'efectivo']);
        $data = ['cliente_id' => $client->pk_cliente, 'asignado_a_tipo' => 'cliente', 'concepto' => 'gasto_cliente', 'fecha' => '2026-11-01', 'importe' => 100, 'forma_pago' => 'efectivo', 'return_url' => '/movimientos?q=cliente&page=2'];
        $this->actingAs($user)->put(route('movimientos.update', $movement), $data)->assertRedirect(route('movimientos.index').'?q=cliente&page=2#movimiento-'.$movement->id);
        $data['return_url'] = 'https://evil.test/movimientos';
        $this->actingAs($user)->put(route('movimientos.update', $movement), $data)->assertRedirect(route('movimientos.index'));
    }

    public function test_perfil_muestra_solo_comprobantes_del_cliente_y_listado_muestra_mes_correspondiente(): void
    {
        $client = Cliente::create(['nombre' => 'Cliente documentos', 'rfc' => 'XAXX010101000', 'domicilio' => 'Calle']);
        $other = Cliente::create(['nombre' => 'Otro cliente', 'rfc' => 'XAXX010101001', 'domicilio' => 'Otra calle']);
        $movement = Movimiento::create(['cliente_id' => $client->pk_cliente, 'asignado_a_tipo' => 'cliente', 'concepto' => 'gasto_cliente', 'fecha' => '2026-11-12', 'importe' => 100, 'forma_pago' => 'efectivo', 'comprobante' => 'movimientos/a.pdf', 'comprobante_nombre_original' => 'Factura propia.pdf']);
        Movimiento::create(['cliente_id' => $other->pk_cliente, 'asignado_a_tipo' => 'cliente', 'concepto' => 'gasto_cliente', 'fecha' => '2026-11-12', 'importe' => 100, 'forma_pago' => 'efectivo', 'comprobante' => 'movimientos/b.pdf', 'comprobante_nombre_original' => 'Factura ajena.pdf']);
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('clientes.show', $client))->assertOk()->assertSee('Documentos y reportes')->assertSee('Factura propia.pdf')->assertDontSee('Factura ajena.pdf')->assertSee(route('movimientos.comprobante', $movement));
        $this->actingAs($user)->get(route('movimientos.index'))->assertOk()->assertSee('Mes correspondiente')->assertSee('Noviembre 2026');
    }
}
