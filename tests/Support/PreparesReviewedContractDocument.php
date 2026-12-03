<?php

namespace Tests\Support;

use App\Models\ContractDraft;
use App\Models\User;
use App\Services\ContractDocumentPayloadBuilder;
use App\Services\ContractDocumentVersioningService;
use App\Services\ContractDriveMetadataService;
use App\Services\ContractManualReviewService;
use App\Services\GoogleContractDocumentRenderer;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

trait PreparesReviewedContractDocument
{
    private function prepareReviewedDocument(ContractDraft $draft, User $actor): \App\Models\ContractDocumentVersion
    {
        $draft->refresh()->load('currentVersion');
        $this->app->bind(ContractDriveMetadataService::class, fn () => new class extends ContractDriveMetadataService {
            public function read(string $fileId): array { return ['version' => '1', 'revisionId' => 'rev-1', 'modifiedTime' => '2026-01-01T00:00:00Z', 'mimeType' => 'application/vnd.google-apps.document']; }
        });
        $plan = app(ContractDocumentPayloadBuilder::class)->build($draft->currentVersion);
        $doc = app(ContractDocumentVersioningService::class)->createVersionForExpectedCurrentDraft($draft, $draft->current_version_id, $plan['template_key'], $plan['template_id'], (string) Str::uuid(), $actor->id);
        if ($draft->purpose === 'revision' && $draft->editingContract?->documentVersion?->drive_folder_id) {
            $doc = app(ContractDocumentVersioningService::class)->updateOperationalState($doc, ['drive_folder_id' => $draft->editingContract->documentVersion->drive_folder_id]);
        }
        $doc = app(GoogleContractDocumentRenderer::class)->generate($doc);
        app(ContractManualReviewService::class)->confirm($draft, $doc, $draft->current_version_id, $actor, Request::create('/'));
        return $doc->fresh();
    }
}
