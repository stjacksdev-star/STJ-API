<?php

namespace App\Services;

use App\Services\Mail\Smtp2GoMailer;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

class RejectedRefundsReportService
{
    public function __construct(private readonly Smtp2GoMailer $mailer) {}

    public function send(array $recipients): int
    {
        $paymentReference = DB::table('stj_pedidos_pago')
            ->select('ppa_ref')
            ->whereColumn('ppa_pedido', 'stj_pedidos.ped_id')
            ->where('ppa_estado', 'APROBADA')
            ->orderByDesc('ppa_id')
            ->limit(1);

        $orders = DB::table('stj_pedidos')
            ->select('ped_id', 'ped_fecha_devolucion', 'ped_monto_devolucion', 'ped_rsp_servicio')
            ->selectSub($paymentReference, 'referencia_pago')
            ->whereIn('ped_devolucion_realizada', ['NO', 'SI'])
            ->where('ped_monto_devolucion', '>', 0)
            ->whereNotNull('ped_rsp_servicio')
            ->lazyById(500, 'ped_id');

        $refunds = [];
        foreach ($orders as $order) {
            $response = $this->decodeResponse($order->ped_rsp_servicio);
            if (($response['Approved'] ?? null) !== false) {
                continue;
            }

            $refunds[] = [
                'id' => $order->ped_id,
                'reference' => $response['OrderIdentifier'] ?? $order->referencia_pago,
                'date' => $order->ped_fecha_devolucion,
                'amount' => number_format((float) $order->ped_monto_devolucion, 2),
                'currency' => $response['CurrencyCode'] ?? null,
                'code' => $response['IsoResponseCode'] ?? null,
                'message' => $response['ResponseMessage'] ?? null,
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
