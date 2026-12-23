@php($P = \App\Support\PreguntasPrueba::class)
<!DOCTYPE html>
<html lang="es-MX">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Prueba nueva en Vlyyt</title>
</head>
<body style="margin:0;padding:0;background:#f7f6fb;font-family:Arial,Helvetica,sans-serif;color:#1b1530;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f7f6fb;padding:32px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#ffffff;border-radius:20px;overflow:hidden;">
                    <tr>
                        <td style="background:#5b21b6;padding:24px 28px;color:#ffffff;font-size:20px;font-weight:bold;">
                            Prueba nueva: {{ $tenant->nombre_comercial }}
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:28px;font-size:15px;line-height:1.5;">
                            <p style="margin:0 0 6px;"><strong>Nombre:</strong> {{ $datos['nombre'] }} {{ $datos['apellidos'] }}</p>
                            <p style="margin:0 0 6px;"><strong>Celular:</strong> {{ $datos['telefono'] }}</p>
                            <p style="margin:0 0 6px;"><strong>Correo:</strong> {{ $datos['email'] }}</p>
                            <p style="margin:0 0 6px;"><strong>Ciudad:</strong> {{ $ciudad }}</p>
                            <p style="margin:0 0 6px;"><strong>Llegó por:</strong> {{ $datos['origen'] }}{{ !empty($datos['utm_campaign']) ? ' · '.$datos['utm_campaign'] : '' }}</p>
                            <p style="margin:0 0 6px;"><strong>Repartidores hoy:</strong> {{ $P::texto($P::REPARTIDORES_HOY, $datos['repartidores_hoy']) }}</p>
                            <p style="margin:0 0 6px;"><strong>Número exclusivo de WhatsApp:</strong> {{ $P::texto($P::NUMERO_EXCLUSIVO, $datos['numero_exclusivo']) }}</p>
                            <p style="margin:0 0 6px;"><strong>Quién despacha:</strong> {{ $P::texto($P::QUIEN_DESPACHA, $datos['quien_despacha']) }}</p>
                            <p style="margin:0;"><strong>Flotilla:</strong> /{{ $tenant->slug }} · código {{ $tenant->codigo_registro }}</p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:0 28px 24px;font-size:13px;color:#6b6780;">
                            Responde este correo para escribirle directamente.
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
