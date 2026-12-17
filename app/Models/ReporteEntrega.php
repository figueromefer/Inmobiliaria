<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReporteEntrega extends Model
{
    protected $table = 'reporte_entregas';
    protected $guarded = [];
    protected $casts = ['cerrado_at' => 'datetime', 'reabierto_at' => 'datetime', 'fecha_desde' => 'date', 'fecha_hasta' => 'date', 'saldo_pagos_snapshot' => 'array', 'atribucion_snapshot' => 'array'];

    public function movimientos()
    {
        return $this->belongsToMany(Movimiento::class, 'reporte_entrega_movimientos', 'reporte_entrega_id', 'movimiento_id');
    }
}
