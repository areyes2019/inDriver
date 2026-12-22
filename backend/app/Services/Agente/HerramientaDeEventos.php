<?php

declare(strict_types=1);

namespace App\Services\Agente;

/**
 * Marca las herramientas de los avisos por eventos operativos (spec tenant/050, §5.8). Solo se
 * ofrecen con la política de eventos, nunca en una plática de WhatsApp: hablan de repartidores y del
 * despacho, que no son asunto del cliente, y no suman al límite de herramientas estrictas de la
 * plática.
 */
interface HerramientaDeEventos {}
