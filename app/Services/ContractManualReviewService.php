<?php

namespace App\Services;

use App\Exceptions\ContractFinalizationException;
use App\Exceptions\DocumentReviewRequiredException;
use App\Exceptions\DocumentChangedAfterReviewException;
use App\Models\ActivityLog;
use App\Models\ContractDocumentVersion;
use App\Models\ContractDraft;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ContractManualReviewService
{
    public function __construct(private readonly ContractDriveMetadataService $drive) {}

    public static function hasValidIdentity(ContractDocumentVersion $document): bool
    {
        return is_string($document->drive_file_id)
            && preg_match('/^[A-Za-z0-9_-]+$/', $document->drive_file_id) === 1
            && is_string($document->url)
            && preg_match('~^https://docs\.google\.com/document/d/'.preg_quote($document->drive_file_id, '~').'/edit(?:[?#].*)?$~D', $document->url) === 1;
    }

    public function confirm(ContractDraft $draft, ContractDocumentVersion $document, int $expectedVersion, User $actor, Request $request): void
    {
        if ((int) $document->draftVersion->contract_draft_id !== (int) $draft->id) throw new ContractFinalizationException('El documento no pertenece a este contrato.');
        if (! self::hasValidIdentity($document)) throw new ContractFinalizationException('El enlace y el archivo de Drive no coinciden.');
        $metadata = $this->drive->read($document->drive_file_id);
        DB::transaction(function () use ($draft, $document, $expectedVersion, $actor, $request, $metadata) {
            $locked = ContractDraft::whereKey($draft->id)->lockForUpdate()->firstOrFail();
            $doc = ContractDocumentVersion::whereKey($document->id)->lockForUpdate()->firstOrFail();
            if ($locked->contrato_id || in_array($locked->status, [ContractDraft::STATUS_PUBLISHED, ContractDraft::STATUS_CANCELLED, ContractDraft::STATUS_SUPERSEDED], true)
                || (int) $locked->current_version_id !== $expectedVersion
                || (int) $doc->contract_draft_version_id !== $expectedVersion
                || (int) $doc->draftVersion->contract_draft_id !== (int) $locked->id
                || $doc->status !== ContractDocumentVersion::STATUS_GENERATED || ! $doc->drive_file_id || ! $doc->url
                || $doc->snapshot_hash !== $doc->draftVersion->payload_hash
                || ! self::hasValidIdentity($doc) || $doc->url !== $document->url
                || $doc->drive_file_id !== $document->drive_file_id
                || (int) $doc->id !== (int) $doc->draftVersion->documentVersions()->latest('document_version')->value('id')) {
                throw new ContractFinalizationException('El documento o los datos cambiaron. Recarga y revisa la versión actual.');
            }
            $before = $doc->reviewed_at ? 'reviewed' : 'generated';
            $doc->forceFill(['reviewed_by' => $actor->id, 'reviewed_at' => now(), 'reviewed_drive_version' => $metadata['version'], 'reviewed_docs_revision_id' => $metadata['revisionId'], 'reviewed_drive_modified_at' => Carbon::parse($metadata['modifiedTime'])])->save();
            $this->log($locked, $doc, $actor->id, 'contract_document_manual_review_confirmed', $before, 'reviewed', $request);
        });
    }

    public function assertDriveUnchanged(ContractDocumentVersion $doc): void
    {
        if (! self::hasValidIdentity($doc) || ! $doc->reviewed_at || ! $doc->reviewed_by || ! $doc->reviewed_drive_version || ! $doc->reviewed_docs_revision_id || ! $doc->drive_file_id) throw new DocumentReviewRequiredException('Primero confirma que revisaste el documento en Drive.');
        $metadata = $this->drive->read($doc->drive_file_id);
        if ($metadata['version'] !== $doc->reviewed_drive_version || $metadata['revisionId'] !== $doc->reviewed_docs_revision_id) throw new DocumentChangedAfterReviewException('El documento cambió en Drive después de la revisión. Revísalo y confírmalo nuevamente.');
    }

    public function log(ContractDraft $draft, ContractDocumentVersion $doc, ?int $actorId, string $action, string $before, string $after, ?Request $request = null): void
    {
        ActivityLog::create(['user_id' => $actorId, 'action' => $action, 'model_type' => ContractDraft::class, 'model_id' => $draft->id, 'module' => 'Contrato', 'old_values' => ['status' => $before], 'new_values' => ['status' => $after, 'draft_id' => $draft->id, 'contract_draft_version_id' => $doc->contract_draft_version_id, 'contract_document_version_id' => $doc->id, 'drive_file_id' => $doc->drive_file_id, 'drive_version' => $doc->reviewed_drive_version, 'docs_revision_id' => $doc->reviewed_docs_revision_id, 'drive_modified_at' => $doc->reviewed_drive_modified_at?->toISOString()], 'ip_address' => $request?->ip(), 'user_agent' => $request?->userAgent()]);
    }
}
