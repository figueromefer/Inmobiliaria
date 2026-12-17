<?php

namespace App\Services;

use App\Models\Cliente;
use App\Models\Movimiento;
use App\Models\PagoClientePeriodo;
use App\Models\ReporteEntrega;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PagoClientePeriodoService
{
    /** Caller holds a transaction. A manual opening balance is explicitly confirmed, never inferred. */
    public function resolve(array $data, int $actorId, ?int $editingId = null): ?int
    {
        if (($data['concepto'] ?? null) !== 'pago_cliente' || empty($data['periodo_pago_modo'])) return null;
        $mode = $data['periodo_pago_modo'];
        if ($mode === 'sin_asignar') return null;
        Cliente::whereKey($data['cliente_id'])->lockForUpdate()->firstOrFail();
        $report = null;
        if ($mode === 'reporte') {
            $report = ReporteEntrega::whereKey($data['reporte_entrega_id'] ?? 0)->lockForUpdate()->first();
            if (! $report || $report->reabierto_at || (int) $report->cliente_id !== (int) $data['cliente_id']) {
                throw ValidationException::withMessages(['reporte_entrega_id' => 'Selecciona un reporte cerrado del cliente indicado.']);
            }
            $month = $report->mes_referencia;
        } else {
            $month = $data['periodo_pago_mes'] ?? null;
            if (! $month) throw ValidationException::withMessages(['periodo_pago_mes' => 'Selecciona el periodo que liquida el pago.']);
        }
        $period = PagoClientePeriodo::where('cliente_id', $data['cliente_id'])->where('mes_referencia', $month)->lockForUpdate()->first();
        if ($period) {
            if ($report && (int) $period->reporte_entrega_id !== (int) $report->id) {
                throw ValidationException::withMessages(['reporte_entrega_id' => 'Este periodo ya tiene una referencia diferente. Revísala antes de continuar.']);
            }
            if ($period->reporte_entrega_id) {
                $original = ReporteEntrega::whereKey($period->reporte_entrega_id)->lockForUpdate()->first();
                if (! $original || $original->reabierto_at) throw ValidationException::withMessages(['periodo_pago_mes' => 'El reporte de referencia fue reabierto.']);
            }
            if ($this->resumen($period)['estado'] === 'requiere revisión') throw ValidationException::withMessages(['periodo_pago_modo' => 'Los pagos que integraron el saldo de referencia cambiaron. Revisa el saldo antes de asignar más pagos.']);
            return $period->id;
        }
        if (! $report && ReporteEntrega::where('cliente_id', $data['cliente_id'])->where('mes_referencia', $month)->whereNull('reabierto_at')->exists()) {
            throw ValidationException::withMessages(['periodo_pago_mes' => 'Existe un reporte entregado para ese periodo. Selecciónalo como referencia.']);
        }
        $balance = $report?->saldo_disponible_cierre;
        if ($balance === null) $balance = $data['periodo_pago_saldo'] ?? null;
        if ($balance === null || $balance === '') throw ValidationException::withMessages(['periodo_pago_saldo' => 'Confirma el saldo pendiente de este periodo; el reporte no conserva un saldo numérico.']);
        if ((float) $balance < 0) throw ValidationException::withMessages(['periodo_pago_saldo' => 'El saldo de referencia no puede ser negativo.']);
        $snapshot = $report?->saldo_pagos_snapshot;
        if ($report && $report->saldo_disponible_cierre !== null && $snapshot === null) {
            throw ValidationException::withMessages(['reporte_entrega_id' => 'El reporte no contiene el detalle necesario para calcular su liquidación.']);
        }
        if ($snapshot === null) $snapshot = $this->snapshotPagos((int) $data['cliente_id'], null, $editingId);
        $period = PagoClientePeriodo::create(['cliente_id' => $data['cliente_id'], 'mes_referencia' => $month, 'reporte_entrega_id' => $report?->id, 'saldo_referencia' => $balance, 'pagos_base_snapshot' => $snapshot, 'confirmado_por' => $actorId]);
        if ($this->resumen($period)['estado'] === 'requiere revisión') throw ValidationException::withMessages(['periodo_pago_modo' => 'Los pagos que integraron el saldo del reporte cambiaron. Revisa el saldo antes de continuar.']);
        return $period->id;
    }

    /** Records payments already reflected in the balance; their dates do not determine the period they settle. */
    public function snapshotPagos(int $clientId, ?string $until = null, ?int $except = null): array
    {
        return Movimiento::where('cliente_id', $clientId)->where('concepto', 'pago_cliente')
            ->where('approval_status', Movimiento::STATUS_APPROVED)->where('afecta_saldo_cliente', true)
            ->where(fn ($q) => $q->whereNull('estado_pago')->orWhere('estado_pago', Movimiento::PAYMENT_LIQUIDATED))
            ->when($until, fn ($q) => $q->whereDate('fecha', '<=', $until))
            ->when($except, fn ($q) => $q->where('id', '!=', $except))
            ->orderBy('id')->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->get(['id', 'cliente_id', 'importe', 'fecha', 'concepto', 'approval_status', 'estado_pago', 'afecta_saldo_cliente'])
            ->map(fn ($m) => ['id' => $m->id, 'cliente_id' => $m->cliente_id, 'importe' => (string) $m->importe, 'fecha' => $m->fecha?->toDateString(), 'concepto' => $m->concepto, 'approval_status' => $m->approval_status, 'estado_pago' => $m->estado_pago, 'afecta_saldo_cliente' => (bool) $m->afecta_saldo_cliente])->all();
    }

    public function resumen(PagoClientePeriodo $period): array
    {
        $base = collect($period->pagos_base_snapshot ?? [])->keyBy('id');
        $current = Movimiento::whereIn('id', $base->keys())->orderBy('id')->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');
        foreach ($base as $id => $saved) {
            $m = $current->get($id);
            if (! $m || (int) $m->cliente_id !== (int) $saved['cliente_id'] || (string) $m->importe !== $saved['importe']
                || $m->fecha?->toDateString() !== $saved['fecha'] || $m->concepto !== $saved['concepto']
                || $m->approval_status !== $saved['approval_status'] || $m->estado_pago !== $saved['estado_pago']
                || (bool) $m->afecta_saldo_cliente !== $saved['afecta_saldo_cliente']) {
                return ['saldo' => (float) $period->saldo_referencia, 'pagado' => null, 'pendiente' => null, 'excedente' => null, 'estado' => 'requiere revisión'];
            }
        }
        $query = Movimiento::where('concepto', 'pago_cliente')->where('cliente_id', $period->cliente_id)
            ->where('approval_status', Movimiento::STATUS_APPROVED)->where('afecta_saldo_cliente', true)
            ->where(fn ($q) => $q->whereNull('estado_pago')->orWhere('estado_pago', Movimiento::PAYMENT_LIQUIDATED))
            ->whereHas('periodoPago', fn ($q) => $q->where('mes_referencia', '<=', $period->mes_referencia))
            ->whereNotIn('id', $base->keys()->all());
        $paid = (int) round((float) $query->sum('importe') * 100);
        $balance = (int) round((float) $period->saldo_referencia * 100);
        return ['saldo' => $balance / 100, 'pagado' => $paid / 100, 'pendiente' => max(0, $balance - $paid) / 100,
            'excedente' => max(0, $paid - $balance) / 100,
            'estado' => $paid === 0 && $balance > 0 ? 'sin pagos liquidados' : ($paid < $balance ? 'parcial' : ($paid === $balance ? 'total' : 'excedente'))];
    }
}
