<x-app-layout>
    @include('contratos.privados._completion_button_styles')
    <x-slot name="header"><h2 class="font-semibold text-xl">Finalizar contrato</h2></x-slot>
    <div class="max-w-4xl mx-auto py-6 space-y-5">
        <nav aria-label="Progreso del contrato" class="bg-white rounded shadow p-4 text-sm font-semibold">1. Datos del contrato ✓ &nbsp; → &nbsp; 2. Documento {{ $generated ? 'generado ✓' : 'pendiente' }} &nbsp; → &nbsp; 3. Vincular y revisar &nbsp; → &nbsp; 4. Publicar contrato</nav>
        @if($generated)
            <div class="rounded border border-amber-300 bg-amber-50 p-5"><h3 class="font-bold text-lg">Documento generado correctamente.</h3><p>El contrato todavía no está finalizado. Para que quede registrado y vinculado a la propiedad, falta completar el último paso.</p></div>
        @elseif($olderGenerated)
            <div class="rounded border border-amber-300 bg-amber-50 p-5">Existe un documento generado para una versión anterior. El contrato aún no está finalizado; se generará un documento con los datos actuales al finalizar.</div>
        @else
            <div class="rounded border border-blue-200 bg-blue-50 p-5">Revisa los datos. Al finalizar se generará el documento y se registrará el contrato.</div>
        @endif
        @if(session('success'))<p class="bg-green-50 p-3">{{ session('success') }}</p>@endif
        @if(session('document_review_required'))
            <div class="rounded border border-red-300 bg-red-50 p-4" role="alert"><h3 class="font-bold">{{ session('document_changed_after_review') ? 'El documento fue modificado después de la última revisión.' : 'Debes confirmar la revisión del documento.' }}</h3><p>Antes de publicar debes revisar nuevamente el documento en Drive y confirmar que ésta es la versión final.</p></div>
        @endif
        @if(session('generation_error'))<p class="bg-red-50 p-3">{{ session('generation_error') }}</p>@endif
        @if($errors->any())<div class="bg-red-50 p-3" role="alert">{{ $errors->first() }}</div>@endif
        <section class="bg-white rounded shadow p-5 space-y-4">
            <h3 class="font-bold text-lg">1. Cliente</h3>
            @if($draft->cliente)
                <p>{{ $draft->cliente->nombre }}</p>
            @else
                <p>Selecciona el cliente que corresponde al contrato.</p>
                <form method="GET" class="flex gap-2"><label for="cliente" class="sr-only">Buscar cliente</label><input id="cliente" name="cliente" value="{{ $query }}" class="rounded border-gray-300" placeholder="Nombre del cliente"><button class="bg-gray-700 text-white rounded px-4 py-2">Buscar</button></form>
                @foreach($clients as $client)
                    <form method="POST" action="{{ route('contratos.privados.completion.link', $draft) }}" class="flex justify-between items-center border-t py-2">@csrf<input type="hidden" name="entity" value="cliente"><input type="hidden" name="entity_id" value="{{ $client->pk_cliente }}"><input type="hidden" name="expected_version_id" value="{{ $draft->current_version_id }}"><span>{{ $client->nombre }}</span><button class="contract-completion-cta">Seleccionar cliente</button></form>
                @endforeach
            @endif
        </section>
        <section class="bg-white rounded shadow p-5 space-y-4">
            <h3 class="font-bold text-lg">2. Propiedad</h3>
            <p>Domicilio del contrato: {{ data_get($draft->currentVersion->canonical_payload, 'leased_property.address') ?: 'No indicado' }}</p>
            @if(!$draft->cliente_id)<p>Selecciona primero el cliente.</p>
            @elseif($draft->propiedad && (int) $draft->propiedad->fk_cliente === (int) $draft->cliente_id)<p>{{ $draft->propiedad->alias }} — {{ $draft->propiedad->domicilio }}</p>
            @else
                @if($suggested)<p class="bg-blue-50 p-3">Propiedad sugerida: <strong>{{ $suggested->alias }}</strong>. Confirma que corresponde al domicilio antes de seleccionarla.</p>@endif
                <form method="POST" action="{{ route('contratos.privados.completion.link', $draft) }}" class="space-y-3">@csrf<input type="hidden" name="entity" value="propiedad"><input type="hidden" name="expected_version_id" value="{{ $draft->current_version_id }}"><label for="property" class="block font-medium">Selecciona una propiedad del cliente</label><select id="property" name="entity_id" required class="w-full rounded border-gray-300"><option value="">Selecciona una propiedad</option>@foreach($properties as $property)<option value="{{ $property->pk_propiedad }}">{{ $property->alias }} — {{ $property->domicilio }}</option>@endforeach</select><button class="contract-completion-cta">Confirmar propiedad</button></form>
                @if($properties->isEmpty())<p>Este cliente no tiene propiedades disponibles. Registra la propiedad antes de continuar.</p>@endif
            @endif
        </section>
        <section class="bg-white rounded shadow p-5 space-y-4">
            <h3 class="font-bold text-lg">3. Arrendatario</h3>
            <p>En el contrato: {{ $tenantName ?: 'No indicado' }} · {{ data_get($draft->currentVersion->canonical_payload, 'lessee.person.email') ?: 'Sin correo' }} · {{ data_get($draft->currentVersion->canonical_payload, 'lessee.person.phone') ?: 'Sin teléfono' }}</p>
            @if($draft->inquilino)
                <p>Arrendatario vinculado: {{ $draft->inquilino->nombre }}</p>
            @else
                <p>Selecciona el arrendatario correspondiente.</p>
                <form method="GET" class="flex gap-2"><label for="inquilino">Buscar arrendatario</label><input id="inquilino" name="inquilino" value="{{ $tenantQuery }}" class="rounded border-gray-300" placeholder="Nombre, correo o teléfono"><button class="contract-completion-cta">Buscar</button></form>
                @foreach($tenants as $tenant)
                    <form method="POST" action="{{ route('contratos.privados.completion.link', $draft) }}" class="flex justify-between items-center border-t py-2">@csrf<input type="hidden" name="entity" value="inquilino"><input type="hidden" name="entity_id" value="{{ $tenant->id }}"><input type="hidden" name="expected_version_id" value="{{ $draft->current_version_id }}"><span>{{ $tenant->nombre }} · {{ $tenant->correo ?: 'Sin correo' }} · {{ $tenant->telefono ?: 'Sin teléfono' }}</span><button class="contract-completion-cta">Seleccionar arrendatario</button></form>
                @endforeach
                @if($tenants->isEmpty() && $draft->requiresTenantLink())
                    <form method="POST" action="{{ route('contratos.privados.completion.tenant.create', $draft) }}" class="space-y-3">
                        @csrf
                        <input type="hidden" name="expected_version_id" value="{{ $draft->current_version_id }}">
                        <p>Revisa y corrige los datos antes de crear el registro. Estas correcciones solo afectan al registro del arrendatario.</p>
                        @foreach(['nombre' => ['Nombre', 'full_name'], 'nacionalidad' => ['Nacionalidad', 'nationality'], 'domicilio' => ['Domicilio', 'address'], 'telefono' => ['Teléfono', 'phone'], 'correo' => ['Correo', 'email']] as $field => [$label, $key])
                            @php $value = data_get($draft->currentVersion->canonical_payload, 'lessee.person.'.$key); if ($field === 'nombre' && ! $value) $value = data_get($draft->currentVersion->canonical_payload, 'lessee.person.legal_name'); if (trim((string) $value) === '-') $value = null; @endphp
                            <label class="block">{{ $label }} <input name="{{ $field }}" value="{{ old($field, $value) }}" class="w-full rounded border-gray-300" {{ $field === 'nombre' ? 'required' : '' }}></label>
                        @endforeach
                        <button class="contract-completion-cta" type="submit">Crear arrendatario con los datos del contrato</button>
                    </form>
                @endif
            @endif
        </section>
        <section class="bg-white rounded shadow p-5 space-y-3"><h3 class="font-bold text-lg">4. Revisar y publicar</h3>
            <p>Vigencia: {{ data_get($draft->currentVersion->canonical_payload, 'term.start_date') ?: 'Pendiente' }} a {{ data_get($draft->currentVersion->canonical_payload, 'term.end_date') ?: 'Pendiente' }}</p>
            @if($plan['status'] !== 'ready')<p>Completa o revisa estos datos antes de continuar:</p><ul class="list-disc pl-5">@foreach(array_merge($plan['missing_fields'], $plan['reasons']) as $field)<li>{{ $field }}</li>@endforeach</ul>@php
                $missing = $plan['missing_fields'][0] ?? '';
                $missingStep = match (true) {
                    str_starts_with($missing, 'arrendador:') || str_starts_with($missing, 'representante arrendador:') => 'arrendador',
                    str_starts_with($missing, 'arrendatario:') || str_starts_with($missing, 'representante arrendatario:') => 'arrendatario',
                    str_starts_with($missing, 'tercero/fiador:') => 'tercero',
                    str_starts_with($missing, 'garantía:') => 'garantia',
                    str_starts_with($missing, 'transferencia:') => 'pago',
                    in_array($missing, ['inicio de vigencia', 'fin de vigencia', 'vigencia', 'días de pago', 'renta total', 'renta mensual', 'depósito en garantía'], true) => 'vigencia',
                    $missing === 'uso del inmueble' || $plan['status'] === 'requires_review' => 'uso',
                    $missing === 'mantenimiento: pagador' => 'mantenimiento',
                    default => 'generales',
                };
            @endphp<a class="text-blue-700 underline" href="{{ route('contratos.borradores.wizard.show', [$draft, $missingStep]) }}">Revisar datos del contrato</a>@endif
            @if(session('document_review_required'))
                <a class="contract-completion-cta" href="{{ route('contratos.borradores.document-preview', $draft) }}">Revisar y confirmar documento nuevamente</a>
            @elseif($plan['status'] === 'ready' && $reviewed && $draft->cliente && $draft->propiedad && (! $draft->requiresTenantLink() || $draft->inquilino_id) && (int) $draft->propiedad->fk_cliente === (int) $draft->cliente_id)
                <form method="POST" action="{{ route('contratos.privados.finalize', $draft) }}">@csrf<input type="hidden" name="expected_version_id" value="{{ $draft->current_version_id }}"><button class="contract-completion-cta" type="submit">Finalizar y publicar contrato</button></form>
            @else<p class="text-amber-800">Completa los datos indicados y confirma la revisión del documento para finalizar.</p><a class="text-blue-700 underline" href="{{ route('contratos.borradores.document-preview', $draft) }}">Revisar documento en Drive</a>@endif
        </section>
    </div>
</x-app-layout>
