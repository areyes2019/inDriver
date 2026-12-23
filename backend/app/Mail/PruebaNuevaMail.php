<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\Tenant;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Aviso a ADMIN_CENTRAL de cada prueba nueva (spec 051, A-20 y RN-24). "Responder" le contesta al
 * prospecto.
 */
class PruebaNuevaMail extends Mailable
{
    /**
     * @param  array<string, mixed>  $datos  Los de la verificación.
     */
    public function __construct(public readonly Tenant $tenant, public readonly array $datos) {}

    public function envelope(): Envelope
    {
        $remitente = config('pide.codigo.remitente') ?: config('mail.from.address');

        return new Envelope(
            from: new Address((string) $remitente, 'Vlyyt'),
            replyTo: [new Address((string) $this->datos['email'], trim("{$this->datos['nombre']} {$this->datos['apellidos']}"))],
            subject: "Prueba nueva: {$this->tenant->nombre_comercial}",
        );
    }

    public function content(): Content
    {
        $ciudad = config("prueba.ciudades.{$this->datos['ciudad']}.nombre", $this->datos['ciudad']);

        return new Content(view: 'mail.prueba-nueva', text: 'mail.prueba-nueva-texto', with: [
            'tenant' => $this->tenant,
            'datos' => $this->datos,
            'ciudad' => $ciudad,
        ]);
    }
}
