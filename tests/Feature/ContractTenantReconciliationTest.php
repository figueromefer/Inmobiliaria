<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Cliente;
use App\Models\ContractDraft;
use App\Models\ContractDraftVersion;
use App\Models\Contrato;
use App\Models\Inquilino;
use App\Models\Propiedad;
use App\Services\ContractTenantReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ContractTenantReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_matching_requires_unique_strong_evidence_and_normalizes_without_guessing(): void
    {
        $service = app(ContractTenantReconciliationService::class);
        $a = Inquilino::create(['nombre' => ' José   Pérez ', 'correo' => 'JOSE@example.test', 'telefono' => '+52 3312345678']);
        $this->assertSame('high', $service->match(['full_name' => 'jose perez', 'email' => ' jose@example.test '], collect([$a]))['confidence']);
        $this->assertSame('high', $service->match(['full_name' => 'JOSE PEREZ', 'phone' => '3312345678'], collect([$a]))['confidence']);
        $this->assertSame('medium', $service->match(['full_name' => 'Jose Perez'], collect([$a]))['confidence']);
        $this->assertSame('medium', $service->match(['full_name' => 'Jose Peres'], collect([$a]))['confidence']);
        $this->assertSame('none', $service->match(['full_name' => 'Otra persona'], collect([$a]))['confidence']);
        $this->assertSame('insufficient', $service->match([], collect([$a]))['confidence']);
        $b = Inquilino::create(['nombre' => 'JOSE PEREZ', 'correo' => 'other@example.test']);
        $this->assertSame('medium', $service->match(['full_name' => 'Jose Perez'], collect([$a, $b]))['confidence']);
        $this->assertSame('medium', $service->match(['full_name' => 'Jose Perez', 'email' => 'jose@example.test'], collect([$a, $b]))['confidence']);
        $b->update(['nombre' => 'Otra persona', 'correo' => 'jose@example.test']);
        $this->assertSame('medium', $service->match(['full_name' => 'Jose Perez', 'email' => 'jose@example.test'], collect([$a, $b]))['confidence']);
        $this->assertNotSame('high', $service->match(['full_name' => 'Jose Perez', 'phone' => '3312345678 ext 123'], collect([$a]))['confidence']);
        $rfcTenant = new Inquilino(['nombre' => 'Entidad']); $rfcTenant->id = 777; $rfcTenant->rfc = 'ABC010101ABC';
        $this->assertSame('high', $service->match(['rfc' => ' abc 010101abc '], collect([$rfcTenant]))['confidence']);
    }

    public function test_dry_run_and_commit_are_safe_audited_scoped_and_idempotent(): void
    {
        $tenant = Inquilino::create(['nombre' => 'Persona exacta', 'correo' => 'same@example.test']);
        $high = $this->contract(['full_name' => 'Persona exacta', 'email' => 'same@example.test']);
        $second = $this->contract(['full_name' => 'Persona exacta', 'email' => 'same@example.test']);
        $medium = $this->contract(['full_name' => 'Persona exacta']);
        $noSnapshot = $this->contract(null);
        $already = $this->contract(['full_name' => 'Persona exacta', 'email' => 'same@example.test']);
        DB::table('contratos')->where('id', $already->id)->update(['inquilino_id' => $tenant->id]);
        $before = DB::table('contratos')->where('id', $high->id)->first();
        $this->artisan('contratos:reconciliar-inquilinos')->assertExitCode(0)->expectsOutputToContain('MODO DRY-RUN')->expectsOutputToContain('Sin datos suficientes: 1');
        $this->assertNull($high->fresh()->inquilino_id);
        $this->assertSame(0, ActivityLog::where('action', 'contract_tenant_reconciled')->count());
        $this->artisan('contratos:reconciliar-inquilinos', ['--commit' => true, '--confidence' => 'high', '--contract' => $high->id])->assertExitCode(0);
        $after = DB::table('contratos')->where('id', $high->id)->first();
        $this->assertSame($tenant->id, $after->inquilino_id);
        $before->inquilino_id = $tenant->id;
        $this->assertEquals($before, $after);
        $this->assertNull($second->fresh()->inquilino_id);
        $this->assertNull($medium->fresh()->inquilino_id);
        $this->assertNull($noSnapshot->fresh()->inquilino_id);
        $log = ActivityLog::where('action', 'contract_tenant_reconciled')->sole();
        $this->assertSame('contract_tenant_reconciled', $log->action);
        $this->assertNull($log->user_id);
        $this->assertSame(['inquilino_id' => null], $log->old_values);
        $this->assertSame($tenant->id, $log->new_values['inquilino_id']);
        $this->assertSame('administrative_command', $log->new_values['execution']);
        $this->artisan('contratos:reconciliar-inquilinos', ['--commit' => true])->assertExitCode(0);
        $this->assertSame($tenant->id, $second->fresh()->inquilino_id);
        $this->assertNull($medium->fresh()->inquilino_id);
        $this->assertNull($noSnapshot->fresh()->inquilino_id);
        $this->artisan('contratos:reconciliar-inquilinos', ['--commit' => true])->assertExitCode(0);
        $this->assertSame(2, ActivityLog::where('action', 'contract_tenant_reconciled')->count());
    }

    public function test_stale_proposals_do_not_overwrite_changed_contract_or_new_ambiguity(): void
    {
        $tenant = Inquilino::create(['nombre' => 'Maria Ruiz', 'correo' => 'maria@example.test']);
        $other = Inquilino::create(['nombre' => 'Otro']);
        $contract = $this->contract(['full_name' => 'Maria Ruiz', 'email' => 'maria@example.test']);
        $service = app(ContractTenantReconciliationService::class);
        $proposal = $service->proposal($contract);
        DB::table('contratos')->where('id', $contract->id)->update(['inquilino_id' => $other->id]);
        $this->assertSame('changed', $service->apply($proposal));
        $this->assertSame($other->id, $contract->fresh()->inquilino_id);
        DB::table('contratos')->where('id', $contract->id)->update(['inquilino_id' => null]);
        $proposal = $service->proposal($contract->fresh());
        Inquilino::create(['nombre' => 'Nombre distinto', 'correo' => 'maria@example.test']);
        $this->assertSame('changed', $service->apply($proposal));
        $this->assertNull($contract->fresh()->inquilino_id);
        $this->assertSame(0, ActivityLog::where('action', 'contract_tenant_reconciled')->count());
    }

    public function test_snapshot_version_change_and_out_of_scope_contracts_are_never_repaired(): void
    {
        $tenant = Inquilino::create(['nombre' => 'Persona', 'correo' => 'persona@example.test']);
        $first = $this->contract(['full_name' => 'Persona', 'email' => 'persona@example.test']);
        $second = $this->contract(['full_name' => 'Persona', 'email' => 'persona@example.test']);
        $service = app(ContractTenantReconciliationService::class);
        $proposal = $service->proposal($first);
        DB::table('contratos')->where('id', $first->id)->update(['contract_draft_version_id' => null]);
        $this->assertSame('changed', $service->apply($proposal));
        $this->assertNull($first->fresh()->inquilino_id);
        DB::table('contratos')->where('id', $second->id)->update(['origen' => 'justicia_alternativa']);
        $this->artisan('contratos:reconciliar-inquilinos', ['--commit' => true])->assertExitCode(0);
        $this->assertNull($first->fresh()->inquilino_id);
        $this->assertNull($second->fresh()->inquilino_id);
        $this->assertSame(0, ActivityLog::where('action', 'contract_tenant_reconciled')->count());
        $this->artisan('contratos:reconciliar-inquilinos', ['--commit' => true, '--dry-run' => true])->assertExitCode(1);
    }

    private function contract(?array $person): Contrato
    {
        $client = Cliente::create(['nombre' => 'Cliente', 'rfc' => 'XAXX010101000', 'domicilio' => 'Calle']);
        $property = Propiedad::create(['fk_cliente' => $client->pk_cliente, 'alias' => 'Propiedad '.$client->pk_cliente]);
        $contract = Contrato::create(['fk_cliente' => $client->pk_cliente, 'fk_propiedad' => $property->pk_propiedad, 'fecha' => now(), 'origen' => 'privado']);
        if ($person !== null) {
            $draft = ContractDraft::create(['source' => 'internal', 'status' => ContractDraft::STATUS_PUBLISHED, 'contrato_id' => $contract->id]);
            $payload = ['lessee' => ['person' => $person]];
            $version = ContractDraftVersion::create(['contract_draft_id' => $draft->id, 'draft_version' => 1, 'schema_version' => '1', 'canonical_payload' => $payload, 'payload_hash' => hash('sha256', json_encode($payload))]);
            $contract->forceFill(['contract_draft_version_id' => $version->id])->save();
        }
        return $contract->fresh();
    }
}
