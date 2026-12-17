<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl">Reporte cerrado / entregado</h2></x-slot>
    <div class="max-w-7xl mx-auto p-4 space-y-4">
        <p>Mes: {{ $mes }} · Entregado: {{ $entrega->cerrado_at->format('d/m/Y H:i') }}</p>
        <a href="{{ route('reportes.mensual.pdf', ['cliente_id' => $clienteId, 'mes' => $mes]) }}" target="_blank" style="color:#1d4ed8;text-decoration:underline">Exportar PDF</a>
        <a href="{{ route('reportes.mensual.anexos', ['cliente_id' => $clienteId, 'mes' => $mes]) }}" style="color:#1d4ed8;text-decoration:underline">Descargar reporte con anexos</a>
        @if(auth()->user()->isAdmin())
            <form method="POST" action="{{ route('reportes.mensual.reabrir', $entrega) }}" onsubmit="return confirm('¿Reabrir este reporte? Sus movimientos podrán modificarse si no están incluidos en otro reporte cerrado.');">@csrf<button style="background:#1f2937;color:white;padding:10px 16px;border-radius:6px">Reabrir reporte</button></form>
        @endif
        <a href="{{ route('reportes.mensual') }}" style="color:#1d4ed8;text-decoration:underline">Consultar otro reporte</a>
        <iframe title="Reporte entregado" sandbox srcdoc="{{ $entrega->html_snapshot }}" style="width:100%;height:1000px;border:1px solid #ccc"></iframe>
    </div>
</x-app-layout>
