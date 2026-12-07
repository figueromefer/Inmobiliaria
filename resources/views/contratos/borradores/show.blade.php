<x-app-layout>
    <style>
        .client-link-button { align-items:center; background-color:#a16207; border:1px solid #854d0e; border-radius:.5rem; color:#fff; cursor:pointer; display:inline-flex; font-weight:700; line-height:1.25; padding:.625rem 1rem; text-decoration:none; }
        .client-link-button:hover { background-color:#854d0e; color:#fff; }
        .client-link-button-secondary { align-items:center; background-color:#1d4ed8; border:1px solid #1e40af; border-radius:.5rem; color:#fff; cursor:pointer; display:inline-flex; font-weight:700; line-height:1.25; padding:.625rem 1rem; text-decoration:none; }
        .client-link-button-secondary:hover { background-color:#1e40af; color:#fff; }
        .client-link-button:disabled, .client-link-button-secondary:disabled { cursor:not-allowed; opacity:.6; }
        .contract-prepare-button { align-items:center; background-color:#4f46e5; border:1px solid #3730a3; border-radius:.5rem; color:#fff; display:inline-flex; font-weight:700; line-height:1.25; padding:.625rem 1rem; text-decoration:none; }
        .contract-prepare-button:hover { background-color:#3730a3; color:#fff; }
        .contract-delete-button { display:inline-flex; align-items:center; justify-content:center; padding:.5rem 1rem; border:1px solid #b91c1c; border-radius:.5rem; background-color:#b91c1c; color:#ffffff; font-weight:700; line-height:1.25; text-decoration:none; cursor:pointer; }
        .contract-delete-button:hover { background-color:#991b1b; color:#ffffff; }
        .contract-delete-button:focus-visible { outline:3px solid #991b1b; outline-offset:2px; }
        .contract-delete-button:disabled { opacity:.6; cursor:not-allowed; }
    </style>
    @php
        $statusLabels = ['draft' => 'En captura', 'submitted' => 'Enviada'];
        $isEditablePublicRequest = $draft->source === 'public_form' && $draft->publicRequest && $draft->status === \App\Models\ContractDraft::STATUS_DRAFT && !$draft->publicRequest->submitted_at && !$draft->publicRequest->revoked_at;
        $canDelete = $draft->status === \App\Models\ContractDraft::STATUS_DRAFT && $draft->contrato_id === null && $draft->source !== 'public_form' && $draft->finalization_key === null;
    @endphp
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div><h2 class="font-semibold text-xl text-gray-800">Borrador #{{ $draft->id }}</h2><p class="text-sm text-gray-500">Estado: {{ $statusLabels[$draft->status] ?? ucfirst($draft->status) }}</p></div>
            <div class="flex flex-wrap items-center gap-3">
                <div><a href="{{ route('contratos.borradores.wizard.show', [$draft, 'generales']) }}" class="bg-blue-600 hover:bg-blue-700 text-white font-bold py-2 px-4 rounded-lg">Continuar captura</a><p class="mt-1 text-center text-xs text-gray-500">{{ in_array($draft->source, ['laravel', 'internal'], true) ? 'Seguir editando datos' : 'Edición interna' }}</p></div>
                <div><a href="{{ route('contratos.borradores.document-preview', $draft) }}" class="contract-prepare-button">{{ $draft->purpose === 'revision' ? 'Revisar y publicar cambios' : 'Preparar contrato' }}</a><p class="mt-1 text-center text-xs text-gray-500">{{ $draft->purpose === 'revision' ? 'Los vínculos y cambios se aplicarán al contrato definitivo al publicar.' : 'Revisar y generar documento' }}</p></div>
                <a href="{{ route('contratos.borradores.index') }}" class="bg-gray-500 hover:bg-gray-700 text-white font-bold py-2 px-4 rounded-lg">Volver</a>
                @can('delete-anything')
                    @if($canDelete)
                        <form method="POST" action="{{ route('contratos.borradores.destroy', $draft) }}" onsubmit="return confirm('¿Eliminar este borrador? Esta acción no se puede deshacer.');">
                            @csrf @method('DELETE')
                            <button type="submit" class="contract-delete-button">Eliminar borrador</button>
                        </form>
                    @endif
                @endcan
            </div>
        </div>
    </x-slot>
    @php($payload = $draft->currentVersion->canonical_payload)
    <div class="max-w-6xl mx-auto mt-6 space-y-5">
        @if(!$draft->contrato_id && $draft->purpose !== 'revision' && in_array($draft->source, ['internal', 'laravel'], true) && $draft->versions->contains(fn ($version) => $version->documentVersions->contains('status', 'generated')))
            <div class="rounded border border-amber-300 bg-amber-50 p-4"><strong>Contrato pendiente de finalizar.</strong> Este contrato tiene documento generado, pero todavía no está finalizado. <a class="contract-prepare-button ml-2" href="{{ route('contratos.privados.completion.show', $draft) }}">Continuar y finalizar</a></div>
        @endif

        @if(in_array($draft->source, ['laravel', 'internal'], true))
            <div class="rounded-lg border border-indigo-200 bg-indigo-50 p-4 text-sm text-indigo-950">{{ $draft->purpose === 'revision' ? 'Al publicar se generará una nueva versión del documento y los cambios se aplicarán al contrato definitivo.' : 'Cuando hayas terminado la captura, revisa la información y prepara el contrato para generación.' }}</div>
        @endif
        <div class="bg-white rounded-lg shadow p-5 grid gap-3 md:grid-cols-3 text-sm"><div><span class="text-gray-500">Versión actual</span><div class="font-semibold">{{ $draft->currentVersion->draft_version }}</div></div><div><span class="text-gray-500">Actor</span><div class="font-semibold">{{ $draft->currentVersion->createdBy?->name ?? '—' }}</div></div><div><span class="text-gray-500">Fecha</span><div class="font-semibold">{{ $draft->currentVersion->created_at->format('Y-m-d H:i') }}</div></div></div>
        @if($draft->publicRequest)
            <div class="bg-white rounded-lg shadow p-5 text-sm">
                <h3 class="font-semibold text-lg">Enlace del cliente</h3>
                <p class="mt-2 text-gray-600">Si el cliente perdió o cerró su enlace, puedes generar uno nuevo para que continúe con la solicitud.</p>
                <dl class="mt-3 grid gap-3 md:grid-cols-4"><div><dt class="text-gray-500">Estado</dt><dd>{{ $statusLabels[$draft->status] ?? ucfirst($draft->status) }}</dd></div><div><dt class="text-gray-500">Creada</dt><dd>{{ $draft->publicRequest->created_at?->format('Y-m-d H:i') ?? '—' }}</dd></div><div><dt class="text-gray-500">Expiración</dt><dd>{{ $draft->publicRequest->expires_at?->format('Y-m-d H:i') ?? '—' }}</dd></div><div><dt class="text-gray-500">Enviada</dt><dd>{{ $draft->publicRequest->submitted_at?->format('Y-m-d H:i') ?? '—' }}</dd></div></dl>
                @if($isEditablePublicRequest)
                    <form method="POST" action="{{ route('contratos.borradores.public-continuation-link.regenerate', $draft) }}" class="mt-4" onsubmit="return confirm('El enlace anterior dejará de funcionar. ¿Deseas generar uno nuevo?');">@csrf<button type="submit" class="client-link-button bg-amber-600 hover:bg-amber-700 text-white font-bold py-2 px-4 rounded-lg">Generar nuevo enlace para el cliente</button></form>
                @else
                    <p class="mt-4 rounded bg-gray-50 p-3 text-gray-600">Esta solicitud ya fue enviada y no admite un nuevo enlace de edición.</p>
                @endif
            </div>
        @endif
        @include('contratos.borradores._snapshot', ['payload' => $payload])
        @include('contratos.borradores._reconciliation', ['draft' => $draft, 'searches' => $searches, 'comparisons' => $comparisons])
        <div class="bg-white rounded-lg shadow p-5"><a href="{{ route('contratos.borradores.versions', $draft) }}" class="text-blue-600 underline font-medium">Ver historial de versiones</a></div>
    </div>
</x-app-layout>
