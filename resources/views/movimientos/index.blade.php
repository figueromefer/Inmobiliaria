<x-app-layout>
  <style>
    .movement-delete-button { display:inline-flex; align-items:center; justify-content:center; padding:.25rem .75rem; border:1px solid #dc2626; border-radius:.25rem; background-color:#dc2626; color:#fff; font-size:.75rem; font-weight:700; cursor:pointer; }
    .movement-delete-button:hover { background-color:#b91c1c; color:#fff; }
    .movement-delete-button:focus-visible { outline:3px solid #b91c1c; outline-offset:2px; }
    .movement-delete-button:disabled { opacity:.6; cursor:not-allowed; }
  </style>
  <x-slot name="header">
    <h2 class="font-semibold text-xl text-gray-800 leading-tight">
      {{ __('Movimientos') }}
    </h2>
  </x-slot>

  <div class="max-w-7xl mx-auto mt-6 bg-white lg:px-8 py-6">
    @if (session('ok'))
      <div class="mb-3 p-2 bg-green-100 border text-green-800 rounded">{{ session('ok') }}</div>
    @endif

    @if(session('payment_summary'))
      @php $payment = session('payment_summary'); @endphp
      @if($payment['estado'] === 'requiere revisión')<p role="alert">La liquidación requiere revisión: cambiaron pagos incluidos en el saldo de referencia.</p>@else
      <div role="status">Liquidación {{ $payment['estado'] }}: saldo ${{ number_format($payment['saldo'], 2) }}, pagado ${{ number_format($payment['pagado'], 2) }}, pendiente ${{ number_format($payment['pendiente'], 2) }}, excedente ${{ number_format($payment['excedente'], 2) }}. Solo pagos asignados, aprobados y liquidados.</div>@endif
    @endif

    @if (session('error'))
      <div class="mb-3 p-2 bg-red-100 border text-red-800 rounded">{{ session('error') }}</div>
    @endif

    <div class="flex justify-end">
        <a href="{{ route('movimientos.create') }}" class="bg-gray-800 hover:bg-gold-700 text-white font-bold py-2 px-4 rounded">+ Nuevo movimiento</a>
    </div>

    <div class="min-w-full divide-y divide-gray-200 mt-6 mb-6">
      <form method="GET" action="{{ route('movimientos.index') }}" class="flex gap-2" data-live-search>
        <input type="hidden" name="sort" value="{{ $sort }}">
        <input type="hidden" name="dir" value="{{ $dir }}">
        <div>
          <label class="block text-sm font-medium">Buscar</label>
          <input type="text" name="q" value="{{ $q }}" class="mt-1 border rounded px-3 py-2" placeholder="Folio, cliente, propiedad, concepto, estatus" data-live-search-input>
        </div>
        <div>
          <label class="block text-sm font-medium">Por página</label>
          <select name="perPage" class="mt-1 border rounded px-3 py-2">
            @foreach([10,15,25,50,100] as $pp)
              <option value="{{ $pp }}" @selected($perPage==$pp)>{{ $pp }}</option>
            @endforeach
          </select>
        </div>
        <div class="self-end vertical-middle">
          <button class="inline-flex items-center bg-gray-800 hover:bg-gold-700 text-white font-bold py-2 px-4 rounded">Aplicar</button>
          <a href="{{ route('movimientos.index') }}" class="inline-flex items-center bg-gray-500 hover:bg-gray-700 text-white font-bold py-2 px-4 rounded">Limpiar</a>
        </div>
      </form>
    </div>

    @php
      $canApproveBulk = auth()->user()?->role === 'admin';
    @endphp

    @if($canApproveBulk)
      <form id="bulk-approve-form" action="{{ route('movimientos.approve-bulk') }}" method="POST" class="mb-4 flex flex-wrap items-center gap-3 rounded border border-green-200 bg-green-50 p-3">
        @csrf
        @method('PATCH')
        <button id="bulk-approve-button" type="submit" disabled class="bg-green-600 hover:bg-green-700 disabled:cursor-not-allowed disabled:opacity-50 text-white font-bold py-2 px-4 rounded">
          Aprobar seleccionados (<span id="bulk-approve-count">0</span>)
        </button>
        <span id="bulk-approve-description" class="text-sm text-green-800" aria-live="polite">Selecciona movimientos pendientes de esta página.</span>
      </form>
    @endif

    <div class="adi-table-wrap">
      <table class="adi-table">
        <thead>
          <tr>
            @if($canApproveBulk)
              <th class="px-4 py-2 text-center">
                <input id="select-all-pending" type="checkbox" aria-label="Seleccionar todos los movimientos pendientes visibles">
              </th>
            @endif
            <th><x-table.sort-link column="fecha" label="Periodo / fecha" :current-sort="$sort" :current-dir="$dir" /></th><th>Mes correspondiente</th>
            <th><x-table.sort-link column="folio" label="Folio" :current-sort="$sort" :current-dir="$dir" /></th>
            <th>Cliente</th>
            <th>Propiedad</th>
            <th>Asignado a</th>
            <th><x-table.sort-link column="concepto" label="Concepto" :current-sort="$sort" :current-dir="$dir" /></th>
            <th><x-table.sort-link column="forma_pago" label="Forma de pago" :current-sort="$sort" :current-dir="$dir" /></th>
            <th class="adi-table-number"><x-table.sort-link column="importe" label="Importe" :current-sort="$sort" :current-dir="$dir" /></th>
            <th><x-table.sort-link column="approval_status" label="Estatus" :current-sort="$sort" :current-dir="$dir" /></th>
            <th><x-table.sort-link column="estado_pago" label="Estado de pago" :current-sort="$sort" :current-dir="$dir" /></th>
            <th class="text-right px-4 py-2">Comprobante</th>
            <th class="text-right px-4 py-2">Recibo</th>
            <th class="text-right px-4 py-2">Acciones</th>
          </tr>
        </thead>
        <tbody>
          @forelse ($movimientos as $m)
            @php
              $map = [
                'deposito' => 'Depósito en garantía',
                'renta' => 'Pago de renta',
                'gasto' => 'Gasto de la propiedad',
                'gasto_cliente' => 'Gastos del cliente',
                'iguala' => 'Iguala / Comisión de administración',
                'pago_cliente' => 'Pago al cliente',
                'pago_cliente_da' => 'Pago cliente a DA',
              ];

              $status = $m->approval_status ?? \App\Models\Movimiento::STATUS_APPROVED;
              $statusMeta = match($status) {
                \App\Models\Movimiento::STATUS_PENDING => ['label' => 'Pendiente aprobación', 'class' => 'bg-yellow-100 text-yellow-800 border-yellow-200', 'icon' => '🟡'],
                \App\Models\Movimiento::STATUS_REJECTED => ['label' => 'Rechazado', 'class' => 'bg-red-100 text-red-800 border-red-200', 'icon' => '🔴'],
                default => ['label' => 'Aprobado', 'class' => 'bg-green-100 text-green-800 border-green-200', 'icon' => '🟢'],
              };

              $assignmentType = $m->asignado_a_tipo ?? ($m->propiedad_id ? 'propiedad' : 'cliente');
              $assignmentLabel = match($assignmentType) {
                'propiedad' => 'Propiedad',
                'inquilino' => 'Inquilino',
                default => 'Cliente',
              };
              $assignmentName = $m->asignado_nombre;

              $paymentStatus = $m->estado_pago ?? \App\Models\Movimiento::PAYMENT_LIQUIDATED;
              $paymentMeta = match($paymentStatus) {
                \App\Models\Movimiento::PAYMENT_PENDING => ['label' => 'Pendiente', 'class' => 'bg-yellow-50 text-yellow-800 border-yellow-200'],
                \App\Models\Movimiento::PAYMENT_CANCELED => ['label' => 'Cancelado', 'class' => 'bg-red-50 text-red-800 border-red-200'],
                default => ['label' => 'Liquidado', 'class' => 'bg-green-50 text-green-800 border-green-200'],
              };
            @endphp

            <tr id="movimiento-{{ $m->id }}" class="border-b hover:bg-gray-50">
              @if($canApproveBulk)
                <td class="px-4 py-2 text-center">
                  @if($m->isPendingApproval())
                    <input type="checkbox" name="movimientos[]" value="{{ $m->id }}" form="bulk-approve-form" data-bulk-approval-checkbox aria-label="Seleccionar {{ $m->folio ?? 'movimiento #'.$m->id }} para aprobar">
                  @endif
                </td>
              @endif
              <td class="px-4 py-2">{{ optional($m->fecha)->format('Y-m-d') }}</td><td class="px-4 py-2">{{ $m->fecha ? ucfirst($m->fecha->copy()->locale('es')->translatedFormat('F Y')) : '—' }}</td>
              <td class="px-4 py-2 font-semibold text-gray-700">{{ $m->folio ?? '—' }}</td>
              <td class="px-4 py-2">{{ $m->cliente->nombre ?? '—' }}</td>
              <td class="px-4 py-2">{{ $m->propiedad->alias ?? '—' }}</td>
              <td class="px-4 py-2">
                <span class="inline-flex items-center rounded-full border bg-gray-50 px-2.5 py-1 text-xs font-bold text-gray-700">{{ $assignmentLabel }}</span>
                <div class="text-xs text-gray-500 mt-1">{{ $assignmentName }}</div>
              </td>
              <td class="px-4 py-2">{{ $map[$m->concepto] ?? $m->concepto }}</td>
              <td class="px-4 py-2">{{ $m->forma_pago ? ucfirst($m->forma_pago) : '—' }}</td>
              <td class="px-4 py-2 text-right">${{ number_format((float) $m->importe, 2) }}</td>

              <td class="px-4 py-2">
                <span class="inline-flex items-center rounded-full border px-2.5 py-1 text-xs font-bold {{ $statusMeta['class'] }}">
                  <span class="mr-1">{{ $statusMeta['icon'] }}</span>
                  {{ $statusMeta['label'] }}
                </span>

                @if($m->approval_status === \App\Models\Movimiento::STATUS_APPROVED && $m->approver)
                  <div class="text-xs text-gray-500 mt-1">
                    Aprobó: {{ $m->approver->name }}
                    @if($m->approved_at)
                      <br>{{ $m->approved_at->format('d/m/Y H:i') }}
                    @endif
                  </div>
                @endif
              </td>

              <td class="px-4 py-2">
                <span class="inline-flex items-center rounded-full border px-2.5 py-1 text-xs font-bold {{ $paymentMeta['class'] }}">
                  {{ $paymentMeta['label'] }}
                </span>
                @if($m->fecha_liquidacion)
                  <div class="text-xs text-gray-500 mt-1">Fecha de liquidación: {{ $m->fecha_liquidacion->format('Y-m-d') }}</div>
                @endif
              </td>

              <td class="px-4 py-2 text-right">
                @if($m->comprobante)
                  <a href="{{ route('movimientos.comprobante', $m) }}" target="_blank" rel="noopener noreferrer" class="text-blue-600 hover:text-blue-800 underline">
                    Ver
                  </a>
                @else
                  —
                @endif
              </td>

              <td class="px-4 py-2 text-right">
                @if(in_array($m->concepto, ['deposito','renta']) && $m->approval_status === \App\Models\Movimiento::STATUS_APPROVED)
                  <a href="{{ route('movimientos.recibo', $m->id) }}" target="_blank" rel="noopener noreferrer" class="text-blue-600 hover:text-blue-800 underline">
                    Ver Recibo
                  </a>
                @elseif(in_array($m->concepto, ['deposito','renta']))
                  <span class="text-xs text-gray-400">Pendiente aprobación</span>
                @else
                  —
                @endif
              </td>

              <td class="px-4 py-2 text-right">
                <div class="inline-flex flex-col items-end gap-2">
                  @can('manage-records')
                    <a href="{{ route('movimientos.edit', ['movimiento' => $m, 'return_url' => request()->getRequestUri()]) }}" class="bg-blue-600 hover:bg-blue-700 text-white text-xs font-bold px-3 py-1 rounded">
                      Editar
                    </a>
                  @endcan

                  @if(auth()->user()?->role === 'admin' && $m->approval_status === \App\Models\Movimiento::STATUS_PENDING)
                    <form action="{{ route('movimientos.approve', $m) }}" method="POST" onsubmit="return confirm('¿Aprobar este movimiento?');">
                      @csrf
                      @method('PATCH')
                      <button class="bg-green-600 hover:bg-green-700 text-white text-xs font-bold px-3 py-1 rounded">
                        Aprobar
                      </button>
                    </form>
                  @endif

                  @can('delete-anything')
                    <form action="{{ route('movimientos.destroy', $m) }}" method="POST" onsubmit="return confirm('¿Eliminar definitivamente el movimiento {{ $m->folio ?? $m->id }}? Esta acción no se puede deshacer.');">
                      @csrf
                      @method('DELETE')
                      <button class="movement-delete-button">
                        Eliminar
                      </button>
                    </form>
                  @endcan
                </div>
              </td>
            </tr>
          @empty
            <tr><td colspan="{{ $canApproveBulk ? 15 : 14 }}" class="px-4 py-8 text-center text-gray-500">No hay movimientos.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>

    <div class="mt-4">
      {{ $movimientos->onEachSide(1)->links() }}
    </div>
  </div>

  @if($canApproveBulk)
    <script>
      (() => {
        const form = document.getElementById('bulk-approve-form');
        const button = document.getElementById('bulk-approve-button');
        const count = document.getElementById('bulk-approve-count');
        const description = document.getElementById('bulk-approve-description');
        const selectAll = document.getElementById('select-all-pending');
        const checkboxes = [...document.querySelectorAll('[data-bulk-approval-checkbox]')];

        const updateSelection = () => {
          const selected = checkboxes.filter((checkbox) => checkbox.checked).length;
          button.disabled = selected === 0;
          count.textContent = selected;
          description.textContent = selected === 0
            ? 'Selecciona movimientos pendientes de esta página.'
            : `${selected} movimiento${selected === 1 ? '' : 's'} seleccionado${selected === 1 ? '' : 's'} para aprobar.`;
          if (selectAll) {
            selectAll.checked = checkboxes.length > 0 && selected === checkboxes.length;
            selectAll.indeterminate = selected > 0 && selected < checkboxes.length;
          }
        };

        selectAll?.addEventListener('change', () => {
          checkboxes.forEach((checkbox) => { checkbox.checked = selectAll.checked; });
          updateSelection();
        });
        checkboxes.forEach((checkbox) => checkbox.addEventListener('change', updateSelection));
        form.addEventListener('submit', (event) => {
          const selected = checkboxes.filter((checkbox) => checkbox.checked).length;
          if (selected === 0 || !window.confirm(`¿Aprobar ${selected} movimiento${selected === 1 ? '' : 's'} seleccionado${selected === 1 ? '' : 's'}?`)) {
            event.preventDefault();
            return;
          }

          button.disabled = true;
          button.textContent = 'Aprobando...';
        });
      })();
    </script>
  @endif
</x-app-layout>
