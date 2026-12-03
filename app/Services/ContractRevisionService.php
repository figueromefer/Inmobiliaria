<?php

namespace App\Services;

use App\Exceptions\ContractDraftVersionConflictException;
use App\Exceptions\ContractFinalizationException;
use App\Models\ContractDocumentVersion;
use App\Models\ContractDraft;
use App\Models\ContractDraftVersion;
use App\Models\Contrato;
use Illuminate\Support\Facades\DB;

class ContractRevisionService
{
    public function __construct(
        private readonly ContractDocumentPayloadBuilder $documents,
        private readonly ContractPublicationMapper $mapper,
        private readonly ContractManualReviewService $reviews,
    ) {}

    public function publish(ContractDraft $draft, int $expectedVersionId, ?int $actorId = null): Contrato
    {
        $fresh = ContractDraft::findOrFail($draft->id);
        if ($fresh->purpose !== 'revision' || ! $fresh->editing_contract_id) throw new ContractFinalizationException('El borrador no corresponde a una revisión contractual.');
        if ($fresh->status === ContractDraft::STATUS_PUBLISHED) return Contrato::findOrFail($fresh->editing_contract_id);
        if ((int) $fresh->current_version_id !== $expectedVersionId) throw new ContractDraftVersionConflictException('El documento revisado pertenece a una versión anterior del contrato.');
        $document = ContractDocumentVersion::where('contract_draft_version_id', $expectedVersionId)->latest('document_version')->first();
        if (! $document || $document->status !== ContractDocumentVersion::STATUS_GENERATED) throw new ContractFinalizationException('Genera y revisa el documento antes de publicar.');
        $this->reviews->assertDriveUnchanged($document);
        $checkedVersion = $document->reviewed_drive_version;
        $checkedDocsRevision = $document->reviewed_docs_revision_id;
        return DB::transaction(function () use ($draft, $expectedVersionId, $actorId, $document, $checkedVersion, $checkedDocsRevision) {
            $locked = ContractDraft::query()->lockForUpdate()->findOrFail($draft->id);
            $contract = Contrato::query()->lockForUpdate()->findOrFail($locked->editing_contract_id);
            if ($locked->status === ContractDraft::STATUS_PUBLISHED) return $contract;
            if (in_array($locked->status, [ContractDraft::STATUS_CANCELLED, ContractDraft::STATUS_SUPERSEDED], true)) throw new ContractFinalizationException('La revisión ya no está disponible.');
            if ($locked->purpose !== 'revision' || (int) $locked->current_version_id !== $expectedVersionId) throw new ContractDraftVersionConflictException('El documento revisado pertenece a una versión anterior del contrato.');
            $version = ContractDraftVersion::query()->lockForUpdate()->findOrFail($expectedVersionId);
            $doc = ContractDocumentVersion::query()->lockForUpdate()->findOrFail($document->id);
            $latest = ContractDocumentVersion::where('contract_draft_version_id', $version->id)->latest('document_version')->value('id');
            if ((int) $version->contract_draft_id !== (int) $locked->id || (int) $doc->contract_draft_version_id !== (int) $version->id
                || (int) $latest !== (int) $doc->id || $doc->status !== ContractDocumentVersion::STATUS_GENERATED
                || ! $doc->reviewed_at || ! $doc->reviewed_by || $doc->reviewed_drive_version !== $checkedVersion || ! $checkedDocsRevision || $doc->reviewed_docs_revision_id !== $checkedDocsRevision
                || $doc->snapshot_hash !== $version->payload_hash || ! ContractManualReviewService::hasValidIdentity($doc) || $doc->url !== $document->url || $doc->drive_file_id !== $document->drive_file_id) throw new ContractFinalizationException('El documento revisado cambió. Revísalo y confírmalo nuevamente.');
            $plan = $this->documents->build($version);
            if ($plan['status'] !== 'ready' || $doc->template_key !== $plan['template_key']) throw new ContractFinalizationException('Los datos del contrato requieren revisión.');
            $contract->fill($this->mapper->attributes($locked, $version, $doc));
            $contract->save();
            $locked->forceFill(['status' => ContractDraft::STATUS_PUBLISHED, 'published_by' => $actorId, 'finalization_key' => $doc->idempotency_key, 'finalization_draft_version_id' => $version->id])->save();
            $this->reviews->log($locked, $doc, $actorId, 'contract_finalized_with_reviewed_document', 'reviewed', 'published', app()->runningInConsole() ? null : request());
            return $contract;
        });
    }
}
