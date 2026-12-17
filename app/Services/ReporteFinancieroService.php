<?php

namespace App\Services;

use App\Models\Movimiento;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ReporteFinancieroService
{
    /**
     * Saldos contables acumulados para listados, con la misma base financiera
     * que los reportes (incluidas transferencias informativas).
     *
     * @return array<int,float>
     */
    public function saldosDisponiblesPorCliente(iterable $clienteIds): array
    {
        $ids = collect($clienteIds)->filter()->map(fn ($id) => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $movimientos = $this->baseQuery()
            ->whereIn('cliente_id', $ids)
            ->whereDate('fecha', '<=', now()->toDateString())
            ->get(['cliente_id', 'concepto', 'importe', 'forma_pago', 'afecta_saldo_cliente', 'estado_pago']);

        $saldos = array_fill_keys($ids->all(), 0.0);
        // "Disponible" is cash that can actually be paid to the client, not
        // merely an approved accounting balance. Keep this aligned with the
        // report's saldo_disponible_para_pago semantics.
        $movimientosDisponibles = $this->filtrarLiquidados(
            $this->movimientosQueAfectanSaldo($movimientos)
        );

        foreach ($movimientosDisponibles as $movimiento) {
            $saldos[(int) $movimiento->cliente_id] += $this->importeParaSaldoDisponible($movimiento);
        }

        return $saldos;
    }

    public function generarPorCliente(int $clienteId, string|CarbonInterface $fechaInicio, string|CarbonInterface $fechaFin, array $filters = []): array
    {
        return $this->generar(
            $fechaInicio,
            $fechaFin,
            fn (Builder $query) => $query->where('cliente_id', $clienteId),
            ['tipo' => 'cliente', 'id' => $clienteId],
            $filters,
        );
    }

    public function generarPorPropiedad(int $propiedadId, string|CarbonInterface $fechaInicio, string|CarbonInterface $fechaFin, array $filters = []): array
    {
        return $this->generar(
            $fechaInicio,
            $fechaFin,
            fn (Builder $query) => $query->where('propiedad_id', $propiedadId),
            ['tipo' => 'propiedad', 'id' => $propiedadId],
            $filters,
        );
    }

    public function generarPorInquilino(int $inquilinoId, string|CarbonInterface $fechaInicio, string|CarbonInterface $fechaFin, array $filters = []): array
    {
        return $this->generar(
            $fechaInicio,
            $fechaFin,
            fn (Builder $query) => $query->where('inquilino_id', $inquilinoId),
            ['tipo' => 'inquilino', 'id' => $inquilinoId],
            $filters,
        );
    }

    private function generar(string|CarbonInterface $fechaInicio, string|CarbonInterface $fechaFin, callable $scope, array $entidad, array $filters = []): array
    {
        [$inicio, $fin] = $this->normalizarRango($fechaInicio, $fechaFin);

        $baseQuery = $this->baseQuery();
        $scope($baseQuery);
        $this->applyOptionalFilters($baseQuery, $filters);

        $anteriores = (clone $baseQuery)
            ->whereDate('fecha', '<', $inicio->toDateString())
            ->get();

        $movimientos = (clone $baseQuery)
            ->with(['cliente', 'propiedad', 'inquilino', 'periodoPago'])
            ->whereDate('fecha', '>=', $inicio->toDateString())
            ->whereDate('fecha', '<=', $fin->toDateString())
            ->orderBy('fecha')
            ->orderBy('id')
            ->get();

        // La colección base conserva el criterio histórico de visibilidad
        // (afecta saldo), con la única excepción de transferencias directas
        // de renta o depósito, que son informativas para Dorantes.
        // Los saldos se calculan únicamente con el subconjunto financiero.
        $anterioresFinancieros = $this->movimientosQueAfectanSaldo($anteriores);
        $movimientosFinancieros = $this->movimientosQueAfectanSaldo($movimientos);

        $saldoAnteriorContable = $this->saldoNeto($anterioresFinancieros);
        $saldoAnteriorLiquidado = $this->saldoNeto($this->filtrarLiquidados($anterioresFinancieros));
        $periodo = $this->resumenPeriodo($movimientos, $movimientosFinancieros);
        $pendientes = $this->resumenPendientes($movimientosFinancieros);
        $liquidados = $this->resumenLiquidados($movimientosFinancieros);
        $saldoContable = $saldoAnteriorContable + $periodo['saldo_periodo_contable'];
        $saldoLiquidado = $saldoAnteriorLiquidado + $periodo['saldo_periodo_liquidado'];
        // The accounting balance remains date-based; attribution is explicit and can cross dates.
        $referenceMonth = $filters['mes_referencia'] ?? $inicio->format('Y-m');
        $attributedQuery = clone $baseQuery;
        $attributed = $attributedQuery->where('concepto', 'pago_cliente')->whereNotNull('pago_cliente_periodo_id')->with('periodoPago')->get();
        $attributed = $this->movimientosQueAfectanSaldo($attributed);
        $previousPaid = (float) $attributed->filter(fn (Movimiento $m) => $m->periodoPago && $m->periodoPago->mes_referencia < $referenceMonth && $m->fecha->toDateString() >= $inicio->toDateString())->sum('importe');
        $currentPaid = (float) $attributed->filter(fn (Movimiento $m) => $m->periodoPago && $m->periodoPago->mes_referencia === $referenceMonth)->sum('importe');
        $prepaidFuture = (float) $attributed->filter(fn (Movimiento $m) => $m->periodoPago && $m->periodoPago->mes_referencia >= $referenceMonth && $m->fecha->toDateString() < $inicio->toDateString())->sum('importe');
        $payments = $movimientosFinancieros->where('concepto', 'pago_cliente');
        $futurePaid = (float) $payments->filter(fn (Movimiento $m) => $m->periodoPago && $m->periodoPago->mes_referencia > $referenceMonth)->sum('importe');
        $unassignedPaid = (float) $payments->filter(fn (Movimiento $m) => ! $m->pago_cliente_periodo_id)->sum('importe');
        $generated = (float) $periodo['saldo_periodo_contable'] + (float) $periodo['pagos_cliente'];
        $periodo['resultado_generado'] = $generated;
        $periodo['pagos_anticipados_incluidos_anterior'] = $prepaidFuture;
        $periodo['saldo_anterior_atribuido'] = $saldoAnteriorContable + $prepaidFuture;
        $periodo['pagos_aplicados_anteriores'] = $previousPaid;
        $periodo['pagos_aplicados_actual'] = $currentPaid;
        $periodo['pagos_sin_asignar'] = $unassignedPaid;
        $periodo['pagos_aplicados_futuros'] = $futurePaid;
        $periodo['total_pagar_periodo'] = $generated - $currentPaid;
        $periodo['saldo_anterior_pendiente'] = $periodo['saldo_anterior_atribuido'] - $previousPaid;
        $periodo['saldo_atribuido_total'] = $periodo['saldo_anterior_pendiente'] + $periodo['total_pagar_periodo'];

        return [
            'entidad' => $entidad,
            'fecha_inicio' => $inicio->toDateString(),
            'fecha_fin' => $fin->toDateString(),
            'saldo_anterior' => $saldoAnteriorContable,
            'saldo_anterior_contable' => $saldoAnteriorContable,
            'saldo_anterior_liquidado' => $saldoAnteriorLiquidado,
            'periodo' => $periodo,
            'pendientes' => $pendientes,
            'liquidados' => $liquidados,
            'saldo_final' => $saldoContable,
            'saldo_contable' => $saldoContable,
            'saldo_liquidado' => $saldoLiquidado,
            'saldo_por_pagar_cliente' => $saldoContable,
            'saldo_disponible_para_pago' => $saldoLiquidado,
            'movimientos' => $movimientos,
        ];
    }

    private function baseQuery(): Builder
    {
        return Movimiento::query()
            ->where('approval_status', Movimiento::STATUS_APPROVED)
            ->where(function (Builder $query) {
                $query->where('afecta_saldo_cliente', true)
                    ->orWhere(function (Builder $transferencias) {
                        $transferencias->where('forma_pago', 'transferencia')
                            ->whereIn('concepto', ['renta', 'deposito']);
                    });
            })
            ->where(function (Builder $query) {
                $query->whereNull('estado_pago')
                    ->orWhere('estado_pago', '!=', Movimiento::PAYMENT_CANCELED);
            });
    }

    private function applyOptionalFilters(Builder $query, array $filters): void
    {
        if (! empty($filters['concepto'])) {
            $query->where('concepto', $filters['concepto']);
        }

        if (! empty($filters['approval_status'])) {
            $query->where('approval_status', $filters['approval_status']);
        }

        if (! empty($filters['estado_pago'])) {
            if ($filters['estado_pago'] === Movimiento::PAYMENT_LIQUIDATED) {
                $query->where(function (Builder $paymentQuery) {
                    $paymentQuery->whereNull('estado_pago')
                        ->orWhere('estado_pago', Movimiento::PAYMENT_LIQUIDATED);
                });
            } else {
                $query->where('estado_pago', $filters['estado_pago']);
            }
        }
    }

    private function normalizarRango(string|CarbonInterface $fechaInicio, string|CarbonInterface $fechaFin): array
    {
        $inicio = $fechaInicio instanceof CarbonInterface
            ? Carbon::instance($fechaInicio)->startOfDay()
            : Carbon::parse($fechaInicio)->startOfDay();

        $fin = $fechaFin instanceof CarbonInterface
            ? Carbon::instance($fechaFin)->endOfDay()
            : Carbon::parse($fechaFin)->endOfDay();

        if ($fin->lt($inicio)) {
            [$inicio, $fin] = [$fin->copy()->startOfDay(), $inicio->copy()->endOfDay()];
        }

        return [$inicio, $fin];
    }

    private function resumenPeriodo(Collection $movimientos, Collection $movimientosFinancieros): array
    {
        $rentas = $this->sumarConcepto($movimientos, 'renta');
        $depositos = $this->sumarConcepto($movimientos, 'deposito');
        $transferenciasInformativas = $movimientos
            ->filter(fn (Movimiento $movimiento) => $this->esTransferenciaInformativa($movimiento))
            ->sum(fn (Movimiento $movimiento) => (float) $movimiento->importe);
        $ingresosReportados = $rentas + $depositos;
        $pagosClienteDa = $this->sumarConcepto($movimientosFinancieros, 'pago_cliente_da');

        $ingresosAfectanSaldo = $this->sumarPorSigno($movimientosFinancieros, 1);
        $gastos = $this->sumarConcepto($movimientosFinancieros, 'gasto');
        $gastosCliente = $this->sumarConcepto($movimientosFinancieros, 'gasto_cliente');
        $igualas = $this->sumarConcepto($movimientosFinancieros, 'iguala');
        $pagosCliente = $this->sumarConcepto($movimientosFinancieros, 'pago_cliente');
        $egresosTotal = $gastos + $gastosCliente + $igualas;
        $liquidados = $this->filtrarLiquidados($movimientosFinancieros);
        $ingresosLiquidados = $this->sumarPorSigno($liquidados, 1);
        $egresosLiquidados = $this->sumarPorSigno($liquidados, -1, ['pago_cliente']);
        $pagosClienteLiquidados = $this->sumarConcepto($liquidados, 'pago_cliente');
        $saldoPeriodoContable = $this->saldoNeto($movimientosFinancieros);
        $saldoPeriodoLiquidado = $this->saldoNeto($liquidados);

        return [
            'rentas' => $rentas,
            'depositos' => $depositos,
            // ingresos_total se conserva como alias financiero para consumidores existentes.
            'ingresos_total' => (float) $ingresosAfectanSaldo,
            'ingresos_afectan_saldo' => (float) $ingresosAfectanSaldo,
            'ingresos_totales_reportados' => (float) $ingresosReportados,
            'transferencias_informativas' => (float) $transferenciasInformativas,
            'total_transferencias' => (float) $transferenciasInformativas,
            'gastos' => $gastos,
            'gastos_cliente' => $gastosCliente,
            'igualas' => $igualas,
            'egresos_total' => $egresosTotal,
            'pagos_cliente' => $pagosCliente,
            'pagos_cliente_da' => $pagosClienteDa,
            'saldo_periodo' => $saldoPeriodoContable,
            'saldo_periodo_contable' => $saldoPeriodoContable,
            'saldo_periodo_liquidado' => $saldoPeriodoLiquidado,
        ];
    }

    private function resumenPendientes(Collection $movimientos): array
    {
        $pendientes = $movimientos->where('estado_pago', Movimiento::PAYMENT_PENDING);

        return [
            'por_cobrar' => $this->sumarPorSigno($pendientes, 1),
            'por_pagar_o_liquidar' => $this->sumarPorSigno($pendientes, -1),
        ];
    }

    private function resumenLiquidados(Collection $movimientos): array
    {
        $liquidados = $this->filtrarLiquidados($movimientos);

        return [
            'ingresos' => $this->sumarPorSigno($liquidados, 1),
            'egresos' => $this->sumarPorSigno($liquidados, -1, ['pago_cliente']),
            'pagos_cliente' => $this->sumarConcepto($liquidados, 'pago_cliente'),
            'pagos_cliente_da' => $this->sumarConcepto($liquidados, 'pago_cliente_da'),
        ];
    }

    private function saldoNeto(Collection $movimientos): float
    {
        return $movimientos->sum(fn (Movimiento $movimiento) => $this->importeConSigno($movimiento));
    }

    private function sumarConcepto(Collection $movimientos, string $concepto): float
    {
        return (float) $movimientos
            ->where('concepto', $concepto)
            ->sum(fn (Movimiento $movimiento) => (float) $movimiento->importe);
    }

    private function importeConSigno(Movimiento $movimiento): float { return $this->signo($movimiento->concepto) * (float) $movimiento->importe; }
    // Conserva el fallback histórico de saldosDisponiblesPorCliente: antes,
    // todo concepto distinto de renta/deposito restaba, salvo el nuevo ingreso.
    private function importeParaSaldoDisponible(Movimiento $movimiento): float { return $this->signoParaSaldoDisponible($movimiento->concepto) * (float) $movimiento->importe; }
    private function signoParaSaldoDisponible(string $concepto): int { return in_array($concepto, ['renta', 'deposito', 'pago_cliente_da'], true) ? 1 : -1; }
    private function signo(string $concepto): int { return match ($concepto) { 'renta', 'deposito', 'pago_cliente_da' => 1, 'gasto', 'gasto_cliente', 'iguala', 'pago_cliente' => -1, default => 0, }; }
    private function sumarPorSigno(Collection $movimientos, int $signo, array $excepto = []): float { return (float) $movimientos->reject(fn (Movimiento $m) => in_array($m->concepto, $excepto, true))->filter(fn (Movimiento $m) => $this->signo($m->concepto) === $signo)->sum(fn (Movimiento $m) => (float) $m->importe); }

    private function filtrarLiquidados(Collection $movimientos): Collection
    {
        return $movimientos->filter(fn (Movimiento $movimiento) => $movimiento->estado_pago === Movimiento::PAYMENT_LIQUIDATED || $movimiento->estado_pago === null);
    }

    private function movimientosQueAfectanSaldo(Collection $movimientos): Collection
    {
        return $movimientos
            ->filter(fn (Movimiento $movimiento) => $movimiento->afecta_saldo_cliente)
            ->reject(fn (Movimiento $movimiento) => $this->esTransferenciaInformativa($movimiento))
            ->values();
    }

    private function esTransferenciaInformativa(Movimiento $movimiento): bool
    {
        return $movimiento->forma_pago === 'transferencia'
            && in_array($movimiento->concepto, ['renta', 'deposito'], true);
    }
}
