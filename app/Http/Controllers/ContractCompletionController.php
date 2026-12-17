<?php

namespace App\Http\Controllers;

use App\Models\Cliente;
use App\Models\ActivityLog;
use App\Models\ContractDocumentVersion;
use App\Services\ContractManualReviewService;
use App\Services\ContractTenantReconciliationService;
use App\Exceptions\ContractFinalizationException;
use App\Models\ContractDraft;
use App\Models\Inquilino;
use App\Models\Propiedad;
use App\Services\ContractDocumentPayloadBuilder;
use App\Services\ContractDraftReconciliationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ContractCompletionController extends Controller
{
    public function show(Request $request, ContractDraft $draft, ContractDocumentPayloadBuilder $builder)
    {
        $this->checkDraft($draft);
        $draft->load(['currentVersion.documentVersions', 'versions.documentVersions', 'cliente', 'propiedad', 'inquilino', 'contrato']);
        if ($draft->contrato_id && $draft->contrato) {
            return redirect()->route('contratos.privados.completion.success', $draft);
        }
        $plan = $builder->build($draft->currentVersion);
        $name = data_get($draft->currentVersion->canonical_payload, 'lessor.person.full_name') ?: data_get($draft->currentVersion->canonical_payload, 'lessor.person.legal_name');
        $query = trim((string) $request->query('cliente', $name));
        $clients = ! $draft->cliente_id && mb_strlen($query) >= 2 ? Cliente::where('nombre', 'like', '%'.$query.'%')->orderBy('nombre')->limit(30)->get() : collect();
        $tenantName = data_get($draft->currentVersion->canonical_payload, 'lessee.person.full_name') ?: data_get($draft->currentVersion->canonical_payload, 'lessee.person.legal_name');
        $tenantQuery = mb_substr(trim((string) $request->query('inquilino', $tenantName)), 0, 100);
        $tenants = ! $draft->inquilino_id && mb_strlen($tenantQuery) >= 2
            ? Inquilino::where(fn ($q) => $q->where('nombre', 'like', '%'.$tenantQuery.'%')->orWhere('correo', 'like', '%'.$tenantQuery.'%')->orWhere('telefono', 'like', '%'.$tenantQuery.'%'))->orderBy('nombre')->limit(30)->get()
            : collect();
        if (session('tenant_candidates')) $tenants = Inquilino::whereIn('id', session('tenant_candidates'))->orderBy('nombre')->get();
        $properties = $draft->cliente_id ? Propiedad::where('fk_cliente', $draft->cliente_id)->orderBy('alias')->get() : collect();
        $address = Str::ascii(Str::lower((string) data_get($draft->currentVersion->canonical_payload, 'leased_property.address')));
        $suggestions = $properties->filter(function ($property) use ($address) {
            $street = Str::ascii(Str::lower((string) $property->calle));
            $street = trim(preg_replace('/\b(calle|avenida|av|calzada|numero|num)\b|[^a-z ]/', ' ', $street));
            $street = preg_replace('/\s+/', ' ', $street);
            foreach ([$property->numero_exterior, $property->numero_interior] as $number) {
                if (! $number || ! preg_match('/(?<![a-z0-9])'.preg_quote(Str::lower((string) $number), '/').'(?![a-z0-9])/i', $address)) return false;
            }
            return mb_strlen($street) >= 5 && str_contains(preg_replace('/\s+/', ' ', $address), $street);
        });
        $suggested = $suggestions->count() === 1 ? $suggestions->first() : null;
        $currentDocument = $draft->currentVersion->documentVersions->sortByDesc('document_version')->first();
        $generated = $currentDocument?->status === 'generated';
        $reviewed = $generated && (bool) $currentDocument?->reviewed_at;
        $olderGenerated = ! $generated && $draft->versions->contains(fn ($version) => $version->documentVersions->contains('status', 'generated'));
        return view('contratos.privados.completion', compact('draft', 'plan', 'clients', 'query', 'properties', 'suggested', 'generated', 'olderGenerated', 'reviewed', 'tenantName', 'tenantQuery', 'tenants'));
    }

    public function link(Request $request, ContractDraft $draft, ContractDraftReconciliationService $reconciliation)
    {
        $this->checkDraft($draft);
        $data = $request->validate(['entity' => 'required|in:cliente,propiedad,inquilino', 'entity_id' => 'required|integer|min:1', 'expected_version_id' => 'required|integer|min:1']);
        DB::transaction(function () use ($draft, $data, $request, $reconciliation) {
            $locked = ContractDraft::whereKey($draft->id)->lockForUpdate()->firstOrFail();
            if ((int) $locked->current_version_id !== (int) $data['expected_version_id']) throw ValidationException::withMessages(['entity' => 'Los datos cambiaron. Recarga la página y vuelve a revisar.']);
            if ($locked->contrato_id || $locked->finalization_key) throw ValidationException::withMessages(['entity' => 'No se pueden cambiar los datos durante la finalización.']);
            if ($data['entity'] === 'cliente' && $locked->propiedad_id && (int) $locked->propiedad?->fk_cliente !== (int) $data['entity_id']) throw ValidationException::withMessages(['entity' => 'La propiedad seleccionada pertenece a otro cliente.']);
            if ($data['entity'] === 'propiedad' && (! $locked->cliente_id || ! Propiedad::whereKey($data['entity_id'])->where('fk_cliente', $locked->cliente_id)->exists())) throw ValidationException::withMessages(['entity' => 'Selecciona una propiedad del cliente indicado.']);
            if ($data['entity'] === 'inquilino' && ! Inquilino::whereKey($data['entity_id'])->exists()) throw ValidationException::withMessages(['entity' => 'Selecciona un arrendatario existente.']);
            $reconciliation->link($locked, $data['entity'], (int) $data['entity_id'], $request->user(), $request);
        });
        return redirect()->route('contratos.privados.completion.show', $draft)->with('success', 'Datos seleccionados correctamente.');
    }

    public function createTenant(Request $request, ContractDraft $draft, ContractManualReviewService $reviews, ContractTenantReconciliationService $matching)
    {
        $this->checkDraft($draft);
        $fields = ['nombre', 'nacionalidad', 'domicilio', 'telefono', 'correo'];
        $input = [];
        foreach ($fields as $field) {
            $value = $request->input($field);
            $input[$field] = is_string($value) && trim($value) !== '' && trim($value) !== '-' ? trim($value) : null;
        }
        $request->merge($input);
        $data = $request->validate([
            'expected_version_id' => 'required|integer|min:1',
            'nombre' => 'required|string|max:255', 'nacionalidad' => 'nullable|string|max:100',
            'domicilio' => 'nullable|string|max:255', 'telefono' => 'nullable|string|max:50',
            'correo' => 'nullable|email|max:191',
        ]);
        $document = ContractDocumentVersion::where('contract_draft_version_id', $data['expected_version_id'])->orderByDesc('document_version')->first();
        if (! $document) throw ValidationException::withMessages(['documento' => 'Revisa el documento vigente antes de crear el arrendatario.']);
        try {
            $reviews->assertDriveUnchanged($document);
        } catch (ContractFinalizationException $e) {
            throw ValidationException::withMessages(['documento' => $e->getMessage()]);
        }
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true) && DB::transactionLevel() === 0) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
        }
        $candidates = DB::transaction(function () use ($draft, $document, $data, $request, $matching, $reviews) {
            $locked = ContractDraft::whereKey($draft->id)->lockForUpdate()->firstOrFail();
            if ((int) $locked->current_version_id !== (int) $data['expected_version_id']) throw ValidationException::withMessages(['expected_version_id' => 'Los datos cambiaron. Recarga y revisa el documento.']);
            if ($locked->contrato_id || $locked->finalization_key || in_array($locked->status, [ContractDraft::STATUS_PUBLISHED, ContractDraft::STATUS_CANCELLED, ContractDraft::STATUS_SUPERSEDED], true)) throw ValidationException::withMessages(['inquilino' => 'El borrador ya no admite cambios.']);
            if ($locked->inquilino_id) return [];
            $locked->load('currentVersion');
            if (! $locked->requiresTenantLink()) throw ValidationException::withMessages(['inquilino' => 'El contrato no requiere vincular un arrendatario.']);
            $doc = ContractDocumentVersion::whereKey($document->id)->lockForUpdate()->firstOrFail();
            $latestId = ContractDocumentVersion::where('contract_draft_version_id', $locked->current_version_id)->orderByDesc('document_version')->value('id');
            if ((int) $doc->id !== (int) $latestId || $doc->status !== ContractDocumentVersion::STATUS_GENERATED || ! $doc->reviewed_at || ! $doc->reviewed_by || $doc->snapshot_hash !== $locked->currentVersion->payload_hash || $doc->reviewed_drive_version !== $document->reviewed_drive_version || $doc->reviewed_docs_revision_id !== $document->reviewed_docs_revision_id || $doc->drive_file_id !== $document->drive_file_id || $doc->url !== $document->url || ! ContractManualReviewService::hasValidIdentity($doc)) throw ValidationException::withMessages(['documento' => 'El documento revisado cambió. Revísalo nuevamente.']);
            $tenants = Inquilino::where('id', '>=', 0)->orderBy('id')->lockForUpdate()->get();
            $match = $matching->match(['full_name' => $data['nombre'], 'email' => $data['correo'], 'phone' => $data['telefono']], $tenants);
            if ($match['candidates']) return collect($match['candidates'])->pluck('id')->all();
            $now = now();
            $id = DB::table('inquilinos')->insertGetId(collect($data)->only(['nombre', 'nacionalidad', 'domicilio', 'telefono', 'correo'])->all() + ['created_at' => $now, 'updated_at' => $now]);
            $updated = ContractDraft::whereKey($locked->id)->whereNull('inquilino_id')->update(['inquilino_id' => $id]);
            if ($updated !== 1) throw new \RuntimeException('No se pudo vincular el arrendatario.');
            ActivityLog::create(['user_id' => $request->user()->id, 'action' => 'contract_completion_tenant_created', 'model_type' => ContractDraft::class, 'model_id' => $locked->id, 'module' => 'Contrato', 'old_values' => ['inquilino_id' => null], 'new_values' => ['inquilino_id' => $id, 'contract_draft_version_id' => $locked->current_version_id, 'contract_document_version_id' => $doc->id]]);
            return [];
        }, 3);
        if ($candidates) return redirect()->route('contratos.privados.completion.show', $draft)->withInput()->with('tenant_candidates', $candidates)->withErrors(['inquilino' => 'Se encontraron posibles duplicados. Revisa y selecciona un arrendatario existente.']);
        return redirect()->route('contratos.privados.completion.show', $draft)->with('success', 'Arrendatario vinculado correctamente.');
    }

    public function success(ContractDraft $draft)
    {
        $this->checkDraft($draft);
        $draft->load('contrato.cliente', 'contrato.propiedad', 'contrato.inquilino');
        abort_unless($draft->status === ContractDraft::STATUS_PUBLISHED && $draft->contrato && $draft->contrato->fk_propiedad, 404);
        return view('contratos.privados.completed', ['contract' => $draft->contrato]);
    }

    private function checkDraft(ContractDraft $draft): void
    {
        abort_unless(in_array($draft->source, ['internal', 'laravel'], true) && $draft->purpose !== 'revision', 404);
        abort_if(in_array($draft->status, [ContractDraft::STATUS_CANCELLED, ContractDraft::STATUS_SUPERSEDED], true), 404);
    }
}
