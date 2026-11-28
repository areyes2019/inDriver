{{-- Texto plano: sin escapar, para que la contraseña salga tal cual aunque traiga < o & (spec tenant/036, RN-15). --}}
{!! $nombre ? "¡Bienvenido, {$nombre}!" : '¡Bienvenido!' !!}

@if ($password === null)
Tu cuenta de repartidor en {!! $flotilla !!} ya fue autorizada.
@else
Ya se creó tu acceso como repartidor de {!! $flotilla !!}.
@endif

@if ($urlPlayStore)
Descarga la app Panda Express en Google Play:
{!! $urlPlayStore !!}
@else
Busca la app Panda Express en Google Play y descárgala.
@endif

Al abrirla, entra con estos datos:

Código de flotilla: {!! $codigo !!}
Correo: {!! $email !!}
@if ($password === null)

Entra con el correo y la contraseña que creaste al registrarte. Si no la recuerdas, usa «¿Olvidaste tu contraseña?» en la app.
@else
Contraseña: {!! $password !!}

Te recomendamos cambiar tu contraseña después de entrar.
@endif

Saludos,
El equipo de {!! $flotilla !!}

--
Enviado por Moto Panda · motopanda.mx
