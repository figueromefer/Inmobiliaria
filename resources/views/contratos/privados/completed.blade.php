<x-app-layout>
    @include('contratos.privados._completion_button_styles')
    <x-slot name="header"><h2 class="font-semibold text-xl">Contrato finalizado</h2></x-slot>
    <div class="max-w-3xl mx-auto py-8"><div class="bg-white rounded shadow p-6 space-y-4"><h3 class="text-xl font-bold text-green-800">Contrato finalizado</h3><p>El contrato quedó publicado y vinculado correctamente.</p><dl class="space-y-2"><div><dt class="font-bold">Folio</dt><dd>#{{ $contract->id }}</dd></div><div><dt class="font-bold">Cliente</dt><dd>{{ $contract->cliente?->nombre }}</dd></div><div><dt class="font-bold">Propiedad</dt><dd>{{ $contract->propiedad?->alias }}</dd></div><div><dt class="font-bold">Vigencia</dt><dd>{{ $contract->fecha_inicio?->format('d/m/Y') ?? '—' }} a {{ $contract->fecha_fin?->format('d/m/Y') ?? '—' }}</dd></div></dl><a href="{{ route('contratos.show', $contract) }}" class="contract-completion-cta">Ver contrato</a></div></div>
</x-app-layout>
