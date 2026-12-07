<?php

namespace App\Http\Controllers;

use App\Exceptions\ContractDraftPublishedException;
use App\Exceptions\ContractDraftVersionConflictException;
use App\Http\Requests\LinkContractDraftEntityRequest;
use App\Http\Requests\StoreContractDraftRequest;
use App\Http\Requests\UpdateContractDraftRequest;
use App\Models\ContractDraft;
use App\Models\ContractDraftVersion;
use App\Models\ContractPublicRequest;
use App\Services\ContractDraftPayload;
use App\Services\ContractDraftReconciliationService;
use App\Services\ContractDraftVersioningService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ContractDraftController extends Controller
{
    public function index(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $sort = (string) $request->query('sort', 'updated_at');
        $dir = strtolower((string) $request->query('dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        $sortable = ['id', 'source', 'status', 'created_at', 'updated_at'];
        if (! in_array($sort, $sortable, true)) {
            $sort = 'updated_at';
        }

        $drafts = ContractDraft::query()
            ->whereNull('contrato_id')
            ->whereNotIn('status', [ContractDraft::STATUS_PUBLISHED, ContractDraft::STATUS_CANCELLED, ContractDraft::STATUS_SUPERSEDED])
            ->with(['currentVersion.documentVersions', 'createdBy', 'publicRequest'])
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($drafts) use ($q) {
                    $drafts->where('id', 'like', "%{$q}%")
                        ->orWhere('source', 'like', "%{$q}%")
                        ->orWhere('status', 'like', "%{$q}%")
                        ->orWhereHas('createdBy', fn ($users) => $users->where('name', 'like', "%{$q}%"));
                });
            })
            ->orderBy($sort, $dir)
            ->paginate(20)
            ->withQueryString();

        return view('contratos.borradores.index', compact('drafts', 'q', 'sort', 'dir'));
    }

    public function create(ContractDraftPayload $payloads)
    {
        return view('contratos.borradores.create', ['payload' => $payloads->empty()]);
    }

    public function store(
        StoreContractDraftRequest $request,
        ContractDraftPayload $payloads,
        ContractDraftVersioningService $versioning,
    ) {
        $payload = $payloads->validateAndNormalize($request->validated('payload'));
        $draft = $versioning->createDraft($payload, [
            'source' => 'laravel',
            'status' => ContractDraft::STATUS_DRAFT,
            'created_by' => $request->user()->id,
        ], null, ContractDraftPayload::SCHEMA_VERSION, 'created');

        return redirect()->route('contratos.borradores.show', $draft)
            ->with('success', 'Borrador creado como versión 1.');
    }

    public function show(Request $request, ContractDraft $draft, ContractDraftReconciliationService $reconciliation)
    {
        $draft->load(['currentVersion.createdBy', 'currentVersion.documentVersions', 'versions.documentVersions', 'createdBy', 'cliente', 'propiedad', 'inquilino', 'publicRequest']);

        return view('contratos.borradores.show', [
            'draft' => $draft,
            'searches' => $reconciliation->searches($request),
            'comparisons' => $reconciliation->comparisons($draft),
        ]);
    }

    public function edit(ContractDraft $draft)
    {
        $draft->load('currentVersion');

        return view('contratos.borradores.edit', [
            'draft' => $draft,
            'payload' => $draft->currentVersion->canonical_payload,
        ]);
    }

    public function update(
        UpdateContractDraftRequest $request,
        ContractDraft $draft,
        ContractDraftPayload $payloads,
        ContractDraftVersioningService $versioning,
    ) {
        try {
            $version = $versioning->appendVersionFromExpected(
                $draft,
                (int) $request->validated('expected_version_id'),
                fn (array $current): array => $payloads->validateAndNormalize(
                    $payloads->mergeForEditing($current, $request->validated('payload')),
                ),
                null,
                ContractDraftPayload::SCHEMA_VERSION,
                'saved',
                $request->user()->id,
            );
        } catch (ContractDraftVersionConflictException|ContractDraftPublishedException $exception) {
            throw ValidationException::withMessages([
                'expected_version_id' => 'El borrador fue actualizado por otro usuario. Recarga la página antes de guardar.',
            ]);
        }

        return redirect()->route('contratos.borradores.show', $draft)
            ->with('success', "Borrador guardado como versión {$version->draft_version}.");
    }

    public function versions(ContractDraft $draft)
    {
        $versions = $draft->versions()->with('createdBy')->latest('draft_version')->get();

        return view('contratos.borradores.versions', compact('draft', 'versions'));
    }

    public function version(ContractDraft $draft, ContractDraftVersion $version)
    {
        abort_unless((int) $version->contract_draft_id === (int) $draft->id, 404);
        $version->load('createdBy');

        return view('contratos.borradores.version', compact('draft', 'version'));
    }

    public function linkEntity(
        LinkContractDraftEntityRequest $request,
        ContractDraft $draft,
        string $entity,
        ContractDraftReconciliationService $reconciliation,
    ) {
        try {
            $reconciliation->link(
                $draft,
                $entity,
                (int) $request->validated('entity_id'),
                $request->user(),
                $request,
            );
        } catch (ContractDraftPublishedException $exception) {
            throw ValidationException::withMessages(['draft' => $exception->getMessage()]);
        }

        return redirect()->route('contratos.borradores.show', $draft)
            ->with('success', 'Vínculo de conciliación actualizado. El snapshot contractual no fue modificado.');
    }

    public function unlinkEntity(
        Request $request,
        ContractDraft $draft,
        string $entity,
        ContractDraftReconciliationService $reconciliation,
    ) {
        try {
            $reconciliation->unlink($draft, $entity, $request->user(), $request);
        } catch (ContractDraftPublishedException $exception) {
            throw ValidationException::withMessages(['draft' => $exception->getMessage()]);
        }

        return redirect()->route('contratos.borradores.show', $draft)
            ->with('success', 'Vínculo de conciliación eliminado. El snapshot contractual no fue modificado.');
    }

    public function regeneratePublicContinuationLink(ContractDraft $draft)
    {
        /** @var ContractPublicRequest|null $public */
        $public = $draft->publicRequest;
        abort_unless($draft->source === 'public_form' && $public !== null, 404);
        abort_if(
            $draft->status !== ContractDraft::STATUS_DRAFT
            || $public->submitted_at !== null
            || $public->revoked_at !== null,
            422,
            'Esta solicitud ya no permite generar un enlace editable.',
        );

        $token = Str::random(64);
        $public->forceFill([
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addDays(30),
        ])->save();

        $continuationUrl = route('contrato.solicitud.step', [
            $public->public_reference,
            $token,
            'generales',
        ]);

        return response()
            ->view('contratos.borradores.public_continuation_link', compact('draft', 'public', 'continuationUrl'))
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * El borrado físico sólo es seguro antes de que exista cualquier intento
     * documental. Los borradores publicados y las solicitudes públicas son
     * evidencia operativa y nunca pasan por esta ruta.
     */
    public function destroy(ContractDraft $draft)
    {
        $hasDocumentVersion = $draft->versions()->whereHas('documentVersions')->exists();

        if ($draft->status !== ContractDraft::STATUS_DRAFT
            || $draft->contrato_id !== null
            || $draft->source === 'public_form'
            || $draft->finalization_key !== null
            || $hasDocumentVersion) {
            return redirect()->route('contratos.borradores.show', $draft)
                ->with('error', 'Este borrador ya tiene una generación documental asociada y no puede eliminarse de forma directa.');
        }

        DB::transaction(function () use ($draft) {
            $draft->versions()->delete();
            $draft->delete();
        });

        return redirect()->route('contratos.borradores.index')
            ->with('success', 'Borrador eliminado correctamente.');
    }
}
