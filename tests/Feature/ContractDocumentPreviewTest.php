<?php

namespace Tests\Feature;

use App\Contracts\GoogleContractDocumentClient;
use App\Models\ContractDocumentVersion;
use App\Models\Cliente;
use App\Models\Contrato;
use App\Models\Propiedad;
use App\Models\User;
use App\Services\ContractDraftPayload;
use App\Services\ContractDraftVersioningService;
use App\Services\PropertyOperationalStatusService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ContractDocumentPreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_authorized_user_can_preview_and_prepare_a_ready_document_request_without_google_io(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_AGENT]);
        $draft = $this->draft($actor);

        $this->actingAs($actor)
            ->get(route('contratos.borradores.document-preview', $draft))
            ->assertOk()
            ->assertSee('Revisar documento del contrato')
            ->assertSee('El contrato está listo para generarse.')
            ->assertDontSee('lease_without_guarantor')
            ->assertSee('document-generate-button')
            ->assertSee('Generar documento');

        $intent = ['expected_draft_version_id' => $draft->current_version_id, 'idempotency_key' => '15f0a3ca-20d7-4e79-a82c-9e2f667c69d3'];
        $this->actingAs($actor)
            ->post(route('contratos.borradores.document-preview.request', $draft), $intent)
            ->assertRedirect(route('contratos.borradores.document-preview', $draft));

        $this->actingAs($actor)->post(route('contratos.borradores.document-preview.request', $draft), $intent)->assertRedirect();

        $this->assertDatabaseHas('contract_document_versions', [
            'contract_draft_version_id' => $draft->current_version_id,
            'document_version' => 1,
            'template_key' => 'lease_without_guarantor',
            'status' => ContractDocumentVersion::STATUS_NOT_REQUESTED,
            'created_by' => $actor->id,
        ]);
        $this->assertDatabaseCount('contract_document_versions', 1);
    }

    public function test_viewer_and_guest_cannot_preview_or_prepare_document_request(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_AGENT]);
        $draft = $this->draft($actor);
        $this->get(route('contratos.borradores.document-preview', $draft))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]))
            ->post(route('contratos.borradores.document-preview.request', $draft))
            ->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]))
            ->post(route('contratos.borradores.document-preview.generate', $draft), ['expected_draft_version_id' => $draft->current_version_id, 'idempotency_key' => '571b3ace-71b5-4b60-ae2e-2c6e3c9fe392'])
            ->assertForbidden();
    }

    public function test_incomplete_draft_cannot_prepare_document_request(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_AGENT]);
        $draft = app(ContractDraftVersioningService::class)->createDraft(
            app(ContractDraftPayload::class)->empty(),
            ['source' => 'laravel', 'status' => 'draft', 'created_by' => $actor->id],
            null,
            ContractDraftPayload::SCHEMA_VERSION,
            'created',
            $actor->id,
        );

        $this->actingAs($actor)
            ->post(route('contratos.borradores.document-preview.request', $draft), ['expected_draft_version_id' => $draft->current_version_id, 'idempotency_key' => 'd8bbfb70-f5ae-42e8-a1b8-9f8e20d1a9ea'])
            ->assertSessionHasErrors('document');
        $this->assertDatabaseCount('contract_document_versions', 0);
    }

    public function test_blocked_preview_lists_human_missing_fields_and_links_to_capture_without_internal_operations(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_AGENT]);
        $draft = app(ContractDraftVersioningService::class)->createDraft(
            app(ContractDraftPayload::class)->empty(),
            ['source' => 'laravel', 'status' => 'draft', 'created_by' => $actor->id],
            null,
            ContractDraftPayload::SCHEMA_VERSION,
            'created',
            $actor->id,
        );

        $this->actingAs($actor)->get(route('contratos.borradores.document-preview', $draft))
            ->assertOk()
            ->assertSee('El contrato todavía no está listo para generarse.')
            ->assertSee('Completa los siguientes datos:')
            ->assertSee('domicilio del inmueble')
            ->assertSee('Continuar captura')
            ->assertSee(route('contratos.borradores.wizard.show', [$draft, 'generales']), false)
            ->assertDontSee('remove_table')
            ->assertDontSee('replace_marker')
            ->assertDontSee('Operaciones documentales previstas');
    }

    public function test_review_preview_explains_the_next_human_action(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_AGENT]);
        $draft = $this->draft($actor);
        $payload = $draft->currentVersion->canonical_payload;
        $payload['leased_property']['property_use_codes'] = ['other'];
        app(ContractDraftVersioningService::class)->appendVersion($draft, $payload, null, ContractDraftPayload::SCHEMA_VERSION, 'saved', $actor->id);

        $this->actingAs($actor)->get(route('contratos.borradores.document-preview', $draft))
            ->assertOk()
            ->assertSee('El contrato requiere revisión antes de generarse.')
            ->assertSee('Revisa la información indicada y confirma el criterio correspondiente antes de continuar.')
            ->assertSee('Continuar captura')
            ->assertSee(route('contratos.borradores.wizard.show', [$draft, 'uso']), false)
            ->assertDontSee('replace_marker');
    }

    public function test_blocked_or_review_document_cannot_call_google_generation(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_AGENT]);
        $draft = app(ContractDraftVersioningService::class)->createDraft(
            app(ContractDraftPayload::class)->empty(),
            ['source' => 'laravel', 'status' => 'draft', 'created_by' => $actor->id],
            null,
            ContractDraftPayload::SCHEMA_VERSION,
            'created',
            $actor->id,
        );
        $google = new FakeGoogleContractDocumentClient();
        $this->app->instance(GoogleContractDocumentClient::class, $google);

        $this->actingAs($actor)->post(route('contratos.borradores.document-preview.generate', $draft), ['expected_draft_version_id' => $draft->current_version_id, 'idempotency_key' => 'd8bbfb70-f5ae-42e8-a1b8-9f8e20d1a9ea'])
            ->assertSessionHasErrors('document');
        $this->assertSame([], $google->copiedTemplateIds);
        $this->assertDatabaseCount('contract_document_versions', 0);
    }

    public function test_stale_preview_cannot_prepare_a_document_for_a_newer_snapshot(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_AGENT]);
        $draft = $this->draft($actor);
        $previewed = $draft->current_version_id;
        app(ContractDraftVersioningService::class)->appendVersion($draft, $draft->currentVersion->canonical_payload, null, ContractDraftPayload::SCHEMA_VERSION, 'saved', $actor->id);

        $this->actingAs($actor)->post(route('contratos.borradores.document-preview.request', $draft), ['expected_draft_version_id' => $previewed, 'idempotency_key' => '28aeef31-2b09-470c-9ba5-9cd2324e8b45'])->assertStatus(409);
        $this->assertDatabaseCount('contract_document_versions', 0);
    }

    public function test_stale_preview_cannot_generate_or_call_google(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_AGENT]);
        $draft = $this->draft($actor);
        $previewed = $draft->current_version_id;
        app(ContractDraftVersioningService::class)->appendVersion($draft, $draft->currentVersion->canonical_payload, null, ContractDraftPayload::SCHEMA_VERSION, 'saved', $actor->id);
        $google = new FakeGoogleContractDocumentClient();
        $this->app->instance(GoogleContractDocumentClient::class, $google);

        $this->actingAs($actor)->post(route('contratos.borradores.document-preview.generate', $draft), ['expected_draft_version_id' => $previewed, 'idempotency_key' => '35fb34b8-1afc-46f2-84cc-d8da7f5c052e'])->assertStatus(409);
        $this->assertSame([], $google->copiedTemplateIds);
        $this->assertDatabaseCount('contract_document_versions', 0);
    }

    public function test_ready_preview_generates_only_a_copy_and_reuses_the_same_document_for_an_idempotent_submit(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_AGENT]);
        $draft = $this->draft($actor);
        $google = new FakeGoogleContractDocumentClient();
        $this->app->instance(GoogleContractDocumentClient::class, $google);
        config([
            'services.google_contracts.templates.lease_without_guarantor' => 'template-without-guarantor',
            'services.google_contracts.destination_folder_id' => 'sandbox-folder',
        ]);
        $intent = ['expected_draft_version_id' => $draft->current_version_id, 'idempotency_key' => '1df6cc8c-5ac4-4c1f-8e50-bbf312198b5d'];

        $this->actingAs($actor)->post(route('contratos.borradores.document-preview.generate', $draft), $intent)->assertRedirect();
        $this->actingAs($actor)->post(route('contratos.borradores.document-preview.generate', $draft), $intent)->assertRedirect();

        $this->assertDatabaseCount('contract_document_versions', 1);
        $this->assertDatabaseHas('contract_document_versions', [
            'status' => ContractDocumentVersion::STATUS_GENERATED,
            'drive_folder_id' => 'folder-1',
            'drive_file_id' => 'copy-1',
            'attempts' => 1,
        ]);
        $this->assertSame(['template-without-guarantor'], $google->copiedTemplateIds);
        $this->assertSame(['copy-1'], $google->operationDocumentIds);
        $this->assertNotContains('template-without-guarantor', $google->operationDocumentIds);
    }

    public function test_failed_generation_retries_the_same_document_and_reuses_the_partial_copy(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_AGENT]);
        $draft = $this->draft($actor);
        $google = new FakeGoogleContractDocumentClient([['{{clausula_deposito}}'], []]);
        $this->app->instance(GoogleContractDocumentClient::class, $google);
        config([
            'services.google_contracts.templates.lease_without_guarantor' => 'template-without-guarantor',
            'services.google_contracts.destination_folder_id' => 'sandbox-folder',
        ]);
        $intent = ['expected_draft_version_id' => $draft->current_version_id, 'idempotency_key' => '577191c4-3c33-4d82-8229-1232de4f6da8'];

        $this->actingAs($actor)->post(route('contratos.borradores.document-preview.generate', $draft), $intent)->assertRedirect();
        $documentVersion = ContractDocumentVersion::firstOrFail();
        $this->assertSame(ContractDocumentVersion::STATUS_FAILED, $documentVersion->status);
        $this->assertSame('copy-1', $documentVersion->drive_file_id);

        $this->actingAs($actor)->post(route('contratos.borradores.document-preview.retry', [$draft, $documentVersion]))->assertRedirect();
        $this->assertSame(ContractDocumentVersion::STATUS_GENERATED, $documentVersion->fresh()->status);
        $this->assertSame(2, $documentVersion->fresh()->attempts);
        $this->assertSame(['template-without-guarantor'], $google->copiedTemplateIds);
        $this->assertSame(1, $google->folderCalls);
    }

    public function test_bank_table_header_is_not_treated_as_an_unresolved_marker_when_transfer_is_preserved(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_AGENT]);
        $draft = $this->draft($actor);
        $payload = $draft->currentVersion->canonical_payload;
        $payload['payment'] = [
            'method' => 'bank_transfer',
            'bank_name' => 'Banco de Prueba',
            'beneficiary' => 'Beneficiario de Prueba',
            'clabe' => '012345678901234567',
        ];
        $version = app(ContractDraftVersioningService::class)->appendVersion(
            $draft,
            $payload,
            null,
            ContractDraftPayload::SCHEMA_VERSION,
            'saved',
            $actor->id,
        );
        $google = new FakeGoogleContractDocumentClient();
        $this->app->instance(GoogleContractDocumentClient::class, $google);
        config([
            'services.google_contracts.templates.lease_without_guarantor' => 'template-without-guarantor',
            'services.google_contracts.destination_folder_id' => 'sandbox-folder',
        ]);

        $this->actingAs($actor)->post(route('contratos.borradores.document-preview.generate', $draft), [
            'expected_draft_version_id' => $version->id,
            'idempotency_key' => '036f832e-0221-4a86-9c17-1db123f5ef59',
        ])->assertRedirect();

        $this->assertDatabaseHas('contract_document_versions', [
            'status' => ContractDocumentVersion::STATUS_GENERATED,
        ]);
        $this->assertNotContains('INSTITUCIÓN BANCARIA', $google->lastRemainingMarkers);
    }

    public function test_preview_generation_route_publishes_a_revision_and_moves_the_definitive_contract_property(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_AGENT]);
        $cliente = Cliente::create(['nombre' => 'Cliente revisión', 'rfc' => 'XAXX010101000', 'domicilio' => 'Domicilio']);
        $propertyA = Propiedad::create(['fk_cliente' => $cliente->pk_cliente, 'alias' => 'Propiedad A', 'domicilio' => 'Anterior']);
        $propertyB = Propiedad::create(['fk_cliente' => $cliente->pk_cliente, 'alias' => 'Propiedad B', 'domicilio' => 'Nueva']);
        $contract = Contrato::create([
            'fk_cliente' => $cliente->pk_cliente,
            'fk_propiedad' => $propertyA->pk_propiedad,
            'fecha' => '2026-01-01',
            'fecha_inicio' => '2026-01-01',
            'fecha_fin' => '2027-01-01',
            'dias_pago' => 10,
            'origen' => 'privado',
        ]);
        $revision = $this->draft($actor);
        $revision->update([
            'purpose' => 'revision',
            'editing_contract_id' => $contract->id,
            'cliente_id' => $cliente->pk_cliente,
            'propiedad_id' => $propertyA->pk_propiedad,
        ]);

        // Link B through the same reconciliation endpoint exposed by the UI.
        $this->actingAs($actor)->post(route('contratos.borradores.reconciliation.link', [$revision, 'propiedad']), [
            'entity_id' => $propertyB->pk_propiedad,
        ])->assertRedirect(route('contratos.borradores.show', $revision));
        $revision->refresh();

        $this->assertSame($propertyB->pk_propiedad, $revision->propiedad_id);
        $this->assertSame($propertyA->pk_propiedad, $contract->fresh()->fk_propiedad);
        $this->assertFalse($propertyB->contratos()->whereKey($contract->id)->exists());
        $this->assertSame('desocupada', app(PropertyOperationalStatusService::class)->for($propertyB, Carbon::parse('2026-10-19'))['key']);

        $this->actingAs($actor)->get(route('contratos.borradores.show', $revision))
            ->assertOk()
            ->assertSee('Revisar y publicar cambios')
            ->assertSee('Los cambios se aplican al contrato definitivo al publicar.')
            ->assertDontSee('no hay generación ni publicación disponible');
        $this->actingAs($actor)->get(route('contratos.borradores.document-preview', $revision))
            ->assertOk()
            ->assertSee('La revisión está lista para publicarse.')
            ->assertSee('Generar y publicar cambios')
            ->assertSee('data-document-generation-overlay', false)
            ->assertSee('data-document-generation-form', false)
            ->assertSee('button.disabled = true', false);

        $google = new FakeGoogleContractDocumentClient();
        $this->app->instance(GoogleContractDocumentClient::class, $google);
        config([
            'services.google_contracts.templates.lease_without_guarantor' => 'template-without-guarantor',
            'services.google_contracts.destination_folder_id' => 'sandbox-folder',
        ]);
        $intent = ['expected_draft_version_id' => $revision->current_version_id, 'idempotency_key' => 'a99c4af2-8c12-4b71-90bf-861d4de35b4c'];
        $this->actingAs($actor)->post(route('contratos.borradores.document-preview.generate', $revision), $intent)
            ->assertRedirect(route('contratos.show', $contract));
        // A repeated HTTP submit is idempotent after publication.
        $this->actingAs($actor)->post(route('contratos.borradores.document-preview.generate', $revision), $intent)
            ->assertRedirect(route('contratos.show', $contract));

        $this->assertSame($propertyB->pk_propiedad, $contract->fresh()->fk_propiedad);
        $this->assertTrue($propertyB->contratos()->whereKey($contract->id)->exists());
        $this->assertFalse($propertyA->contratos()->whereKey($contract->id)->exists());
        $this->assertNotSame('desocupada', app(PropertyOperationalStatusService::class)->for($propertyB, Carbon::parse('2026-10-19'))['key']);
        $this->assertSame('published', $revision->fresh()->status);
        $this->assertDatabaseHas('contract_document_versions', ['contract_draft_version_id' => $revision->current_version_id, 'status' => ContractDocumentVersion::STATUS_GENERATED]);
        $this->assertDatabaseCount('contratos', 1);
        $this->assertSame(1, $google->folderCalls);
        $this->assertSame(1, count($google->copiedTemplateIds));

        $this->actingAs($actor)->get(route('contratos.show', $contract))
            ->assertOk()
            ->assertSee('Ver documento')
            ->assertSee('Abrir carpeta en Drive')
            ->assertSee('https://docs.google.com/document/d/copy-1/edit', false)
            ->assertSee('https://drive.google.com/drive/folders/folder-1', false);
    }

    private function draft(User $actor)
    {
        $payload = app(ContractDraftPayload::class)->empty();
        $payload['metadata']['contract_date'] = '2026-09-15';
        foreach (['lessor' => 'Arrendador', 'lessee' => 'Arrendatario'] as $party => $name) {
            $payload[$party]['person'] = ['person_type' => 'fisica', 'full_name' => $name, 'legal_name' => null, 'rfc' => 'XAXX010101000', 'nationality' => 'Mexicana', 'birth_place' => 'México', 'birth_date' => '1990-02-28', 'marital_status' => 'Soltero', 'occupation' => 'Comerciante', 'address' => 'Domicilio', 'identification_type' => 'INE', 'phone' => '5555555555', 'email' => 'anon@example.test', 'incorporation_deed' => null, 'contact_email_entered' => null, 'contact_phone_entered' => null];
        }
        $payload['leased_property']['address'] = 'Domicilio';
        $payload['leased_property']['property_use_codes'] = ['residential'];
        $payload['term']['start_date'] = '2026-01-01';
        $payload['term']['end_date'] = '2027-01-01';
        $payload['amounts']['monthly_rent'] = '10000';
        $payload['amounts']['total_rent'] = '120000';
        $payload['amounts']['security_deposit'] = '10000';
        $payload['term']['duration_label'] = '12 meses';
        $payload['term']['rent_due_rule']['raw_text'] = '05 a 10';

        return app(ContractDraftVersioningService::class)->createDraft(
            $payload,
            ['source' => 'laravel', 'status' => 'draft', 'created_by' => $actor->id],
            null,
            ContractDraftPayload::SCHEMA_VERSION,
            'created',
            $actor->id,
        );
    }
}

