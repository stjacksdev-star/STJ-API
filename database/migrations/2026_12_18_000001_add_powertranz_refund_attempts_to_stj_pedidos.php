<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('stj_pedidos')) {
            return;
        }

        if (! Schema::hasColumn('stj_pedidos', 'ped_intentos_devolucion_powertranz')) {
            Schema::table('stj_pedidos', function (Blueprint $table) {
                $table->unsignedTinyInteger('ped_intentos_devolucion_powertranz')->default(0);
            });
        }

        // Historical responses were overwritten, so a rejection has no reliable attempt count.
        DB::table('stj_pedidos')->where('ped_devolucion_realizada', 'NO')
            ->where('ped_intentos_devolucion_powertranz', 0)
            ->where('ped_rsp_servicio', 'like', '%STJ-REFUND-%')
            ->select('ped_id', 'ped_rsp_servicio')
            ->chunkById(500, function ($orders): void {
                $rejectedIds = $orders->filter(function ($order): bool {
                    $response = json_decode($order->ped_rsp_servicio, true);

                    return ($response['Approved'] ?? null) === false
                        && str_starts_with((string) ($response['ExternalIdentifier'] ?? ''), 'STJ-REFUND-'.$order->ped_id.'-');
                })->pluck('ped_id');

                DB::table('stj_pedidos')->whereIn('ped_id', $rejectedIds)
                    ->where('ped_devolucion_realizada', 'NO')
                    ->where('ped_intentos_devolucion_powertranz', 0)
                    ->update(['ped_intentos_devolucion_powertranz' => 5]);
            }, 'ped_id');
    }

    public function down(): void
    {
        if (Schema::hasColumn('stj_pedidos', 'ped_intentos_devolucion_powertranz')) {
            Schema::table('stj_pedidos', function (Blueprint $table) {
                $table->dropColumn('ped_intentos_devolucion_powertranz');
            });
        }
    }
};
