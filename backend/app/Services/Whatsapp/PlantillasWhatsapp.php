<?php

declare(strict_types=1);

namespace App\Services\Whatsapp;

/**
 * Las plantillas de utilidad de los avisos de pedidos del Panel (spec tenant/031, RN-49 y D20).
 *
 * El texto vive solo aquí: `whatsapp:crear-plantillas` lo da de alta en Meta y los avisos lo usan,
 * así que no puede haber diferencias entre lo aprobado y lo que se manda. Cambiar un texto obliga a
 * cambiar también el nombre (por ejemplo `_v2`): Meta vuelve a revisar una plantilla editada y,
 * mientras tanto, la vieja sigue siendo la aprobada.
 */
final class PlantillasWhatsapp
{
    public const IDIOMA = 'es_MX';

    public const ASIGNADO = 'pedido_asignado_v1';

    public const ENTREGADO = 'pedido_entregado_v1';

    /** Cambio de ruta, flujo simple (spec tenant/046, §9, plantilla 1). */
    public const CAMBIO_RUTA_AUTORIZAR = 'cambio_ruta_autorizar_v1';

    /** Cambio de ruta con opciones de pago y teléfono del receptor (§9, plantilla 2). */
    public const CAMBIO_RUTA_OPCIONES = 'cambio_ruta_opciones_v1';

    /** Cambio de ruta con opciones de pago, sin teléfono del receptor (§9, plantilla 3). */
    public const CAMBIO_RUTA_OPCIONES_SIN_RECEPTOR = 'cambio_ruta_opciones_sin_receptor_v1';

    /** Al receptor, para que acepte pagar el adicional (§9, plantilla 4). */
    public const CAMBIO_RUTA_RECEPTOR = 'cambio_ruta_receptor_v1';

    /** A quien recibe, cuando el envío va en camino (spec tenant/031, D30 y RN-84). */
    public const RECIBE_EN_CAMINO = 'recibe_en_camino_v1';

    /**
     * El código del formulario "Quiero una prueba" (spec 051, D-02; tenant/031 RN-179). Es de
     * Autenticación, no de utilidad: no va en `PLANTILLAS` y la da de alta `whatsapp:plantilla-codigo-prueba`.
     */
    public const CODIGO_PRUEBA = 'vlyyt_codigo_prueba';

    /**
     * nombre => [texto con {{n}}, ejemplo de cada variable, y los botones de respuesta rápida si los
     * lleva]. Meta exige un ejemplo por variable. Los botones se mandan con un `payload` propio de
     * cada envío (spec tenant/046, RN-37), en el mismo orden que aquí.
     *
     * @var array<string, array{texto: string, ejemplo: list<string>, botones?: list<string>}>
     */
    public const PLANTILLAS = [
        self::ASIGNADO => [
            'texto' => 'Hola {{1}}, tu envío {{2}} ya tiene repartidor: {{3}} va por el paquete.',
            'ejemplo' => ['Abdias', 'PED-000012', 'Juan'],
        ],
        self::ENTREGADO => [
            'texto' => 'Hola {{1}}, tu envío {{2}} ya fue entregado.',
            'ejemplo' => ['Abdias', 'PED-000012'],
        ],
        self::RECIBE_EN_CAMINO => [
            'texto' => "Hola {{1}}, {{2}} te manda un paquete con {{3}}. {{4}} ya va en camino a entregártelo. Folio {{5}}.\n\nSi no quieres estos avisos, responde BAJA.",
            'ejemplo' => ['Ana', 'Café Luna', 'Moto Panda', 'Juan', 'PED-000012'],
        ],
        self::CAMBIO_RUTA_AUTORIZAR => [
            'texto' => "*Solicitud de cambio de ruta*\n\n🐼 Tu envío {{1}} tiene un cambio: {{2}}.\n\nNueva distancia: {{3}}.\n*Tarifa: {{4}}.*\n\n¿Autorizas el cambio? Tienes 5 minutos para responder.",
            'ejemplo' => ['PED-000142', 'entrega en Av. Tecnológico 100, Col. Alameda', '9 km (antes 6 km)', '$75 MXN (antes $60, +$15)'],
            'botones' => ['Autorizar cambio', 'Rechazar cambio'],
        ],
        self::CAMBIO_RUTA_OPCIONES => [
            'texto' => "*Solicitud de cambio de ruta*\n\n🐼 Tu envío {{1}} tiene un cambio: {{2}}.\n\nNueva distancia: {{3}}.\n*Tarifa: {{4}}.*\n\nPara aplicarlo, elige quién cubre la diferencia: el receptor al recibir, o un pago acordado con la flotilla. Tienes 5 minutos para responder.",
            'ejemplo' => ['PED-000142', 'entrega en Av. Tecnológico 100, Col. Alameda', '9 km (antes 6 km)', '$75 MXN (antes $60, +$15)'],
            'botones' => ['Paga el receptor', 'Pago por acuerdo', 'Rechazar cambio'],
        ],
        self::CAMBIO_RUTA_OPCIONES_SIN_RECEPTOR => [
            'texto' => "*Solicitud de cambio de ruta*\n\n🐼 Tu envío {{1}} tiene un cambio: {{2}}.\n\nNueva distancia: {{3}}.\n*Tarifa: {{4}}.*\n\nPara aplicarlo, la diferencia se cubre con un pago acordado con la flotilla. Tienes 5 minutos para responder.",
            'ejemplo' => ['PED-000142', 'entrega en Av. Tecnológico 100, Col. Alameda', '9 km (antes 6 km)', '$75 MXN (antes $60, +$15)'],
            'botones' => ['Pago por acuerdo', 'Rechazar cambio'],
        ],
        self::CAMBIO_RUTA_RECEPTOR => [
            'texto' => "*Envío para ti con cambio de ruta*\n\n🐼 El envío {{1}} para ti cambió: {{2}}.\n\nPara aplicarlo, al recibirlo pagarás {{3}} adicionales al repartidor, en efectivo.\n\n¿Aceptas? Tienes unos minutos para responder.",
            'ejemplo' => ['PED-000142', 'entrega en Av. Tecnológico 100, Col. Alameda', '$15 MXN'],
            'botones' => ['Acepto pagar', 'No acepto'],
        ],
    ];
}
