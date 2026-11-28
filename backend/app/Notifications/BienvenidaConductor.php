<?php

declare(strict_types=1);

namespace App\Notifications;

/**
 * Bienvenida de un repartidor que se registró desde la app, al autorizarlo (spec tenant/037, D9 y
 * RN-21). Es el mismo diseño que `CredencialesConductor`, sin contraseña: él la creó al
 * registrarse.
 */
class BienvenidaConductor extends CredencialesConductor
{
    public function __construct(
        private readonly string $flotilla,
        string $codigo,
        string $email,
        ?string $nombreConductor = null,
        ?string $logoUrl = null,
    ) {
        parent::__construct($flotilla, $codigo, $email, null, $nombreConductor, $logoUrl);
    }

    protected function asunto(): string
    {
        return "Ya puedes trabajar con {$this->flotilla}";
    }
}
