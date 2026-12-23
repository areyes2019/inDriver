¡Bienvenido a Vlyyt, {{ $nombre }}!

Tu flotilla {{ $negocio }} ya está lista, con 100 envíos sin costo y espacio para 10 repartidores.

Entra a tu Panel: {{ $urlPanel }}

Para sumar a tus repartidores:
1. Que descarguen la app: {{ $enlaceApp }}
2. Que se registren con el código de tu flotilla: {{ $codigo }}

Entras con tu correo y la contraseña que elegiste.
@if ($soporteEnlace)

¿Dudas? Escríbenos por WhatsApp al {{ $soporteVisible }}: {{ $soporteEnlace }}
@endif
