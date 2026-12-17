<?php

namespace Tests\Feature;

use App\Http\Controllers\ContratoPendienteController;
use App\Models\Cliente;
use App\Models\ContratoPendiente;
use App\Models\Propiedad;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class JusticiaAlternativaClientSuggestionTest extends TestCase
{
    use RefreshDatabase;

    public function test_conflicting_email_and_name_require_manual_selection_and_show_property_id(): void
    {
        $owner = Cliente::create(['nombre' => 'ADRIANA SAINZ ALBAÑEZ', 'rfc' => '', 'domicilio' => '', 'correo' => '-']);
        Cliente::create(['nombre' => 'JOSE GONZALEZ', 'rfc' => '', 'domicilio' => '', 'correo' => 'admin@dorantesaranda.com']);
        $property = Propiedad::create(['fk_cliente' => $owner->pk_cliente, 'alias' => 'RDC 1-38', 'domicilio' => 'Circuito Real San José']);
        $method = new \ReflectionMethod(ContratoPendienteController::class, 'suggestCliente');
        $suggestion = $method->invoke(app(ContratoPendienteController::class), ['nombre_solicitante' => 'ADRIANA SAINZ ALBAÑEZ', 'correo_solicitante' => 'ADMIN@DORANTESARANDA.COM']);
        $this->assertNull($suggestion['model']);
        $this->assertStringContainsString('revisión manual', $suggestion['reason']);
        $pending = ContratoPendiente::create(['origen' => 'privado', 'estado' => 'pendiente_match', 'mapped_payload' => ['nombre_solicitante' => 'ADRIANA SAINZ ALBAÑEZ', 'correo_solicitante' => 'admin@dorantesaranda.com']]);
        $this->actingAs(User::factory()->create(['role' => User::ROLE_AGENT]))->get(route('contratos.pendientes.show', $pending))
            ->assertOk()->assertSee('revisión manual')->assertSee('ID '.$property->pk_propiedad.' — RDC 1-38 — Circuito Real San José');
    }
}
