<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Movimiento;
use App\Models\User;
use App\Support\LocalListReturn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class MovimientoReturnBasePathTest extends TestCase
{
    use RefreshDatabase;

    public function test_filtered_edit_and_cancel_keep_the_application_base_path_and_reject_other_destinations(): void
    {
        config(['app.url' => 'https://dorantesaranda.com/inmo/public']);
        URL::forceRootUrl(config('app.url'));
        URL::forceScheme('https');
        try {
            $base = 'https://dorantesaranda.com/inmo/public/movimientos';
            $return = '/inmo/public/movimientos?q=cliente&page=3&concepto=renta';
            $user = User::factory()->create(['role' => 'admin']);
            $client = Cliente::create(['nombre' => 'Cliente prueba', 'rfc' => 'XAXX010101000', 'domicilio' => 'Calle']);
            $movement = Movimiento::create(['cliente_id' => $client->pk_cliente, 'asignado_a_tipo' => 'cliente', 'concepto' => 'gasto_cliente', 'fecha' => '2026-11-01', 'importe' => 100, 'forma_pago' => 'efectivo']);
            $expected = $base.'?q=cliente&page=3&concepto=renta#movimiento-'.$movement->id;
            $this->assertSame($expected, LocalListReturn::url($return, 'movimientos.index', 'movimiento-'.$movement->id));
            $this->assertSame($base.'?page=3#seccion', LocalListReturn::url('/inmo/public/movimientos?page=3#seccion', 'movimientos.index'));
            foreach (['https://evil.test/inmo/public/movimientos', '//evil.test/inmo/public/movimientos', '/inmo/public/clientes', '/movimientos'] as $invalid) {
                $this->assertSame($base, LocalListReturn::url($invalid, 'movimientos.index', 'movimiento-'.$movement->id));
            }
            $this->withServerVariables(['SCRIPT_NAME' => '/inmo/public/index.php', 'SCRIPT_FILENAME' => '/inmo/public/index.php']);
            $this->actingAs($user)->get(route('movimientos.edit', ['movimiento' => $movement, 'return_url' => $return]))->assertOk()->assertSee('href="'.e($expected).'"', false);
            $this->actingAs($user)->put(route('movimientos.update', $movement), ['cliente_id' => $client->pk_cliente, 'asignado_a_tipo' => 'cliente', 'concepto' => 'gasto_cliente', 'fecha' => '2026-11-01', 'importe' => 100, 'forma_pago' => 'efectivo', 'return_url' => $return])->assertRedirect($expected);
        } finally {
            URL::forceRootUrl(null);
            URL::forceScheme(null);
        }
    }
}
