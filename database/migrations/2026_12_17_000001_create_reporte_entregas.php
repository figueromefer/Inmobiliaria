<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('reporte_entregas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cliente_id')->constrained('clientes', 'pk_cliente')->restrictOnDelete();
            $table->string('mes_referencia', 7);
            $table->date('fecha_desde');
            $table->date('fecha_hasta');
            $table->foreignId('cerrado_por')->constrained('users')->restrictOnDelete();
            $table->timestamp('cerrado_at');
            $table->foreignId('reabierto_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reabierto_at')->nullable();
            $table->longText('html_snapshot');
            $table->timestamps();
            $table->index(['cliente_id', 'mes_referencia', 'reabierto_at']);
        });
        Schema::create('reporte_entrega_movimientos', function (Blueprint $table) {
            $table->foreignId('reporte_entrega_id')->constrained('reporte_entregas')->restrictOnDelete();
            $table->id();
            $table->foreignId('movimiento_id')->nullable()->constrained('movimientos')->nullOnDelete();
            $table->unsignedBigInteger('movimiento_id_original');
            $table->unique(['reporte_entrega_id', 'movimiento_id_original'], 'reporte_entrega_movimiento_unico');
            $table->index('movimiento_id');
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('reporte_entrega_movimientos');
        Schema::dropIfExists('reporte_entregas');
    }
};
