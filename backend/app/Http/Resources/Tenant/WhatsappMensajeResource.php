<?php

declare(strict_types=1);

namespace App\Http\Resources\Tenant;

use App\Console\Commands\PurgarMensajesWhatsapp;
use App\Models\Tenant\AgenteEjecucion;
use App\Models\Tenant\WhatsappMensaje;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Un mensaje tal como se ve en la bandeja del Panel (spec tenant/031, RN-56).
 *
 * @mixin WhatsappMensaje
 */
class WhatsappMensajeResource extends JsonResource
{
    /** Lo que se espera a que un archivo del cliente baje de Meta antes de darlo por perdido. */
    private const MINUTOS_DESCARGA = 10;

    /**
     * @param  array<string, string>  $folios  wamid de un aviso => folio de su pedido
     * @param  array<string, mixed>|null  $agente  spec tenant/047 v1.4: lo que hizo el agente de logística con el mensaje
     *                                             del cliente que esta respuesta contesta (`AgenteEjecucionResource`)
     */
    public function __construct(WhatsappMensaje $mensaje, private readonly array $folios = [], private readonly ?array $agente = null)
    {
        parent::__construct($mensaje);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $tieneUbicacion = $this->latitud !== null && $this->longitud !== null;

        return [
            'id_mensaje' => $this->id_mensaje,
            'autor' => $this->autor(),
            'nombre_usuario' => $this->usuario !== null ? trim($this->usuario->nombre.' '.$this->usuario->apellido_paterno) : null,
            'tipo' => $this->tipo,
            'texto' => $this->texto,
            // RN-56 y RN-30: pasados los 90 días la fila sigue, pero su contenido ya no.
            'borrado' => $this->texto === null && ! $tieneUbicacion && $this->archivo_ruta === null
                && $this->enviado_en->lt(now()->subDays(PurgarMensajesWhatsapp::RETENCION_DIAS)),
            'mapa_url' => $tieneUbicacion ? "https://www.google.com/maps?q={$this->latitud},{$this->longitud}" : null,
            'boton' => $this->boton,
            'folio' => $this->folios[$this->wamid] ?? null,
            'estado_envio' => $this->estado_envio,
            'enviado_en' => $this->enviado_en,
            'archivo' => $this->archivo(),
            // spec 031 v1.10, RN-147: TRANSCRITO, LARGO, VACIO, FALLO o nulo (sin intentar).
            'audio_estado' => $this->audio_estado,
            // spec tenant/047 v1.4: "🤖 Agente" o "respaldo del agente", con su Ver detalle.
            'agente' => $this->agente,
        ];
    }

    /**
     * spec tenant/047, D-47: la imagen, el documento o el audio (spec 031 v1.10) del mensaje. `estado` dice si ya se puede ver
     * (`listo`), si todavía baja de Meta (`descargando`, los primeros minutos), si no se pudo
     * (`fallido`) o si ya se borró por los 90 días (`borrado`, RN-98).
     *
     * @return array{ruta: string|null, nombre: string|null, mime: string|null, bytes: int|null, estado: string}|null
     */
    private function archivo(): ?array
    {
        if (! in_array($this->tipo, [WhatsappMensaje::TIPO_IMAGEN, WhatsappMensaje::TIPO_DOCUMENTO, WhatsappMensaje::TIPO_AUDIO], true)) {
            return null;
        }

        $estado = match (true) {
            $this->archivo_ruta !== null => 'listo',
            $this->enviado_en->lt(now()->subDays(PurgarMensajesWhatsapp::RETENCION_DIAS)) => 'borrado',
            $this->enviado_en->gt(now()->subMinutes(self::MINUTOS_DESCARGA)) => 'descargando',
            default => 'fallido',
        };

        return [
            // Relativa a la base del API: el Panel le antepone la suya (en local van en otro puerto).
            'ruta' => $estado === 'listo' && tenant() !== null
                ? 't/'.tenant('slug')."/whatsapp/archivos/{$this->id_mensaje}"
                : null,
            'nombre' => $this->archivo_nombre,
            'mime' => $this->archivo_mime,
            'bytes' => $this->archivo_bytes,
            'estado' => $estado,
        ];
    }

    /**
     * @return 'cliente'|'bot'|'agente'|'persona'|'aviso'
     */
    private function autor(): string
    {
        return match (true) {
            $this->direccion === WhatsappMensaje::ENTRANTE => 'cliente',
            $this->tipo === WhatsappMensaje::TIPO_AVISO => 'aviso',
            $this->id_usuario !== null => 'persona',
            ($this->agente['resultado'] ?? null) === AgenteEjecucion::RESPONDIO => 'agente',
            default => 'bot',
        };
    }
}
