<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Migración aditiva: diferencia entre la apertura de un turno y lo que dejó en caja el
 * turno anterior (alerta de arqueo entre turnos, aparte de las ventas y del sobrante o
 * faltante de cada turno). Vacía en los turnos anteriores a este cambio y cuando el turno
 * anterior no guardó lo dejado. No modifica datos guardados. Mismo esquema que CajaPOS.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('turnos_caja', 'diferencia_apertura')) {
            Schema::table('turnos_caja', function (Blueprint $table) {
                $table->decimal('diferencia_apertura', 10, 2)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('turnos_caja', 'diferencia_apertura')) {
            Schema::table('turnos_caja', function (Blueprint $table) {
                $table->dropColumn('diferencia_apertura');
            });
        }
    }
};
