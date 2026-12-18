<?php

namespace App\Services;

use App\Services\Mail\Smtp2GoMailer;
use App\Services\Payments\PowerTranzConfigResolver;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

class RejectedRefundsReportService
{
    public function __construct(
        private readonly Smtp2GoMailer $mailer,
        private readonly PowerTranzConfigResolver $powerTranz,
    ) {}

    public function send(array $recipients): int
    {
        $today = now('America/El_Salvador')->startOfDay()->toImmutable();
        $paymentReference = DB::table('stj_pedidos_pago')
            ->select('ppa_ref')
            ->whereColumn('ppa_pedido', 'stj_pedidos.ped_id')
            ->where('ppa_estado', 'APROBADA')
            ->orderByDesc('ppa_id')
            ->limit(1);

        $orders = DB::table('stj_pedidos')
            ->leftJoin('stj_paises as pais', 'pais.pai_id', '=', 'stj_pedidos.ped_id_pais')
            ->select('ped_id', 'ped_fecha', 'ped_fecha_devolucion', 'ped_nombres', 'ped_apellidos',
                'ped_origen', 'ped_monto_devolucion', 'ped_rsp_servicio', 'ped_intentos_devolucion_powertranz',
                'pais.pai_nombre', 'pais.pai_codigo')
            ->selectSub($paymentReference, 'referencia_pago')
            ->whereIn('ped_devolucion_realizada', ['NO', 'SI'])
            ->where('ped_monto_devolucion', '>', 0)
            ->whereNotNull('ped_rsp_servicio')
            ->where('ped_fecha_devolucion', '>=', $today->subDays(30))
            ->where('ped_fecha_devolucion', '<', $today->addDay())
            ->lazyById(500, 'ped_id');

        $refunds = [];
        foreach ($orders as $order) {
            $response = $this->decodeResponse($order->ped_rsp_servicio);
            if (($response['Approved'] ?? null) !== false) {
                continue;
            }

            $origin = strtoupper(trim((string) $order->ped_origen));
            $refunds[] = [
                'id' => $order->ped_id,
                'reference' => $response['OrderIdentifier'] ?? $order->referencia_pago,
                'orderDate' => $order->ped_fecha,
                'refundDate' => $order->ped_fecha_devolucion,
                'customer' => trim($order->ped_nombres.' '.$order->ped_apellidos),
                'origin' => $origin,
                'country' => $order->pai_nombre,
                'merchantId' => $this->powerTranz->configuredMerchantId((string) $order->pai_codigo, $origin),
                'amount' => number_format((float) $order->ped_monto_devolucion, 2),
                'currency' => $response['CurrencyCode'] ?? null,
                'code' => $response['IsoResponseCode'] ?? null,
                'message' => $response['ResponseMessage'] ?? null,
                'attempts' => $order->ped_intentos_devolucion_powertranz,
            ];
        }

        if ($refunds === []) {
            return 0;
        }

        $result = $this->mailer->sendHtml(
            $recipients,
            'St. Jack’s | Devoluciones rechazadas',
            view('emails.rejected-refunds-report', ['refunds' => $refunds])->render(),
        );

        if ((int) data_get($result, 'data.succeeded', 0) !== count($recipients)) {
            throw new UnexpectedValueException('SMTP2GO no confirmó el envío a todos los destinatarios.');
        }

        return count($refunds);
    }

    private function decodeResponse(string $raw): array
    {
        $response = json_decode($raw, true);
        if (is_array($response)) {
            return $response;
        }

        // Legacy responses were stored as serialized PHP objects.
        $response = @unserialize(trim($raw), ['allowed_classes' => [\stdClass::class]]);

        return is_array($response) || is_object($response) ? (array) $response : [];
    }
}
