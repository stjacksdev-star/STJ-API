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

        $this->travelTo(now('America/El_Salvador')->setDate(2026, 12, 18)->setTime(11, 30));
        config([
            'rejected_refunds_report.to' => ['reports@example.com'],
            'powertranz.credentials.sv.id' => 'SV-WEB-MERCHANT',
            'powertranz.app_credentials.sv.id' => 'SV-APP-MERCHANT',
            'powertranz.credentials.gt.id' => 'GT-MERCHANT',
        ]);
        Schema::create('stj_paises', function (Blueprint $table) {
            $table->id('pai_id');
            $table->string('pai_codigo');
            $table->string('pai_nombre');
        });
        DB::table('stj_paises')->insert([
            ['pai_id' => 1, 'pai_codigo' => 'SV', 'pai_nombre' => 'El Salvador'],
            ['pai_id' => 2, 'pai_codigo' => 'GT', 'pai_nombre' => 'Guatemala'],
        ]);
        Schema::create('stj_pedidos', function (Blueprint $table) {
            $table->id('ped_id');
            $table->unsignedBigInteger('ped_id_pais');
            $table->string('ped_origen');
            $table->string('ped_nombres');
            $table->string('ped_apellidos');
            $table->dateTime('ped_fecha');
            $table->string('ped_devolucion_realizada');
            $table->decimal('ped_monto_devolucion', 10, 2);
            $table->dateTime('ped_fecha_devolucion');
            $table->text('ped_rsp_servicio')->nullable();
            $table->unsignedTinyInteger('ped_intentos_devolucion_powertranz')->default(0);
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
        ]), ['ped_origen' => 'APP', 'ped_intentos_devolucion_powertranz' => 5]);
        DB::table('stj_pedidos_pago')->insert([
            'ppa_pedido' => $id, 'ppa_estado' => 'APROBADA', 'ppa_ref' => 'STJ-MODERN',
        ]);
        $this->addRefund('SI', serialize((object) ['Approved' => false, 'OrderIdentifier' => 'STJ-LEGACY']), [
            'ped_fecha_devolucion' => '2026-11-18 00:00:00',
        ]);
        $this->addRefund('NO', json_encode(['Approved' => false, 'OrderIdentifier' => 'STJ-GT']), [
            'ped_id_pais' => 2, 'ped_origen' => 'APP',
        ]);
        $this->addRefund('NO', json_encode(['Approved' => false, 'OrderIdentifier' => 'STJ-OLD']), [
            'ped_fecha_devolucion' => '2026-11-17 23:59:59',
        ]);
        $this->addRefund('NO', json_encode(['Approved' => false, 'OrderIdentifier' => 'STJ-FUTURE']), [
            'ped_fecha_devolucion' => '2026-12-19 00:00:00',
        ]);
        $this->addRefund('SI', json_encode(['Approved' => true, 'OrderIdentifier' => 'STJ-APPROVED']));

        $mailer = Mockery::mock(Smtp2GoMailer::class);
        $mailer->shouldReceive('sendHtml')->once()->withArgs(function ($to, $subject, $html): bool {
            return $to === ['reports@example.com']
                && str_contains($subject, 'Devoluciones rechazadas')
                && str_contains($html, 'STJ-MODERN')
                && str_contains($html, 'STJ-LEGACY')
                && str_contains($html, '2026-11-18 00:00:00')
                && str_contains($html, '2026-11-16 12:00:00')
                && str_contains($html, 'María Pérez')
                && str_contains($html, '26.44')
                && str_contains($html, 'El Salvador')
                && str_contains($html, 'Guatemala')
                && str_contains($html, 'SV-APP-MERCHANT')
                && str_contains($html, 'SV-WEB-MERCHANT')
                && str_contains($html, 'GT-MERCHANT')
                && str_contains($html, '&lt;Issuer decline&gt;')
                && preg_match('~<td>&lt;Issuer decline&gt;</td>\s*<td>5</td>~', $html) === 1
                && ! str_contains($html, 'STJ-OLD')
                && ! str_contains($html, 'STJ-FUTURE')
                && ! str_contains($html, 'STJ-APPROVED');
        })->andReturn(['data' => ['succeeded' => 1]]);
        $this->instance(Smtp2GoMailer::class, $mailer);

        $this->artisan('reports:rejected-refunds')
            ->expectsOutput('Reporte enviado. Devoluciones rechazadas: 3.')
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

    private function addRefund(string $status, ?string $response, array $attributes = []): int
    {
        return DB::table('stj_pedidos')->insertGetId($attributes + [
            'ped_id_pais' => 1,
            'ped_origen' => 'WEB',
            'ped_nombres' => 'María',
            'ped_apellidos' => 'Pérez',
            'ped_fecha' => '2026-11-16 12:00:00',
            'ped_devolucion_realizada' => $status,
            'ped_monto_devolucion' => 26.44,
            'ped_fecha_devolucion' => '2026-12-18 00:00:00',
            'ped_rsp_servicio' => $response,
        ]);
    }
}
