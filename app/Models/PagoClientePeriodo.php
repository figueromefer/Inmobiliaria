<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PagoClientePeriodo extends Model
{
    protected $table = 'pago_cliente_periodos';
    protected $guarded = [];
    protected $casts = ['saldo_referencia' => 'decimal:2', 'pagos_base_snapshot' => 'array'];
    public function reporte() { return $this->belongsTo(ReporteEntrega::class, 'reporte_entrega_id'); }
    public function pagos() { return $this->hasMany(Movimiento::class, 'pago_cliente_periodo_id'); }
}