class FakeGoogleContractDocumentClient implements GoogleContractDocumentClient
{
    /** @var list<string> */
    public array $copiedTemplateIds = [];
    /** @var list<string> */
    public array $operationDocumentIds = [];
    public int $folderCalls = 0;
    /** @var list<string> */
    public array $lastRemainingMarkers = [];
    /** @var list<list<string>> */
    private array $remainingResponses;

    /** @param list<list<string>> $remainingResponses */
    public function __construct(array $remainingResponses = [[]])
    {
        $this->remainingResponses = $remainingResponses;
    }

    public function createFolder(string $parentFolderId, string $name): array
    {
        $this->folderCalls++;
        return ['id' => 'folder-1', 'url' => 'https://drive.google.com/drive/folders/folder-1'];
    }

    public function copyTemplate(string $templateId, string $name, string $folderId): array
    {
        $this->copiedTemplateIds[] = $templateId;
        return ['id' => 'copy-1', 'url' => 'https://docs.google.com/document/d/copy-1/edit'];
    }

    public function applyOperations(string $documentId, array $operations): void
    {
        $this->operationDocumentIds[] = $documentId;
    }

    public function remainingMarkers(string $documentId, array $markers): array
    {
        $this->lastRemainingMarkers = $markers;
        return array_shift($this->remainingResponses) ?? [];
    }
}
