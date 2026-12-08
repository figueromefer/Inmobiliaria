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

    public function test_missing_creation_requires_explicit_commit_and_only_creates_scoped_contract(): void
    {
        $person = ['full_name' => '  María Valdés  ', 'nationality' => 'Mexicana', 'address' => 'Domicilio original', 'phone' => '4431282208', 'email' => 'fervalm@example.test', 'rfc' => 'VAMF94111996A'];
        $first = $this->contract($person);
        $second = $this->contract(['full_name' => 'Otra Persona', 'email' => 'otra@example.test']);
        $before = DB::table('contratos')->where('id', $first->id)->first();
        $this->artisan('contratos:reconciliar-inquilinos', ['--dry-run' => true])->expectsOutputToContain('CREAR INQUILINO Y VINCULAR')->assertExitCode(0);
        $this->assertDatabaseCount('inquilinos', 0);
        $this->artisan('contratos:reconciliar-inquilinos', ['--create-missing' => true])->assertExitCode(1);
        $this->artisan('contratos:reconciliar-inquilinos', ['--dry-run' => true, '--create-missing' => true])->assertExitCode(1);
        $this->artisan('contratos:reconciliar-inquilinos', ['--commit' => true])->assertExitCode(0);
        $this->assertDatabaseCount('inquilinos', 0);
        $this->artisan('contratos:reconciliar-inquilinos', ['--commit' => true, '--create-missing' => true, '--contract' => $first->id])->assertExitCode(0);
        $tenant = Inquilino::sole();
        $this->assertSame('  María Valdés  ', $tenant->nombre);
        $this->assertSame('Mexicana', $tenant->nacionalidad);
        $this->assertSame('Domicilio original', $tenant->domicilio);
        $this->assertSame('4431282208', $tenant->telefono);
        $this->assertSame('fervalm@example.test', $tenant->correo);
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('inquilinos', 'rfc'));
        $after = DB::table('contratos')->where('id', $first->id)->first();
        $before->inquilino_id = $tenant->id;
        $this->assertEquals($before, $after);
        $this->assertNull($second->fresh()->inquilino_id);
        $audit = ActivityLog::where('action', 'contract_tenant_created_and_reconciled')->sole();
        $this->assertNull($audit->user_id);
        $this->assertSame(Contrato::class, $audit->model_type);
        $this->assertSame($first->id, $audit->model_id);
        $this->assertSame(['inquilino_id' => null], $audit->old_values);
        $this->assertSame(['inquilino_id' => $tenant->id, 'tenant_created' => true, 'source' => 'contract_snapshot', 'execution' => 'administrative_command', 'contract_draft_id' => $first->draftVersion->contract_draft_id, 'contract_draft_version_id' => $first->contract_draft_version_id, 'contract_document_version_id' => null], $audit->new_values);
        $this->artisan('contratos:reconciliar-inquilinos', ['--commit' => true, '--create-missing' => true, '--contract' => $first->id])->assertExitCode(0);
        $this->assertDatabaseCount('inquilinos', 1);
        $this->assertSame(1, ActivityLog::where('action', 'contract_tenant_created_and_reconciled')->count());
    }

    public function test_missing_creation_requires_name_valid_contact_and_unambiguous_absence(): void
    {
        $nameOnly = $this->contract(['full_name' => 'Solo Nombre']);
        $invalid = $this->contract(['full_name' => 'Email invalido', 'email' => 'no-es-correo', 'phone' => '123']);
        $withoutName = $this->contract(['email' => 'valid@example.test']);
        $ambiguous = $this->contract(['full_name' => 'Ana Gomez', 'email' => 'ana@example.test']);
        Inquilino::create(['nombre' => 'Ana Gomez']);
        $justice = $this->contract(['full_name' => 'Otra Persona', 'email' => 'other@example.test']);
        DB::table('contratos')->where('id', $justice->id)->update(['origen' => 'justicia_alternativa']);
        $this->artisan('contratos:reconciliar-inquilinos', ['--commit' => true, '--create-missing' => true])->assertExitCode(0);
        foreach ([$nameOnly, $invalid, $withoutName, $ambiguous, $justice] as $contract) $this->assertNull($contract->fresh()->inquilino_id);
        $this->assertDatabaseCount('inquilinos', 1);
        $this->assertSame(0, ActivityLog::where('action', 'contract_tenant_created_and_reconciled')->count());
    }

    public function test_candidate_or_snapshot_change_after_proposal_prevents_creation(): void
    {
        $service = app(ContractTenantReconciliationService::class);
        $contract = $this->contract(['full_name' => 'Maria Perez', 'email' => 'maria@example.test']);
        $proposal = $service->proposal($contract);
        $this->assertTrue($service->canCreateMissing($proposal));
        Inquilino::create(['nombre' => 'Maria Perez']);
        $this->assertSame('changed', $service->createMissing($proposal));
        $this->assertNull($contract->fresh()->inquilino_id);
        $this->assertDatabaseCount('inquilinos', 1);
        $other = $this->contract(['full_name' => 'Persona nueva', 'email' => 'nueva@example.test']);
        $proposal = $service->proposal($other);
        DB::table('contratos')->where('id', $other->id)->update(['contract_draft_version_id' => null]);
        $this->assertSame('changed', $service->createMissing($proposal));
        $this->assertNull($other->fresh()->inquilino_id);
        $this->assertSame(0, ActivityLog::where('action', 'contract_tenant_created_and_reconciled')->count());
    }

    public function test_contract_update_failure_rolls_back_tenant_and_audit(): void
    {
        $contract = $this->contract(['full_name' => 'Prueba Rollback', 'email' => 'rollback@example.test']);
        DB::unprepared("CREATE TRIGGER fail_tenant_link BEFORE UPDATE OF inquilino_id ON contratos BEGIN SELECT RAISE(ABORT, 'fallo simulado'); END");
        $this->artisan('contratos:reconciliar-inquilinos', ['--commit' => true, '--create-missing' => true, '--contract' => $contract->id])->assertExitCode(1);
        $this->assertDatabaseCount('inquilinos', 0);
        $this->assertNull($contract->fresh()->inquilino_id);
        $this->assertSame(0, ActivityLog::where('action', 'contract_tenant_created_and_reconciled')->count());
    }

    public function test_create_mode_reports_new_existing_candidates_for_review_without_auto_linking(): void
    {
        $contract = $this->contract(['full_name' => 'Nombre Cambiante', 'email' => 'cambio@example.test']);
        $this->artisan('contratos:reconciliar-inquilinos', ['--dry-run' => true])->expectsOutputToContain('CREAR INQUILINO Y VINCULAR')->assertExitCode(0);
        Inquilino::create(['nombre' => 'Nombre Cambiante', 'correo' => 'cambio@example.test']);
        $this->artisan('contratos:reconciliar-inquilinos', ['--commit' => true, '--create-missing' => true, '--contract' => $contract->id])->expectsOutputToContain('CAMBIÓ / REVISAR')->assertExitCode(0);
        $this->assertNull($contract->fresh()->inquilino_id);
        $this->assertDatabaseCount('inquilinos', 1);
        $this->assertSame(0, ActivityLog::whereIn('action', ['contract_tenant_reconciled', 'contract_tenant_created_and_reconciled'])->count());
    }

    public function test_audit_failure_rolls_back_creation_and_contract_link(): void
    {
        $contract = $this->contract(['legal_name' => 'Empresa Prueba SA', 'phone' => '+52 3312345678']);
        DB::unprepared("CREATE TRIGGER fail_tenant_audit BEFORE INSERT ON activity_logs WHEN NEW.action = 'contract_tenant_created_and_reconciled' BEGIN SELECT RAISE(ABORT, 'fallo auditoría'); END");
        $this->artisan('contratos:reconciliar-inquilinos', ['--commit' => true, '--create-missing' => true, '--contract' => $contract->id])->assertExitCode(1);
        $this->assertNull($contract->fresh()->inquilino_id);
        $this->assertDatabaseCount('inquilinos', 0);
    }

    public function test_legal_name_and_valid_phone_are_sufficient(): void
    {
        $contract = $this->contract(['legal_name' => 'Empresa Prueba SA', 'phone' => '+52 3312345678']);
        $this->artisan('contratos:reconciliar-inquilinos', ['--commit' => true, '--create-missing' => true, '--contract' => $contract->id])->assertExitCode(0);
        $this->assertSame('Empresa Prueba SA', $contract->fresh()->inquilino->nombre);
        $this->assertSame('+52 3312345678', $contract->fresh()->inquilino->telefono);
        $this->assertNull($contract->fresh()->inquilino->correo);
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
