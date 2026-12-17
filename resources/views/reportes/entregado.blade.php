<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl">Reporte cerrado / entregado</h2></x-slot>
    <div class="max-w-7xl mx-auto p-4 space-y-4">
        @if(!empty($desgloseActual))
          <section aria-label="Estado actual de pagos atribuidos" class="space-y-1">
            <h3 class="font-semibold">Estado actual de pagos atribuidos</h3>
            <p>Saldo anterior: ${{ number_format($desgloseActual['saldo_anterior'], 2) }}</p>
            <p>Pago aplicado a saldo anterior: -${{ number_format($desgloseActual['pagos_anteriores'], 2) }}</p>
            <p>Saldo anterior pendiente: ${{ number_format($desgloseActual['saldo_anterior_pendiente'], 2) }}</p>
            <p>Generado en el periodo: ${{ number_format($desgloseActual['resultado_generado'], 2) }}</p>
            <p>Pagos aplicados al periodo: -${{ number_format($desgloseActual['pagos_actual'], 2) }}</p>
            <p>Saldo pendiente total atribuido: ${{ number_format($desgloseActual['saldo_total'], 2) }}</p>
            <p>El cálculo considera pagos asignados aprobados; los pagos históricos sin asignar se mantienen separados.</p>
          </section>
        @endif
        @if(!empty($liquidacion))
          @if($liquidacion['estado'] === 'requiere revisión')<p role="alert">La liquidación requiere revisión: cambiaron pagos incluidos en el saldo de referencia.</p>@else
          <p>Liquidación: {{ ucfirst($liquidacion['estado']) }} · Saldo de referencia ${{ number_format($liquidacion['saldo'], 2) }} · Pagado ${{ number_format($liquidacion['pagado'], 2) }} · Pendiente ${{ number_format($liquidacion['pendiente'], 2) }} · Excedente ${{ number_format($liquidacion['excedente'], 2) }}. Solo incluye pagos asignados, aprobados y liquidados.</p>@endif
        @endif
        @if(isset($errors) && $errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
        <p>Mes de referencia: {{ $mes }} · Periodo de movimientos: {{ $entrega->fecha_desde->format('d/m/Y') }} a {{ $entrega->fecha_hasta->format('d/m/Y') }} · Entregado el {{ $entrega->cerrado_at->format('d/m/Y H:i') }}</p>
        <a href="{{ route('reportes.mensual.pdf', ['cliente_id' => $clienteId, 'mes' => $mes]) }}" target="_blank" style="color:#1d4ed8;text-decoration:underline">Exportar PDF</a>
        <a href="{{ route('reportes.mensual.anexos', ['cliente_id' => $clienteId, 'mes' => $mes]) }}" style="color:#1d4ed8;text-decoration:underline">Descargar reporte con anexos</a>
        @if(auth()->user()->isAdmin())
            <form method="POST" action="{{ route('reportes.mensual.reabrir', $entrega) }}" onsubmit="return confirm('¿Reabrir este reporte? Sus movimientos podrán modificarse si no están incluidos en otro reporte cerrado.');">@csrf<button style="background:#1f2937;color:white;padding:10px 16px;border-radius:6px">Reabrir reporte</button></form>
        @endif
        <a href="{{ route('reportes.mensual') }}" style="color:#1d4ed8;text-decoration:underline">Consultar otro reporte</a>
        <p>El reporte entregado permanece sin cambios:</p>
        <iframe title="Reporte entregado" sandbox srcdoc="{{ $entrega->html_snapshot }}" style="width:100%;height:1000px;border:1px solid #ccc"></iframe>
    </div>
</x-app-layout>
