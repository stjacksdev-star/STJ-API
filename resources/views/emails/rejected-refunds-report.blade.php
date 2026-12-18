<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Devoluciones rechazadas</title>
</head>
<body style="font-family:Arial,sans-serif;color:#222">
    <h2>Devoluciones rechazadas</h2>
    <p>Devoluciones de los últimos 30 días con rechazo registrado por la pasarela: {{ count($refunds) }}.</p>
    <table cellpadding="8" cellspacing="0" border="1" style="border-collapse:collapse;border-color:#ddd">
        <thead style="background:#f2f2f2;text-align:left">
            <tr>
                <th>ID del pedido</th>
                <th>Referencia</th>
                <th>Fecha del pedido</th>
                <th>Fecha de devolución</th>
                <th>Nombre del cliente</th>
                <th>País del pedido</th>
                <th>Origen del pedido</th>
                <th>Cuenta St Jacks Powertranz</th>
                <th>Monto de devolución</th>
                <th>Moneda (ISO)</th>
                <th>Código de respuesta</th>
                <th>Mensaje de la pasarela</th>
                <th>Reintentos</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($refunds as $refund)
                <tr>
                    <td>{{ $refund['id'] }}</td>
                    <td>{{ $refund['reference'] ?? 'N/D' }}</td>
                    <td>{{ $refund['orderDate'] ?? 'N/D' }}</td>
                    <td>{{ $refund['refundDate'] }}</td>
                    <td>{{ $refund['customer'] ?: 'N/D' }}</td>
                    <td>{{ $refund['country'] ?? 'N/D' }}</td>
                    <td>{{ $refund['origin'] ?: 'N/D' }}</td>
                    <td>{{ $refund['merchantId'] ?? 'N/D' }}</td>
                    <td>{{ $refund['amount'] }}</td>
                    <td>{{ $refund['currency'] ?? 'N/D' }}</td>
                    <td>{{ $refund['code'] ?? 'N/D' }}</td>
                    <td>{{ $refund['message'] ?? 'N/D' }}</td>
                    <td>{{ $refund['attempts'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
