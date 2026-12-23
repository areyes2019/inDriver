@php($P = \App\Support\PreguntasPrueba::class)
Prueba nueva: {{ $tenant->nombre_comercial }}

Nombre: {{ $datos['nombre'] }} {{ $datos['apellidos'] }}
Celular: {{ $datos['telefono'] }}
Correo: {{ $datos['email'] }}
Ciudad: {{ $ciudad }}
Llegó por: {{ $datos['origen'] }}{{ !empty($datos['utm_campaign']) ? ' · '.$datos['utm_campaign'] : '' }}
Repartidores hoy: {{ $P::texto($P::REPARTIDORES_HOY, $datos['repartidores_hoy']) }}
Número exclusivo de WhatsApp: {{ $P::texto($P::NUMERO_EXCLUSIVO, $datos['numero_exclusivo']) }}
Quién despacha: {{ $P::texto($P::QUIEN_DESPACHA, $datos['quien_despacha']) }}
Flotilla: /{{ $tenant->slug }} · código {{ $tenant->codigo_registro }}

Responde este correo para escribirle directamente.
