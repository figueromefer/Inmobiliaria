<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('reporte_entregas', function (Blueprint $table) {
            $table->decimal('saldo_disponible_cierre', 14, 2)->nullable();
            $table->json('saldo_pagos_snapshot')->nullable();
            $table->json('atribucion_snapshot')->nullable();
        });
        Schema::create('pago_cliente_periodos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cliente_id')->constrained('clientes', 'pk_cliente')->restrictOnDelete();
            $table->string('mes_referencia', 7);
            $table->foreignId('reporte_entrega_id')->nullable()->constrained('reporte_entregas')->restrictOnDelete();
            $table->decimal('saldo_referencia', 14, 2);
            $table->json('pagos_base_snapshot');
            $table->foreignId('confirmado_por')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['cliente_id', 'mes_referencia'], 'pago_cliente_periodo_unico');
        });
        Schema::table('movimientos', function (Blueprint $table) {
            $table->foreignId('pago_cliente_periodo_id')->nullable()->constrained('pago_cliente_periodos')->restrictOnDelete();
        });
    }
    public function down(): void
    {
        Schema::table('movimientos', function (Blueprint $table) { $table->dropConstrainedForeignId('pago_cliente_periodo_id'); });
        Schema::dropIfExists('pago_cliente_periodos');
        Schema::table('reporte_entregas', function (Blueprint $table) { $table->dropColumn(['saldo_disponible_cierre', 'saldo_pagos_snapshot', 'atribucion_snapshot']); });
    }
};
