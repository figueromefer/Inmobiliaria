<?php

namespace App\Services;

use App\Exceptions\ContractDraftVersionConflictException;
use App\Exceptions\ContractFinalizationException;
use App\Exceptions\DocumentChangedAfterReviewException;
use App\Models\ContractDocumentVersion;
use App\Models\ContractDraft;
use App\Models\ContractDraftVersion;
use App\Models\Contrato;
use Illuminate\Support\Facades\DB;

class ContractFinalizationService
{
    public function __construct(
        private readonly ContractDocumentPayloadBuilder $documents,
        private readonly ContractPublicationMapper $mapper,
        private readonly ContractManualReviewService $reviews,
    ) {}

    public function finalize(ContractDraft $draft, int $expectedDraftVersionId, ?int $actorId = null): Contrato
    {
        $fresh = ContractDraft::findOrFail($draft->id);
        if ($fresh->contrato_id !== null) {
            return Contrato::find($fresh->contrato_id) ?? throw new ContractFinalizationException('La referencia del contrato publicado es inconsistente.');
        }
        if ((int) $fresh->current_version_id !== $expectedDraftVersionId) throw new ContractDraftVersionConflictException('Los datos cambiaron. Recarga y revisa el contrato.');
        $document = ContractDocumentVersion::query()->where('contract_draft_version_id', $expectedDraftVersionId)
            ->latest('document_version')->first();
        if (! $document || $document->status !== ContractDocumentVersion::STATUS_GENERATED) throw new ContractFinalizationException('Genera y revisa el documento antes de finalizar.');
        $this->reviews->assertDriveUnchanged($document);
        $checkedDriveVersion = $document->reviewed_drive_version;
        $checkedDocsRevision = $document->reviewed_docs_revision_id;

        return DB::transaction(function () use ($draft, $expectedDraftVersionId, $actorId, $document, $checkedDriveVersion, $checkedDocsRevision): Contrato {
            $locked = ContractDraft::query()->lockForUpdate()->findOrFail($draft->id);
            if ($locked->contrato_id !== null) return Contrato::find($locked->contrato_id) ?? throw new ContractFinalizationException('La referencia del contrato publicado es inconsistente.');
            if (in_array($locked->status, [ContractDraft::STATUS_PUBLISHED, ContractDraft::STATUS_CANCELLED, ContractDraft::STATUS_SUPERSEDED], true) || $locked->purpose === 'revision') throw new ContractFinalizationException('El contrato no puede finalizarse desde esta pantalla.');
            if ((int) $locked->current_version_id !== $expectedDraftVersionId) throw new ContractDraftVersionConflictException('El documento revisado pertenece a una versión anterior del contrato.');
            $version = ContractDraftVersion::query()->lockForUpdate()->findOrFail($expectedDraftVersionId);
            $locked->setRelation('currentVersion', $version);
            if ($locked->requiresTenantLink() && ! $locked->inquilino_id) throw new ContractFinalizationException('Selecciona el arrendatario correspondiente.');
            $doc = ContractDocumentVersion::query()->lockForUpdate()->findOrFail($document->id);
            $latestId = ContractDocumentVersion::where('contract_draft_version_id', $version->id)->latest('document_version')->value('id');
            if ((int) $version->contract_draft_id !== (int) $locked->id || (int) $doc->contract_draft_version_id !== (int) $version->id
                || (int) $latestId !== (int) $doc->id || $doc->status !== ContractDocumentVersion::STATUS_GENERATED
                || ! $doc->reviewed_at || ! $doc->reviewed_by || $doc->reviewed_drive_version !== $checkedDriveVersion || ! $checkedDocsRevision || $doc->reviewed_docs_revision_id !== $checkedDocsRevision
                || $doc->snapshot_hash !== $version->payload_hash || ! ContractManualReviewService::hasValidIdentity($doc) || $doc->url !== $document->url || $doc->drive_file_id !== $document->drive_file_id) {
                throw new DocumentChangedAfterReviewException('El documento revisado cambió. Revísalo y confírmalo nuevamente.');
            }
            $plan = $this->documents->build($version);
            if ($plan['status'] !== 'ready' || $doc->template_key !== $plan['template_key']) throw new ContractFinalizationException('Los datos del contrato aún requieren revisión.');
            $contrato = $this->mapper->create($locked, $version, $doc);
            $locked->forceFill(['contrato_id' => $contrato->id, 'status' => ContractDraft::STATUS_PUBLISHED, 'published_by' => $actorId, 'finalization_key' => $doc->idempotency_key, 'finalization_draft_version_id' => $version->id])->save();
            if ($locked->editing_contract_id === null) app(AutomaticContractChargeService::class)->ensureInitialCommission($contrato);
            $this->reviews->log($locked, $doc, $actorId, 'contract_finalized_with_reviewed_document', 'reviewed', 'published', app()->runningInConsole() ? null : request());
            return $contrato;
        });
    }
}
