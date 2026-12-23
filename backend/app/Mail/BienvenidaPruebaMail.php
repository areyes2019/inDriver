<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\Tenant;
use App\Support\SoporteWhatsapp;
use App\Support\UrlPanelTenant;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Bienvenida al prospecto que creó su flotilla de prueba (spec 051, A-21, RN-23 y RN-27). Sin
 * contraseña: la eligió él.
 */
class BienvenidaPruebaMail extends Mailable
{
    public function __construct(public readonly Tenant $tenant, public readonly string $nombre) {}

    public function envelope(): Envelope
    {
        $remitente = config('pide.codigo.remitente') ?: config('mail.from.address');

        return new Envelope(
            from: new Address((string) $remitente, 'Vlyyt'),
            subject: "Tu prueba de Vlyyt está lista, {$this->nombre}",
        );
    }

    public function content(): Content
    {
        $datos = [
            'nombre' => $this->nombre,
            'negocio' => (string) $this->tenant->nombre_comercial,
            'urlPanel' => UrlPanelTenant::login((string) $this->tenant->slug),
            'codigo' => (string) $this->tenant->codigo_registro,
            'enlaceApp' => (string) config('prueba.enlace_app'),
            'soporteVisible' => SoporteWhatsapp::visible(),
            'soporteEnlace' => SoporteWhatsapp::enlace("Hola, tengo una duda sobre mi prueba de Vlyyt ({$this->tenant->nombre_comercial})"),
        ];

        return new Content(view: 'mail.bienvenida-prueba', text: 'mail.bienvenida-prueba-texto', with: $datos);
    }
}
