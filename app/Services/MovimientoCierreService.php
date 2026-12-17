<?php

namespace App\Services;

use App\Models\Movimiento;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MovimientoCierreService
{
    public function bloqueado(int $id): bool
    {
        return DB::table('reporte_entrega_movimientos as rm')->join('reporte_entregas as r', 'r.id', '=', 'rm.reporte_entrega_id')
            ->where('rm.movimiento_id', $id)->whereNull('r.reabierto_at')->lockForUpdate()->first() !== null;
    }

    /** The caller must hold a row lock inside a transaction. */
    public function assertEditable(Movimiento $movimiento): void
    {
        if ($this->bloqueado($movimiento->id)) {
            throw ValidationException::withMessages(['movimiento' => 'El movimiento pertenece a un reporte entregado. Un administrador debe reabrirlo antes de modificarlo.']);
        }
    }
}
