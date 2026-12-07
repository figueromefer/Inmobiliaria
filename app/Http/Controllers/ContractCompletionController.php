<?php

namespace App\Http\Controllers;

use App\Models\Cliente;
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
