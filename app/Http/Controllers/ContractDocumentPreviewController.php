<?php

namespace App\Http\Controllers;

use App\Models\ContractDraft;
use App\Models\ContractDocumentVersion;
use App\Exceptions\ContractDraftVersionConflictException;
use App\Services\ContractDocumentPayloadBuilder;
use App\Services\ContractDocumentVersioningService;
use App\Services\ContractRevisionService;
use App\Services\GoogleContractDocumentRenderer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ContractDocumentPreviewController extends Controller
{
    public function show(ContractDraft $draft, ContractDocumentPayloadBuilder $builder)
    {
        $draft->load('currentVersion.documentVersions');
        $document = $builder->build($draft->currentVersion);
        $idempotencyKey = (string) Str::uuid();
        $documentVersions = $draft->currentVersion->documentVersions()->latest('document_version')->get();
        $latestDocument = $documentVersions->first();
        if ($latestDocument?->status !== ContractDocumentVersion::STATUS_GENERATED) $latestDocument = null;
        $editableUrl = $latestDocument && \App\Services\ContractManualReviewService::hasValidIdentity($latestDocument) ? $latestDocument->url : null;
        $hasReviewed = $draft->versions()->whereHas('documentVersions', fn ($q) => $q->whereNotNull('reviewed_at'))->exists();
        $hasOlderReviewed = $draft->versions()->where('id', '!=', $draft->current_version_id)
            ->whereHas('documentVersions', fn ($q) => $q->whereNotNull('reviewed_at'))->exists();

        return view('contratos.borradores.document_preview', compact('draft', 'document', 'idempotencyKey', 'documentVersions', 'latestDocument', 'hasOlderReviewed', 'hasReviewed', 'editableUrl'));
    }

    public function confirmReviewed(\Illuminate\Http\Request $request, ContractDraft $draft, ContractDocumentVersion $documentVersion, \App\Services\ContractManualReviewService $reviews): RedirectResponse
    {
        abort_unless(in_array($draft->source, ['internal', 'laravel', 'revision'], true), 404);
        $data = $request->validate(['expected_version_id' => ['required', 'integer', 'min:1']]);
        try {
            $reviews->confirm($draft, $documentVersion, (int) $data['expected_version_id'], $request->user(), $request);
        } catch (\App\Exceptions\ContractFinalizationException $exception) {
            return back()->with('error', $exception->getMessage());
        }
        return redirect()->route('contratos.borradores.document-preview', $draft)->with('success', 'Documento revisado y listo.');
    }

    public function request(
        ContractDraft $draft,
        ContractDocumentPayloadBuilder $builder,
        ContractDocumentVersioningService $versioning,
    ): RedirectResponse {
        $data = request()->validate([
            'expected_draft_version_id' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'uuid'],
        ]);
        $previewedVersion = $draft->versions()->findOrFail($data['expected_draft_version_id']);
        $document = $builder->build($previewedVersion);
        if ($document['status'] !== 'ready') {
            throw ValidationException::withMessages([
                'document' => 'La solicitud documental requiere revisión o datos adicionales antes de prepararse.',
            ]);
        }

        try {
            $versioning->createVersionForExpectedCurrentDraft(
            $draft,
            (int) $data['expected_draft_version_id'],
            $document['template_key'],
            $document['template_id'],
            $data['idempotency_key'],
            request()->user()->id,
        );
        } catch (ContractDraftVersionConflictException $exception) {
            abort(409, $exception->getMessage());
        }

        return redirect()->route('contratos.borradores.document-preview', $draft)
            ->with('success', 'Solicitud documental preparada. No se generó ningún documento ni se contactó a Google.');
    }

    public function generate(
        ContractDraft $draft,
        ContractDocumentPayloadBuilder $builder,
        ContractDocumentVersioningService $versioning,
        GoogleContractDocumentRenderer $renderer,
        ContractRevisionService $revisions,
    ): RedirectResponse {
        $data = request()->validate([
            'expected_draft_version_id' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'uuid'],
        ]);
        abort_if($draft->contrato_id !== null || $draft->status === ContractDraft::STATUS_PUBLISHED, 409);
        $previewedVersion = $draft->versions()->findOrFail($data['expected_draft_version_id']);
        $priorReviewed = ContractDocumentVersion::query()->whereHas('draftVersion', fn ($q) => $q->where('contract_draft_id', $draft->id))->whereNotNull('reviewed_at')->latest('id')->first();
        if ($priorReviewed && $priorReviewed->idempotency_key !== $data['idempotency_key'] && ! request()->boolean('new_version')) {
            throw ValidationException::withMessages(['document' => 'Confirma que deseas generar una nueva versión. El documento revisado anterior se conservará.']);
        }
        $document = $builder->build($previewedVersion);
        if ($document['status'] !== 'ready') {
            throw ValidationException::withMessages(['document' => 'La generación requiere una previsualización documental lista.']);
        }

        try {
            $documentVersion = $versioning->createVersionForExpectedCurrentDraft(
                $draft,
                (int) $data['expected_draft_version_id'],
                $document['template_key'],
                $document['template_id'],
                $data['idempotency_key'],
                request()->user()->id,
            );
            if (request()->boolean('new_version') && $documentVersion->wasRecentlyCreated) {
                app(\App\Services\ContractManualReviewService::class)->log($draft, $documentVersion, request()->user()->id, 'contract_document_new_version_requested', $priorReviewed ? 'reviewed' : 'generated', 'new_version_requested', request());
            }
            if ($draft->purpose === 'revision' && ! $documentVersion->drive_folder_id) {
                $folderId = $draft->editingContract?->documentVersion?->drive_folder_id;
                if ($folderId) $documentVersion = $versioning->updateOperationalState($documentVersion, ['drive_folder_id' => $folderId]);
            }
            $documentVersion = $renderer->generate($documentVersion);
        } catch (ContractDraftVersionConflictException $exception) {
            abort(409, $exception->getMessage());
        }

        return redirect()->route('contratos.borradores.document-preview', $draft)
            ->with($documentVersion->status === ContractDocumentVersion::STATUS_GENERATED ? 'success' : 'error', $documentVersion->status === ContractDocumentVersion::STATUS_GENERATED ? 'Documento generado correctamente.' : 'La generación falló. Revise el estado e intente nuevamente.');
    }

    public function retry(ContractDraft $draft, ContractDocumentVersion $documentVersion, GoogleContractDocumentRenderer $renderer, ContractRevisionService $revisions): RedirectResponse
    {
        abort_unless((int) $documentVersion->draftVersion->contract_draft_id === (int) $draft->id, 404);
        abort_unless($documentVersion->status === ContractDocumentVersion::STATUS_FAILED, 422);
        abort_if($draft->contrato_id !== null || $draft->status === ContractDraft::STATUS_PUBLISHED || (int) $draft->current_version_id !== (int) $documentVersion->contract_draft_version_id, 409);

        $documentVersion = $renderer->generate($documentVersion);

        return redirect()->route('contratos.borradores.document-preview', $draft)
            ->with($documentVersion->status === ContractDocumentVersion::STATUS_GENERATED ? 'success' : 'error', $documentVersion->status === ContractDocumentVersion::STATUS_GENERATED ? 'Documento generado correctamente.' : 'El reintento falló. Revise el estado.');
    }
}
