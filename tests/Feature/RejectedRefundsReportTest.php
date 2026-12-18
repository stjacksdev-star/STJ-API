<?php

namespace Tests\Feature;

use App\Services\Mail\Smtp2GoMailer;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class RejectedRefundsReportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['rejected_refunds_report.to' => ['reports@example.com']]);
        Schema::create('stj_pedidos', function (Blueprint $table) {
            $table->id('ped_id');
            $table->string('ped_devolucion_realizada');
            $table->decimal('ped_monto_devolucion', 10, 2);
            $table->dateTime('ped_fecha_devolucion');
            $table->text('ped_rsp_servicio')->nullable();
        });
        Schema::create('stj_pedidos_pago', function (Blueprint $table) {
            $table->id('ppa_id');
            $table->unsignedBigInteger('ppa_pedido');
            $table->string('ppa_estado');
            $table->string('ppa_ref');
        });
    }

    public function test_command_sends_one_report_for_json_and_legacy_rejections(): void
    {
        $id = $this->addRefund('NO', json_encode([
            'Approved' => false, 'IsoResponseCode' => '61', 'ResponseMessage' => '<Issuer decline>',
        ]));
        DB::table('stj_pedidos_pago')->insert([
            'ppa_pedido' => $id, 'ppa_estado' => 'APROBADA', 'ppa_ref' => 'STJ-MODERN',
        ]);
        $this->addRefund('SI', serialize((object) ['Approved' => false, 'OrderIdentifier' => 'STJ-LEGACY']));
        $this->addRefund('SI', json_encode(['Approved' => true, 'OrderIdentifier' => 'STJ-APPROVED']));

        $mailer = Mockery::mock(Smtp2GoMailer::class);
        $mailer->shouldReceive('sendHtml')->once()->withArgs(function ($to, $subject, $html): bool {
            return $to === ['reports@example.com']
                && str_contains($subject, 'Devoluciones rechazadas')
                && str_contains($html, 'STJ-MODERN')
                && str_contains($html, 'STJ-LEGACY')
                && str_contains($html, '2026-09-01')
                && str_contains($html, '&lt;Issuer decline&gt;')
                && ! str_contains($html, 'STJ-APPROVED');
        })->andReturn(['data' => ['succeeded' => 1]]);
        $this->instance(Smtp2GoMailer::class, $mailer);

        $this->artisan('reports:rejected-refunds')
            ->expectsOutput('Reporte enviado. Devoluciones rechazadas: 2.')
            ->assertSuccessful();
    }

    public function test_command_skips_mail_without_an_explicit_rejection(): void
    {
        $this->addRefund('NO', null);
        $this->addRefund('NO', 'respuesta invalida');
        $this->addRefund('SI', json_encode(['Approved' => true]));
        $mailer = Mockery::mock(Smtp2GoMailer::class);
        $mailer->shouldNotReceive('sendHtml');
        $this->instance(Smtp2GoMailer::class, $mailer);

        $this->artisan('reports:rejected-refunds')
            ->expectsOutput('No hay devoluciones rechazadas. No se envió correo.')
            ->assertSuccessful();
    }

    private function addRefund(string $status, ?string $response): int
    {
        return DB::table('stj_pedidos')->insertGetId([
            'ped_devolucion_realizada' => $status,
            'ped_monto_devolucion' => 26.44,
            'ped_fecha_devolucion' => '2026-09-01 00:00:00',
            'ped_rsp_servicio' => $response,
        ]);
    }
}
