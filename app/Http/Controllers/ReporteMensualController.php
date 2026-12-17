<?php

namespace App\Http\Controllers;

use App\Models\Cliente;
use App\Models\Contrato;
use App\Models\Movimiento;
use App\Models\Propiedad;
use App\Models\ReporteEntrega;
use App\Models\ActivityLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use App\Services\ReporteFinancieroService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ReporteMensualController extends Controller
{
    public function index(Request $request, ReporteFinancieroService $reportes)
    {
        $clienteId = (int) $request->query('cliente_id', 0);
        $mes = trim((string) $request->query('mes', ''));
        $clientes = $this->clientesParaFiltro();

        if (! $this->parametrosValidos($clienteId, $mes)) {
            return view('reportes.mensual', $this->emptyViewData($clientes, $clienteId, $mes));
        }

        $entrega = $this->entregaActiva($clienteId, $mes);
        if ($entrega && ($request->has('fecha_desde') || $request->has('fecha_hasta'))) {
            [$requestedStart, $requestedEnd] = $this->rango($request, $mes);
            if ($requestedStart !== $entrega->fecha_desde->toDateString() || $requestedEnd !== $entrega->fecha_hasta->toDateString()) throw ValidationException::withMessages(['fecha_desde' => 'El reporte entregado tiene otro rango; reábrelo antes de modificarlo.']);
        }
        if ($entrega) {
            $periodoPago = \App\Models\PagoClientePeriodo::where('reporte_entrega_id', $entrega->id)->first();
            if (! $periodoPago && $entrega->saldo_disponible_cierre !== null && $entrega->saldo_pagos_snapshot !== null) {
                $periodoPago = new \App\Models\PagoClientePeriodo(['cliente_id' => $clienteId, 'mes_referencia' => $mes, 'saldo_referencia' => $entrega->saldo_disponible_cierre, 'pagos_base_snapshot' => $entrega->saldo_pagos_snapshot]);
            }
            $liquidacion = $periodoPago ? app(\App\Services\PagoClientePeriodoService::class)->resumen($periodoPago) : null;
            $desgloseActual = null;
            if ($entrega->atribucion_snapshot !== null && ($liquidacion['estado'] ?? null) !== 'requiere revisión') {
                $financial = $reportes->generarPorCliente($clienteId, $entrega->fecha_desde, $entrega->fecha_hasta, ['mes_referencia' => $mes]);
                $current = $financial['periodo'];
                $base = $entrega->atribucion_snapshot;
                $previous = $base['saldo_anterior_atribuido'] + $current['pagos_anticipados_incluidos_anterior'] - $base['pagos_anticipados_incluidos_anterior'];
                $remainingPrevious = $previous - $current['pagos_aplicados_anteriores'];
                $desgloseActual = ['saldo_anterior' => $previous, 'pagos_anteriores' => $current['pagos_aplicados_anteriores'], 'saldo_anterior_pendiente' => $remainingPrevious, 'resultado_generado' => $base['resultado_generado'], 'pagos_actual' => $current['pagos_aplicados_actual'], 'saldo_total' => $remainingPrevious + $base['resultado_generado'] - $current['pagos_aplicados_actual']];
            }
            return view('reportes.entregado', compact('clientes', 'clienteId', 'mes', 'entrega', 'liquidacion', 'desgloseActual'));
        }
        [$desde, $hasta] = $this->rango($request, $mes);
        $data = $this->buildReportData($reportes, $clientes, $clienteId, $mes, $desde, $hasta);

        if (! $data) {
            return back()->with('error', 'Cliente no encontrado.');
        }

        return view('reportes.mensual', $data);
    }

    public function pdf(Request $request, ReporteFinancieroService $reportes)
    {
        $clienteId = (int) $request->query('cliente_id', 0);
        $mes = trim((string) $request->query('mes', ''));
        $clientes = $this->clientesParaFiltro();

        if (! $this->parametrosValidos($clienteId, $mes)) {
            return view('reportes.mensual', $this->emptyViewData($clientes, $clienteId, $mes));
        }

        $entrega = $this->entregaActiva($clienteId, $mes);
        if ($entrega && ($request->has('fecha_desde') || $request->has('fecha_hasta'))) {
            [$requestedStart, $requestedEnd] = $this->rango($request, $mes);
            if ($requestedStart !== $entrega->fecha_desde->toDateString() || $requestedEnd !== $entrega->fecha_hasta->toDateString()) throw ValidationException::withMessages(['fecha_desde' => 'El reporte entregado tiene otro rango; reábrelo antes de modificarlo.']);
        }
        if ($entrega) return Pdf::loadHTML($entrega->html_snapshot)->stream('reporte_mensual_'.$mes.'.pdf');

        [$desde, $hasta] = $this->rango($request, $mes);
        $data = $this->buildReportData($reportes, $clientes, $clienteId, $mes, $desde, $hasta);

        if (! $data) {
            return back()->with('error', 'Cliente no encontrado.');
        }

        $clienteNombre = Str::slug((string) $data['cliente']->nombre, '_');
        $nombreArchivo = sprintf(
            'reporte_mensual_%s_%s.pdf',
            $clienteNombre !== '' ? $clienteNombre : 'cliente',
            $mes
        );

        return Pdf::loadView('reportes.mensual_pdf', $data)->stream($nombreArchivo);
    }

    public function anexos(Request $request, ReporteFinancieroService $reportes)
    {
        if (! class_exists(\ZipArchive::class)) {
            return back()->with('error', 'La extensión ZIP no está disponible en este servidor.');
        }

        $clienteId = (int) $request->query('cliente_id', 0);
        $mes = trim((string) $request->query('mes', ''));
        $clientes = $this->clientesParaFiltro();
        if (! $this->parametrosValidos($clienteId, $mes)) {
            return back()->with('error', 'Selecciona un cliente y mes válidos.');
        }
        [$desde, $hasta] = $this->rango($request, $mes);
        $data = $this->buildReportData($reportes, $clientes, $clienteId, $mes, $desde, $hasta);
        if (! $data) {
            return back()->with('error', 'Cliente no encontrado.');
        }

        $entrega = $this->entregaActiva($clienteId, $mes);
        if ($entrega && ($request->has('fecha_desde') || $request->has('fecha_hasta'))) {
            [$requestedStart, $requestedEnd] = $this->rango($request, $mes);
            if ($requestedStart !== $entrega->fecha_desde->toDateString() || $requestedEnd !== $entrega->fecha_hasta->toDateString()) throw ValidationException::withMessages(['fecha_desde' => 'El reporte entregado tiene otro rango; reábrelo antes de modificarlo.']);
        }
        if ($entrega) $data['reporteFinanciero']['movimientos'] = $entrega->movimientos()->with('propiedad')->get();

        $clienteNombre = Str::slug((string) $data['cliente']->nombre, '_') ?: 'cliente';
        $zipPath = tempnam(sys_get_temp_dir(), 'reporte_anexos_');
        $zip = new \ZipArchive();
        if ($zipPath === false || $zip->open($zipPath, \ZipArchive::OVERWRITE) !== true) {
            return back()->with('error', 'No fue posible preparar el archivo con anexos.');
        }

        $pdfName = "reporte_mensual_{$clienteNombre}_{$mes}.pdf";
        $zip->addFromString($pdfName, $entrega ? Pdf::loadHTML($entrega->html_snapshot)->output() : Pdf::loadView('reportes.mensual_pdf', $data)->output());
        $index = ["Folio\tFecha\tConcepto\tImporte\tNombre original\tRuta ZIP\tIncidencia"];
        $temporaryFiles = [];
        $usedNames = [];

        foreach ($data['reporteFinanciero']['movimientos'] as $movimiento) {
            if (! $movimiento->comprobante) {
                continue;
            }
            $diskName = $movimiento->comprobante_disk ?: 'public';
            $originalName = $movimiento->comprobante_nombre_original ?: basename($movimiento->comprobante);
            $folio = $movimiento->folio ?: Movimiento::formatFolio($movimiento->id);
            $row = [$folio, optional($movimiento->fecha)->format('Y-m-d'), $movimiento->concepto, number_format((float) $movimiento->importe, 2, '.', ''), $originalName];
            $zipName = 'comprobantes/'.Str::slug(pathinfo($originalName, PATHINFO_FILENAME), '_').'.'.pathinfo($originalName, PATHINFO_EXTENSION);
            if ($zipName === 'comprobantes/.') $zipName = 'comprobantes/'.$folio;
            $baseName = $zipName;
            $counter = 2;
            while (isset($usedNames[$zipName])) {
                $zipName = pathinfo($baseName, PATHINFO_DIRNAME).'/'.pathinfo($baseName, PATHINFO_FILENAME)."_{$counter}.".pathinfo($baseName, PATHINFO_EXTENSION);
                $counter++;
            }
            $usedNames[$zipName] = true;

            try {
                if (! in_array($diskName, config('movimientos.comprobantes.allowed_disks'), true)) {
                    throw new \RuntimeException('Disco de comprobante no permitido.');
                }
                $source = Storage::disk($diskName)->readStream($movimiento->comprobante);
                if (! is_resource($source)) {
                    throw new \RuntimeException('No fue posible abrir el comprobante.');
                }
                $temporaryFile = tempnam(sys_get_temp_dir(), 'anexo_');
                $destination = $temporaryFile ? fopen($temporaryFile, 'wb') : false;
                if (! $destination) {
                    throw new \RuntimeException('No fue posible preparar el comprobante.');
                }
                stream_copy_to_stream($source, $destination);
                fclose($source);
                fclose($destination);
                $zip->addFile($temporaryFile, $zipName);
                $temporaryFiles[] = $temporaryFile;
                $index[] = implode("\t", array_merge($row, [$zipName, '']));
            } catch (\Throwable $exception) {
                Log::warning('No se pudo anexar un comprobante al reporte mensual.', ['movimiento_id' => $movimiento->id, 'disk' => $diskName, 'exception_type' => $exception::class]);
                $index[] = implode("\t", array_merge($row, ['', 'No se pudo leer el comprobante.']));
            }
        }
        if (count($index) === 1) {
            $index[] = "\t\t\t\t\t\tNo hay comprobantes para los movimientos incluidos.";
        }
        $zip->addFromString('indice-anexos.txt', implode("\n", $index)."\n");
        $zip->close();
        foreach ($temporaryFiles as $temporaryFile) {
            @unlink($temporaryFile);
        }

        return response()->download($zipPath, "reporte_mensual_anexos_{$clienteNombre}_{$mes}.zip", ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend(true);
    }

    public function cerrar(Request $request, ReporteFinancieroService $reportes)
    {
        Gate::authorize('manage-records');
        $data = $request->validate(['cliente_id' => 'required|integer|exists:clientes,pk_cliente', 'mes' => ['required', 'date_format:Y-m'], 'fecha_desde' => ['required', 'date_format:Y-m-d'], 'fecha_hasta' => ['required', 'date_format:Y-m-d', 'after_or_equal:fecha_desde']]);
        DB::transaction(function () use ($data, $request, $reportes) {
            $cliente = Cliente::whereKey($data['cliente_id'])->lockForUpdate()->firstOrFail();
            $existente = $this->entregaActiva($cliente->pk_cliente, $data['mes']);
            if ($existente) {
                if ($existente->fecha_desde->toDateString() !== $data['fecha_desde'] || $existente->fecha_hasta->toDateString() !== $data['fecha_hasta']) throw ValidationException::withMessages(['fecha_desde' => 'El reporte entregado tiene otro rango; reábrelo antes de modificarlo.']);
                return;
            }
            // Serialize against edits/deletes of every existing movement used by the snapshot.
            Movimiento::where('cliente_id', $cliente->pk_cliente)->orderBy('id')->lockForUpdate()->get(['id']);
            $viewData = $this->buildReportData($reportes, $this->clientesParaFiltro(), $cliente->pk_cliente, $data['mes'], $data['fecha_desde'], $data['fecha_hasta']);
            $shown = $viewData['reporteFinanciero']['movimientos']->concat($viewData['rentasAdelantadas'])->unique('id')->keyBy('id');
            $ids = $shown->keys()->values();
            // A row inserted after the first lock can still appear in the snapshot.
            // Lock it too and refuse a snapshot that changed while it was rendered.
            $locked = Movimiento::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($locked->count() !== $shown->count() || $shown->contains(fn ($item, $id) => ! $locked->has($id) || $item->getRawOriginal() != $locked[$id]->getRawOriginal())) {
                throw ValidationException::withMessages(['reporte' => 'Los movimientos cambiaron mientras se preparaba el reporte. Revísalo y vuelve a intentar.']);
            }
            $entrega = ReporteEntrega::create(['cliente_id' => $cliente->pk_cliente, 'mes_referencia' => $data['mes'], 'fecha_desde' => $data['fecha_desde'], 'fecha_hasta' => $data['fecha_hasta'], 'cerrado_por' => $request->user()->id, 'cerrado_at' => now(), 'saldo_disponible_cierre' => $viewData['reporteFinanciero']['saldo_disponible_para_pago'], 'atribucion_snapshot' => \Illuminate\Support\Arr::only($viewData['reporteFinanciero']['periodo'], ['saldo_anterior_atribuido', 'resultado_generado', 'pagos_anticipados_incluidos_anterior']), 'saldo_pagos_snapshot' => app(\App\Services\PagoClientePeriodoService::class)->snapshotPagos($cliente->pk_cliente, $data['fecha_hasta']), 'html_snapshot' => view('reportes.mensual_pdf', $viewData)->render()]);
            foreach ($ids as $id) DB::table('reporte_entrega_movimientos')->insert(['reporte_entrega_id' => $entrega->id, 'movimiento_id' => $id, 'movimiento_id_original' => $id]);
            ActivityLog::create(['user_id' => $request->user()->id, 'action' => 'report_delivered', 'model_type' => ReporteEntrega::class, 'model_id' => $entrega->id, 'module' => 'Reporte', 'new_values' => ['cliente_id' => $cliente->pk_cliente, 'mes' => $data['mes'], 'fecha_desde' => $data['fecha_desde'], 'fecha_hasta' => $data['fecha_hasta'], 'movimiento_ids' => $ids->all()]]);
        }, 3);
        return redirect()->route('reportes.mensual', $data)->with('success', 'Reporte cerrado / entregado.');
    }

    public function reabrir(Request $request, ReporteEntrega $entrega)
    {
        abort_unless($request->user()?->isAdmin(), 403);
        DB::transaction(function () use ($entrega, $request) {
            $entrega = ReporteEntrega::whereKey($entrega->id)->lockForUpdate()->firstOrFail();
            if ($entrega->reabierto_at) return;
            if (\App\Models\PagoClientePeriodo::where('reporte_entrega_id', $entrega->id)->whereHas('pagos')->exists()) throw ValidationException::withMessages(['reporte' => 'El reporte tiene pagos asociados. Retira sus asignaciones antes de reabrirlo.']);
            \App\Models\PagoClientePeriodo::where('reporte_entrega_id', $entrega->id)->delete();
            $entrega->update(['reabierto_at' => now(), 'reabierto_por' => $request->user()->id]);
            ActivityLog::create(['user_id' => $request->user()->id, 'action' => 'report_reopened', 'model_type' => ReporteEntrega::class, 'model_id' => $entrega->id, 'module' => 'Reporte', 'old_values' => ['status' => 'delivered'], 'new_values' => ['status' => 'reopened']]);
        }, 3);
        return redirect()->route('reportes.mensual', ['cliente_id' => $entrega->cliente_id, 'mes' => $entrega->mes_referencia, 'fecha_desde' => $entrega->fecha_desde->toDateString(), 'fecha_hasta' => $entrega->fecha_hasta->toDateString()])->with('success', 'Reporte reabierto.');
    }

    private function entregaActiva(int $clienteId, string $mes): ?ReporteEntrega
    {
        return ReporteEntrega::where('cliente_id', $clienteId)->where('mes_referencia', $mes)->whereNull('reabierto_at')->latest('id')->first();
    }

    private function buildReportData(ReporteFinancieroService $reportes, Collection $clientes, int $clienteId, string $mes, string $desde, string $hasta): ?array
    {
        $cliente = Cliente::where('pk_cliente', $clienteId)->first();

        if (! $cliente) {
            return null;
        }

        $start = Carbon::parse($desde)->startOfDay();
        $end = Carbon::parse($hasta)->endOfDay();
        $reporteFinanciero = $reportes->generarPorCliente($clienteId, $start, $end, ['mes_referencia' => $mes]);
        $movimientos = $reporteFinanciero['movimientos'];
        $rentasRecabadas = $movimientos->where('concepto', 'renta')->values();
        $rentasAdelantadas = $this->rentasAdelantadas($clienteId, $start, $end);
        $pagosExtras = $this->pagosExtras($movimientos);
        $desocupadas = $this->propiedadesDesocupadas($clienteId, $cliente, $start, $end, $rentasRecabadas);
        $gastosCliente = $movimientos->where('concepto', 'gasto_cliente')->values();
        $gastosPropiedad = $movimientos->where('concepto', 'gasto')->values();
        $igualas = $movimientos->where('concepto', 'iguala')->values();
        $pagosCliente = $movimientos->where('concepto', 'pago_cliente')->values();
        $pagosClienteDa = $movimientos->where('concepto', 'pago_cliente_da')->values();
        $periodo = $reporteFinanciero['periodo'];

        return [
            'clientes' => $clientes,
            'cliente' => $cliente,
            'clienteId' => $clienteId,
            'mes' => $mes,
            'fechaDesde' => $desde,
            'fechaHasta' => $hasta,
            'reporteFinanciero' => $reporteFinanciero,
            'rentasRecabadas' => $rentasRecabadas,
            'rentasAdelantadas' => $rentasAdelantadas,
            'pagosExtras' => $pagosExtras,
            'desocupadas' => $desocupadas,
            'gastosCliente' => $gastosCliente,
            'gastosPropiedad' => $gastosPropiedad,
            'igualas' => $igualas,
            'pagosCliente' => $pagosCliente,
            'pagosClienteDa' => $pagosClienteDa,
            'resumen' => [
                'ingresos_efectivo' => (float) $periodo['ingresos_afectan_saldo'],
                'total_transferencias' => (float) $periodo['total_transferencias'],
                'total_depositos' => (float) $periodo['depositos'],
                // Igualas se muestran separadas de los gastos reales; el saldo
                // financiero de ReporteFinancieroService sigue considerando ambos.
                'gastos_efectivo' => (float) $periodo['gastos'] + (float) $periodo['gastos_cliente'],
                'total_despues_gastos' => (float) $periodo['ingresos_afectan_saldo'] - (float) $periodo['gastos'] - (float) $periodo['gastos_cliente'],
                'iguala' => (float) ($periodo['igualas'] ?? 0),
                'pagos_cliente_mes' => (float) $periodo['pagos_cliente'],
                'pagos_cliente_da_mes' => (float) $periodo['pagos_cliente_da'],
                'saldo_anterior' => (float) $periodo['saldo_anterior_atribuido'],
                'saldo_anterior_contable' => (float) $reporteFinanciero['saldo_anterior_contable'],
                'saldo_anterior_liquidado' => (float) $reporteFinanciero['saldo_anterior_liquidado'],
                'total_mes' => (float) $periodo['total_pagar_periodo'],
                'resultado_generado' => (float) $periodo['resultado_generado'],
                'pagos_anteriores' => (float) $periodo['pagos_aplicados_anteriores'],
                'pagos_sin_asignar' => (float) $periodo['pagos_sin_asignar'],
                'pagos_futuros' => (float) $periodo['pagos_aplicados_futuros'],
                'saldo_anterior_pendiente' => (float) $periodo['saldo_anterior_pendiente'],
                'saldo_atribuido_total' => (float) $periodo['saldo_atribuido_total'],
                'total_incluye_saldos' => (float) $reporteFinanciero['saldo_final'],
                'saldo_periodo_contable' => (float) $periodo['saldo_periodo_contable'],
                'saldo_periodo_liquidado' => (float) $periodo['saldo_periodo_liquidado'],
                'saldo_contable' => (float) $reporteFinanciero['saldo_contable'],
                'saldo_liquidado' => (float) $reporteFinanciero['saldo_liquidado'],
                'saldo_disponible_para_pago' => (float) $reporteFinanciero['saldo_disponible_para_pago'],
                'pendiente_por_cobrar' => (float) $reporteFinanciero['pendientes']['por_cobrar'],
                'pendiente_por_pagar_o_liquidar' => (float) $reporteFinanciero['pendientes']['por_pagar_o_liquidar'],
            ],
        ];
    }

    private function rentasAdelantadas(int $clienteId, Carbon $start, Carbon $end): Collection
    {
        return Movimiento::query()
            ->with('propiedad')
            ->where('cliente_id', $clienteId)
            ->where('approval_status', Movimiento::STATUS_APPROVED)
            ->where(function ($query) {
                $query->where('afecta_saldo_cliente', true)
                    ->orWhere('forma_pago', 'transferencia');
            })
            ->where(function ($query) {
                $query->whereNull('estado_pago')
                    ->orWhere('estado_pago', '!=', Movimiento::PAYMENT_CANCELED);
            })
            ->where('concepto', 'renta')
            ->whereBetween('created_at', [$start, $end])
            ->whereDate('fecha', '>', $end->toDateString())
            ->orderBy('created_at')
            ->get();
    }

    private function pagosExtras(Collection $movimientos): Collection
    {
        // Los conceptos actuales con sección propia nunca deben duplicarse como pagos extras.
        // Un depósito (y cualquier concepto histórico sin sección propia) permanece como extra.
        return $movimientos
            ->reject(fn (Movimiento $movimiento) => in_array($movimiento->concepto, [
                'renta',
                'gasto',
                'gasto_cliente',
                'iguala',
                'pago_cliente',
                'pago_cliente_da',
            ], true))
            ->values();
    }

    private function propiedadesDesocupadas(int $clienteId, Cliente $cliente, Carbon $start, Carbon $end, Collection $rentasRecabadas): Collection
    {
        return Propiedad::where('fk_cliente', $clienteId)
            ->whereDoesntHave('contratos', fn ($query) => $query->activosEnPeriodo($start, $end))
            ->orderBy('alias')
            ->get(['pk_propiedad', 'alias']);
    }

    private function emptyViewData(Collection $clientes, int $clienteId, string $mes): array
    {
        return [
            'clientes' => $clientes,
            'clienteId' => $clienteId,
            'mes' => $mes,
            'reporteFinanciero' => null,
            'rentasRecabadas' => collect(),
            'rentasAdelantadas' => collect(),
            'pagosExtras' => collect(),
            'pagosClienteDa' => collect(),
            'desocupadas' => collect(),
            'gastosCliente' => collect(),
            'gastosPropiedad' => collect(),
            'igualas' => collect(),
            'pagosCliente' => collect(),
            'resumen' => [
                'ingresos_efectivo' => 0,
                'total_transferencias' => 0,
                'total_depositos' => 0,
                'gastos_efectivo' => 0,
                'total_despues_gastos' => 0,
                'iguala' => 0,
                'pagos_cliente_mes' => 0,
                'pagos_cliente_da_mes' => 0,
                'saldo_anterior' => 0,
                'saldo_anterior_contable' => 0,
                'saldo_anterior_liquidado' => 0,
                'total_mes' => 0,
                'total_incluye_saldos' => 0,
                'saldo_periodo_contable' => 0,
                'saldo_periodo_liquidado' => 0,
                'saldo_contable' => 0,
                'saldo_liquidado' => 0,
                'saldo_disponible_para_pago' => 0,
                'pendiente_por_cobrar' => 0,
                'pendiente_por_pagar_o_liquidar' => 0,
            ],
        ];
    }

    private function clientesParaFiltro(): Collection
    {
        return Cliente::orderBy('nombre')->get(['pk_cliente as id', 'nombre']);
    }

    private function rango(Request $request, string $mes): array
    {
        if (! $request->has('fecha_desde') && ! $request->has('fecha_hasta')) {
            $month = Carbon::createFromFormat('!Y-m', $mes);
            return [$month->copy()->startOfMonth()->toDateString(), $month->copy()->endOfMonth()->toDateString()];
        }
        $data = $request->validate(['fecha_desde' => ['required', 'date_format:Y-m-d'], 'fecha_hasta' => ['required', 'date_format:Y-m-d', 'after_or_equal:fecha_desde']]);
        return [$data['fecha_desde'], $data['fecha_hasta']];
    }

    private function parametrosValidos(int $clienteId, string $mes): bool
    {
        return $clienteId > 0 && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mes);
    }
}
