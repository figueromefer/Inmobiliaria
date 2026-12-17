@php
  $editing = isset($movimiento);
  $field = fn (string $name, $default = null) => old($name, $editing ? data_get($movimiento, $name) : $default);
@endphp

<x-app-layout>
  <x-slot name="header">
    <h2 class="font-semibold text-xl text-gray-800 leading-tight">
      {{ $editing ? __('Editar movimiento').' '.($movimiento->folio ?? '') : __('Nuevo movimiento') }}
    </h2>
  </x-slot>

  <div class="max-w-3xl mx-auto p-4">
    @if ($errors->any())
      <div class="mb-4 p-2 bg-red-100 border text-red-800 rounded">
        <ul class="list-disc ml-6">
          @foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach
        </ul>
      </div>
    @endif

    <form method="POST" action="{{ $editing ? route('movimientos.update', $movimiento) : route('movimientos.store') }}" enctype="multipart/form-data" class="grid gap-4">
      @csrf
      <input type="hidden" name="return_url" value="{{ old('return_url', request('return_url')) }}">
      @if($editing)
        @method('PUT')
      @endif

      {{-- Tipo de asignación --}}
      <div>
        <label class="block text-sm font-medium">Asignar movimiento a</label>
        <select id="asignado_a_tipo" name="asignado_a_tipo" class="mt-1 w-full border rounded px-3 py-2" required>
          <option value="cliente" @selected($field('asignado_a_tipo', 'cliente') === 'cliente')>Cliente</option>
          <option value="propiedad" @selected($field('asignado_a_tipo', 'cliente') === 'propiedad')>Propiedad</option>
          <option value="inquilino" @selected($field('asignado_a_tipo', 'cliente') === 'inquilino')>Inquilino</option>
        </select>
      </div>

      {{-- Cliente --}}
      <div data-assignment-panel="cliente">
        <label class="block text-sm font-medium">Cliente</label>
        <select id="cliente_id" name="cliente_id" class="js-searchable-select mt-1 w-full border rounded px-3 py-2">
          <option value="">— Selecciona —</option>
          @foreach ($clientes as $c)
            <option value="{{ $c->id }}" @selected($field('cliente_id', $clienteId ?? '') == $c->id)>{{ $c->nombre }}</option>
          @endforeach
        </select>
      </div>

      {{-- Concepto --}}
      <div>
        <label class="block text-sm font-medium">Concepto</label>
        <select name="concepto" class="mt-1 w-full border rounded px-3 py-2" required>
          <option value="">— Selecciona —</option>
          <option value="deposito" @selected($field('concepto') === 'deposito')>Depósito</option>
          <option value="renta" @selected($field('concepto') === 'renta')>Pago de renta</option>
          <option value="gasto" @selected($field('concepto') === 'gasto')>Gasto</option>
          <option value="gasto_cliente" @selected($field('concepto') === 'gasto_cliente')>Gasto cliente</option>
          <option value="pago_cliente" @selected($field('concepto') === 'pago_cliente')>Pago al cliente</option>
          <option value="pago_cliente_da" @selected($field('concepto') === 'pago_cliente_da')>Pago cliente a DA</option>
          <option value="iguala" @selected($field('concepto') === 'iguala')>Iguala / Comisión de administración</option>

        </select>
      </div>
      <p id="pago-cliente-da-info" @class(['hidden' => $field('concepto') !== 'pago_cliente_da', 'rounded bg-blue-50 p-2 text-sm text-blue-800'])>Este movimiento siempre afecta positivamente el saldo del cliente.</p>

      @php
        $linkedPeriod = $editing ? $movimiento->periodoPago : null;
        $paymentMode = old('periodo_pago_modo', $linkedPeriod ? ($linkedPeriod->reporte_entrega_id ? 'reporte' : 'periodo') : 'sin_asignar');
      @endphp
      <div id="periodo-pago-panel" style="display:{{ $field('concepto') === 'pago_cliente' ? 'block' : 'none' }}">
        <label class="block text-sm font-medium">Periodo que liquida el pago</label>
        <select id="periodo_pago_modo" name="periodo_pago_modo" class="mt-1 w-full border rounded px-3 py-2">
          <option value="sin_asignar" @selected($paymentMode === 'sin_asignar')>Sin asignar — revisar después</option>
          <option value="reporte" @selected($paymentMode === 'reporte')>Reporte entregado</option>
          <option value="periodo" @selected($paymentMode === 'periodo')>Periodo específico</option>
        </select>
        <div id="periodo-reporte-panel">
          <label>Reporte entregado</label>
          <select name="reporte_entrega_id" id="reporte_entrega_id" class="mt-1 w-full border rounded px-3 py-2">
            <option value="">Selecciona un reporte</option>
            @foreach($reportesPago as $r)
              <option value="{{ $r->id }}" data-cliente="{{ $r->cliente_id }}" data-saldo="{{ $r->saldo_disponible_cierre }}" @selected(old('reporte_entrega_id', $linkedPeriod?->reporte_entrega_id) == $r->id)>{{ $r->mes_referencia }} — cliente #{{ $r->cliente_id }}{{ $r->saldo_disponible_cierre !== null ? ' — saldo $'.number_format((float)$r->saldo_disponible_cierre, 2) : ' — saldo requiere confirmación' }}</option>
            @endforeach
          </select>
        </div>
        <div id="periodo-mes-panel">
          <label>Mes que liquida</label>
          <input type="month" name="periodo_pago_mes" value="{{ old('periodo_pago_mes', $linkedPeriod?->mes_referencia) }}" class="mt-1 w-full border rounded px-3 py-2">
          @if($periodosPago->isNotEmpty())<p>Periodos registrados: @foreach($periodosPago as $period) {{ $period->mes_referencia }} (cliente #{{ $period->cliente_id }}: {{ $period->resumen_liquidacion['estado'] }}@if($period->resumen_liquidacion['pendiente'] !== null), pendiente ${{ number_format($period->resumen_liquidacion['pendiente'], 2) }}, excedente ${{ number_format($period->resumen_liquidacion['excedente'], 2) }}@endif){{ !$loop->last ? ' ·' : '' }} @endforeach</p>@endif
        </div>
        <div id="periodo-saldo-panel">
          <label>Saldo pendiente confirmado del periodo</label>
          <input type="number" min="0" step="0.01" name="periodo_pago_saldo" value="{{ old('periodo_pago_saldo') }}" class="mt-1 w-full border rounded px-3 py-2">
          <p>Solo para un periodo nuevo sin saldo numérico guardado: confirma el saldo pendiente actual antes de este pago, considerando los pagos ya registrados. No se calcula a partir de notas ni de la fecha del pago.</p>
        </div>
      </div>

      {{-- Propiedad --}}
      <div data-assignment-panel="propiedad">
        <label class="block text-sm font-medium">Propiedad</label>
        <select id="propiedad_id" name="propiedad_id" class="js-searchable-select mt-1 w-full border rounded px-3 py-2">
          <option value="">— Selecciona —</option>
          @foreach ($propiedades as $p)
            <option value="{{ $p->id }}" @selected($field('propiedad_id') == $p->id)>
              {{ $p->alias ?: $p->domicilio ?: 'Propiedad #'.$p->id }}{{ $p->cliente ? ' — '.$p->cliente->nombre : '' }}
            </option>
          @endforeach
        </select>
      </div>

      {{-- Inquilino --}}
      <div data-assignment-panel="inquilino">
        <label class="block text-sm font-medium">Inquilino</label>
        <select id="inquilino_id" name="inquilino_id" class="js-searchable-select mt-1 w-full border rounded px-3 py-2">
          <option value="">— Selecciona —</option>
          @foreach ($inquilinos as $inquilino)
            <option value="{{ $inquilino->id }}" @selected($field('inquilino_id') == $inquilino->id)>
              {{ $inquilino->nombre }}{{ $inquilino->correo ? ' — '.$inquilino->correo : '' }}{{ $inquilino->telefono ? ' — '.$inquilino->telefono : '' }}
            </option>
          @endforeach
        </select>
        <p class="text-xs text-gray-500 mt-1">El sistema resolverá propiedad y cliente desde el contrato del inquilino.</p>
      </div>
      <p id="renta-vigente-preview" class="hidden rounded bg-blue-50 p-2 text-sm text-blue-800" aria-live="polite"></p>

      {{-- Periodo del movimiento --}}
      <div>
        <label id="fecha-movimiento-label" class="block text-sm font-medium">Periodo / fecha a la que corresponde</label>
        <input id="fecha" type="date" name="fecha" value="{{ $field('fecha', now()->toDateString()) instanceof \Carbon\CarbonInterface ? $field('fecha')->toDateString() : $field('fecha', now()->toDateString()) }}" class="mt-1 w-full border rounded px-3 py-2" required>
      </div>

      {{-- Estado financiero --}}
      <div>
        <label class="block text-sm font-medium">Estado de pago</label>
        <select id="estado_pago" name="estado_pago" class="mt-1 w-full border rounded px-3 py-2" required>
          <option value="pendiente" @selected($field('estado_pago', 'liquidado') === 'pendiente')>Pendiente</option>
          <option value="liquidado" @selected($field('estado_pago', 'liquidado') === 'liquidado')>Liquidado</option>
          <option value="cancelado" @selected($field('estado_pago', 'liquidado') === 'cancelado')>Cancelado</option>
        </select>
      </div>

      <div id="fecha_liquidacion_wrap">
        <label class="block text-sm font-medium">Fecha de liquidación</label>
        <input id="fecha_liquidacion" type="date" name="fecha_liquidacion" value="{{ $field('fecha_liquidacion') instanceof \Carbon\CarbonInterface ? $field('fecha_liquidacion')->toDateString() : $field('fecha_liquidacion') }}" class="mt-1 w-full border rounded px-3 py-2">
        <p class="text-xs text-gray-500 mt-1">Si se deja vacía en estado liquidado, se usará la fecha del movimiento.</p>
      </div>

      <div id="afecta_saldo_cliente_wrap" data-balance-impact-locked="{{ in_array($field('concepto'), ['renta', 'pago_cliente_da'], true) ? 'true' : 'false' }}" class="{{ in_array($field('concepto'), ['renta', 'pago_cliente_da'], true) ? 'hidden' : '' }}">
      <label class="inline-flex items-center gap-2">
        <input type="hidden" name="afecta_saldo_cliente" value="0">
        <input type="checkbox" name="afecta_saldo_cliente" value="1" class="rounded border-gray-300" @checked((bool) $field('afecta_saldo_cliente', true))>
        <span class="text-sm font-medium">Afecta saldo del cliente</span>
      </label>
      </div>
      <p id="renta-saldo-info" class="hidden rounded bg-blue-50 p-2 text-sm text-blue-800">Efectivo: afecta saldo del cliente. Transferencia: se registra como informativa y no afecta saldo.</p>

      {{-- Importe --}}
      <div>
        <label class="block text-sm font-medium">Importe</label>
        <input type="text" inputmode="decimal" name="importe" value="{{ $field('importe') }}" class="js-money-input mt-1 w-full border rounded px-3 py-2" required>
      </div>

      {{-- Forma de pago --}}
      <div>
        <label class="block text-sm font-medium">Forma de pago</label>
        <select name="forma_pago" class="mt-1 w-full border rounded px-3 py-2" required>
          <option value="">— Selecciona —</option>
          <option value="efectivo" @selected($field('forma_pago') === 'efectivo')>Efectivo</option>
          <option value="transferencia" @selected($field('forma_pago') === 'transferencia')>Transferencia</option>
        </select>
      </div>

      {{-- Notas --}}
      <div>
        <label class="block text-sm font-medium">Notas</label>
        <textarea name="notas" rows="3" class="mt-1 w-full border rounded px-3 py-2">{{ old('notas', $editing ? $movimiento->notas_visibles : null) }}</textarea>
      </div>

      {{-- Comprobante --}}
    <div class="mb-4">
        <label class="block text-sm font-medium text-gray-700" for="comprobante">
            Comprobante (opcional)
        </label>
        <input type="file" name="comprobante" id="comprobante"
            class="form-input mt-1 block w-full rounded-md shadow-sm border-gray-300"
            accept="image/jpeg,image/png,application/pdf">
        <p class="mt-1 text-sm text-gray-500">Formatos permitidos: PDF, JPG y PNG. Tamaño máximo: 50 MB.</p>
        @error('comprobante')
            <p class="text-red-500 text-sm mt-1">{{ $message }}</p>
        @enderror
    </div>

      @if($editing && $movimiento->comprobante)
        <p class="text-sm text-gray-600 -mt-3">
          Comprobante actual:
          <a href="{{ route('movimientos.comprobante', $movimiento) }}" target="_blank" rel="noopener noreferrer" class="text-blue-600 underline">ver archivo</a>.
          Déjalo vacío para conservarlo.
        </p>
      @endif

      <div class="flex gap-2">
        <button class="border rounded px-4 py-2">{{ $editing ? 'Guardar cambios' : 'Guardar' }}</button>
        <a href="{{ \App\Support\LocalListReturn::url(request('return_url'), 'movimientos.index', $editing ? 'movimiento-'.$movimiento->id : null) }}" class="border rounded px-4 py-2">Cancelar</a>
      </div>
    </form>
  </div>

  <script>
document.addEventListener('DOMContentLoaded', () => {
  const selAsignado  = document.getElementById('asignado_a_tipo');
  const selCliente   = document.getElementById('cliente_id');
  const selProp      = document.getElementById('propiedad_id');
  const selInquilino = document.getElementById('inquilino_id');
  const selConcepto  = document.querySelector('select[name="concepto"]');
  const selFormaPago = document.querySelector('select[name="forma_pago"]');
  const selEstadoPago = document.getElementById('estado_pago');
  const fechaLiquidacionWrap = document.getElementById('fecha_liquidacion_wrap');
  const fechaLiquidacion = document.getElementById('fecha_liquidacion');
  const rentaPreview = document.getElementById('renta-vigente-preview');
  const fecha = document.getElementById('fecha');
  const afectaSaldoWrap = document.getElementById('afecta_saldo_cliente_wrap');
  const rentaSaldoInfo = document.getElementById('renta-saldo-info');
  const pagoClienteDaInfo = document.getElementById('pago-cliente-da-info');
  const periodoPanel = document.getElementById('periodo-pago-panel');
  const periodoModo = document.getElementById('periodo_pago_modo');
  function togglePeriodoPago() {
    const active = selConcepto.value === 'pago_cliente';
    document.getElementById('fecha-movimiento-label').textContent = active ? 'Fecha del pago' : 'Periodo / fecha a la que corresponde';
    periodoPanel.style.display = active ? 'block' : 'none';
    document.getElementById('periodo-reporte-panel').style.display = active && periodoModo.value === 'reporte' ? 'block' : 'none';
    document.getElementById('periodo-mes-panel').style.display = active && periodoModo.value === 'periodo' ? 'block' : 'none';
    document.getElementById('periodo-saldo-panel').style.display = active && periodoModo.value !== 'sin_asignar' ? 'block' : 'none';
    periodoModo.disabled = !active;
  }
  periodoModo.addEventListener('change', togglePeriodoPago);


  function actualizarRentaVigente() {
    const esRenta = selConcepto.value === 'renta';
    const asignacion = selAsignado.value;
    const esPropiedad = asignacion === 'propiedad';
    const esInquilino = asignacion === 'inquilino';
    const id = esPropiedad ? selProp.value : (esInquilino ? selInquilino.value : '');
    rentaPreview.classList.toggle('hidden', !esRenta || (!esPropiedad && !esInquilino));
    if (!esRenta || (!esPropiedad && !esInquilino)) {
      rentaPreview.textContent = '';
      return;
    }
    if (!id) {
      rentaPreview.textContent = 'No se encontró una renta vigente para esta propiedad.';
      return;
    }
    rentaPreview.textContent = 'Consultando renta mensual según contrato vigente…';
    const baseUrl = esPropiedad ? '{{ url('/movimientos/propiedades') }}' : '{{ url('/movimientos/inquilinos') }}';
    const query = new URLSearchParams({ fecha: fecha.value || '' });
    fetch(`${baseUrl}/${encodeURIComponent(id)}/renta-vigente?${query.toString()}`, { headers: { Accept: 'application/json' } })
      .then(response => response.ok ? response.json() : Promise.reject())
      .then(data => {
        rentaPreview.textContent = data.monto_mensual === null
          ? 'No se encontró una renta vigente para esta propiedad.'
          : `Renta mensual según contrato vigente: $${Number(data.monto_mensual).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
      })
      .catch(() => { rentaPreview.textContent = 'No se encontró una renta vigente para esta propiedad.'; });
  }

  function setSelectEnabled(select, enabled) {
    if (!select) return;

    if (enabled) {
      select.removeAttribute('disabled');
      if (select.tomselect) select.tomselect.enable();
    } else {
      select.setAttribute('disabled', 'disabled');
      if (select.tomselect) select.tomselect.disable();
    }
  }

  function toggleAssignmentPanels() {
    const selected = selAsignado.value || 'cliente';

    document.querySelectorAll('[data-assignment-panel]').forEach(panel => {
      const visible = panel.dataset.assignmentPanel === selected;
      panel.classList.toggle('hidden', !visible);
    });

    setSelectEnabled(selCliente, selected === 'cliente');
    setSelectEnabled(selProp, selected === 'propiedad');
    setSelectEnabled(selInquilino, selected === 'inquilino');
  }

  function toggleFieldsByConcept(value) {
    const esGastoProp    = (value === 'gasto');

    // Forma de pago: forzar EFECTIVO solo en gasto / gasto_cliente / iguala
    if (esGastoProp || value === 'gasto_cliente' || value === 'iguala') {
        if (selFormaPago) {
        selFormaPago.value = 'efectivo';
        selFormaPago.setAttribute('disabled', 'disabled');
        }
    } else {
        if (selFormaPago) selFormaPago.removeAttribute('disabled');
    }
    const esRenta = value === 'renta';
    afectaSaldoWrap.classList.toggle('hidden', esRenta || value === 'pago_cliente_da');
    rentaSaldoInfo.classList.toggle('hidden', !esRenta);
    pagoClienteDaInfo.classList.toggle('hidden', value !== 'pago_cliente_da');
    }


  selAsignado.addEventListener('change', () => {
    toggleAssignmentPanels();
    actualizarRentaVigente();
  });

  selConcepto.addEventListener('change', e => {
    toggleFieldsByConcept(e.target.value);
    togglePeriodoPago();
    actualizarRentaVigente();
  });
  selProp.addEventListener('change', actualizarRentaVigente);
  selInquilino.addEventListener('change', actualizarRentaVigente);
  fecha.addEventListener('change', actualizarRentaVigente);
  document.addEventListener('searchable-selects:ready', () => {
    selProp.tomselect?.on('change', actualizarRentaVigente);
    selInquilino.tomselect?.on('change', actualizarRentaVigente);
  });

  function togglePaymentFields() {
    const liquidado = selEstadoPago.value === 'liquidado';
    fechaLiquidacionWrap.classList.toggle('hidden', !liquidado);

    if (liquidado) {
      fechaLiquidacion.removeAttribute('disabled');
    } else {
      fechaLiquidacion.value = '';
      fechaLiquidacion.setAttribute('disabled', 'disabled');
    }
  }

  selEstadoPago.addEventListener('change', togglePaymentFields);

  // Estado inicial
  toggleAssignmentPanels();
  toggleFieldsByConcept(selConcepto.value);
  togglePeriodoPago();
  actualizarRentaVigente();
  togglePaymentFields();
});
</script>

</x-app-layout>
