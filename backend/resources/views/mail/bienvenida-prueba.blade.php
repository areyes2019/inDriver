<!DOCTYPE html>
<html lang="es-MX">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tu prueba de Vlyyt está lista</title>
</head>
<body style="margin:0;padding:0;background:#f7f6fb;font-family:Arial,Helvetica,sans-serif;color:#1b1530;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f7f6fb;padding:32px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#ffffff;border-radius:20px;overflow:hidden;">
                    <tr>
                        <td style="background:#5b21b6;padding:24px 28px;color:#ffffff;font-size:20px;font-weight:bold;">
                            ¡Bienvenido a Vlyyt, {{ $nombre }}!
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:28px;font-size:15px;line-height:1.5;">
                            <p style="margin:0 0 16px;">Tu flotilla <strong>{{ $negocio }}</strong> ya está lista, con <strong>100 envíos sin costo</strong> y espacio para 10 repartidores.</p>
                            <p style="margin:0 0 22px;">
                                <a href="{{ $urlPanel }}" style="display:inline-block;background:#5b21b6;color:#ffffff;text-decoration:none;padding:12px 22px;border-radius:12px;font-weight:bold;">Entrar a mi Panel</a>
                            </p>
                            <p style="margin:0 0 6px;"><strong>Para sumar a tus repartidores:</strong></p>
                            <p style="margin:0 0 6px;">1. Que descarguen la app: <a href="{{ $enlaceApp }}" style="color:#5b21b6;">{{ $enlaceApp }}</a></p>
                            <p style="margin:0 0 22px;">2. Que se registren con el código de tu flotilla: <strong style="font-size:18px;letter-spacing:2px;">{{ $codigo }}</strong></p>
                            <p style="margin:0;color:#3d3854;">Entras con tu correo y la contraseña que elegiste.</p>
                        </td>
                    </tr>
                    @if ($soporteEnlace)
                        <tr>
                            <td style="padding:0 28px 24px;font-size:14px;color:#3d3854;">
                                ¿Dudas? Escríbenos por WhatsApp al <a href="{{ $soporteEnlace }}" style="color:#5b21b6;font-weight:bold;">{{ $soporteVisible }}</a>
                            </td>
                        </tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
