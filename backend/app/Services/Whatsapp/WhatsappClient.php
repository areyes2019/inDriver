<?php

declare(strict_types=1);

namespace App\Services\Whatsapp;

use App\Models\Tenant\WhatsappConversacion;
use App\Models\WhatsappNumero;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Envía mensajes por la API de WhatsApp de Meta (spec tenant/031).
 */
class WhatsappClient
{
    /** Límites de Meta para los botones de respuesta. */
    public const MAX_BOTONES = 3;

    public const MAX_TITULO_BOTON = 20;

    /**
     * @return string El id que Meta le asignó al mensaje.
     *
     * @throws RequestException si Meta rechaza el envío o no responde.
     * @throws RuntimeException si Meta acepta el envío sin devolver un id.
     */
    public function enviarTexto(WhatsappNumero $numero, WhatsappConversacion $conversacion, string $texto): string
    {
        return $this->enviar($numero, $conversacion, [
            'type' => 'text',
            'text' => ['body' => $texto],
        ]);
    }

    /**
     * Sube un archivo a Meta y devuelve su id, para mandarlo después como imagen o documento (spec
     * tenant/047, D-46; spec 031, RN-95).
     *
     * @throws RequestException si Meta rechaza el archivo (tipo o tamaño) o no responde.
     * @throws RuntimeException si Meta lo acepta sin devolver un id.
     */
    public function subirArchivo(WhatsappNumero $numero, string $contenido, string $nombre, string $mime): string
    {
        $respuesta = Http::withToken($numero->access_token)
            ->timeout(60)
            ->attach('file', $contenido, $nombre, ['Content-Type' => $mime])
            ->post($this->urlGraph("{$numero->phone_number_id}/media"), [
                'messaging_product' => 'whatsapp',
                'type' => $mime,
            ])
            ->throw();

        $id = $respuesta->json('id');

        if (! is_string($id) || $id === '') {
            throw new RuntimeException('Meta aceptó el archivo sin devolver su id.');
        }

        return $id;
    }

    /**
     * Manda un archivo ya subido: una imagen, o un documento con su nombre. El texto va como pie.
     *
     * @return string El id que Meta le asignó al mensaje.
     *
     * @throws RequestException si Meta rechaza el envío o no responde.
     * @throws RuntimeException si Meta acepta el envío sin devolver un id.
     */
    public function enviarArchivo(WhatsappNumero $numero, WhatsappConversacion $conversacion, string $tipo, string $idArchivo, string $nombre, ?string $pie): string
    {
        $archivo = array_filter([
            'id' => $idArchivo,
            'filename' => $tipo === 'document' ? $nombre : null,
            'caption' => $pie,
        ], fn ($valor) => $valor !== null && $valor !== '');

        return $this->enviar($numero, $conversacion, ['type' => $tipo, $tipo => $archivo]);
    }

    /**
     * Baja un archivo que mandó el cliente (spec 031, RN-96). Meta primero da una URL temporal y
     * después el contenido, las dos con el token del número.
     *
     * @return array{contenido: string, mime: string|null}
     *
     * @throws RequestException si Meta no entrega el archivo.
     */
    public function descargarArchivo(WhatsappNumero $numero, string $idArchivo): array
    {
        $datos = Http::withToken($numero->access_token)
            ->timeout(15)
            ->get($this->urlGraph($idArchivo))
            ->throw();

        $url = $datos->json('url');

        if (! is_string($url) || $url === '') {
            throw new RuntimeException('Meta no dio la dirección del archivo.');
        }

        $archivo = Http::withToken($numero->access_token)->timeout(60)->get($url)->throw();

        return ['contenido' => $archivo->body(), 'mime' => $datos->json('mime_type')];
    }

    /**
     * Un mensaje con botones de respuesta (RN-19). Meta admite hasta 3, con títulos de hasta 20
     * caracteres.
     *
     * @param  array<string, string>  $botones  id => título
     * @return string El id que Meta le asignó al mensaje.
     *
     * @throws RequestException si Meta rechaza el envío o no responde.
     * @throws RuntimeException si Meta acepta el envío sin devolver un id.
     */
    public function enviarBotones(WhatsappNumero $numero, WhatsappConversacion $conversacion, string $texto, array $botones): string
    {
        $botones = array_slice($botones, 0, self::MAX_BOTONES, true);

        return $this->enviar($numero, $conversacion, [
            'type' => 'interactive',
            'interactive' => [
                'type' => 'button',
                'body' => ['text' => $texto],
                'action' => [
                    'buttons' => array_map(
                        fn (string $id, string $titulo) => ['type' => 'reply', 'reply' => ['id' => $id, 'title' => mb_substr($titulo, 0, self::MAX_TITULO_BOTON)]],
                        array_keys($botones),
                        array_values($botones),
                    ),
                ],
            ],
        ]);
    }

    /**
     * Un mensaje de lista (spec tenant/031 v1.9, RN-130): hasta 10 opciones, con títulos de hasta 24
     * caracteres, detrás de un botón que las abre.
     *
     * @param  array<string, string>  $opciones  id => título
     * @return string El id que Meta le asignó al mensaje.
     *
     * @throws RequestException si Meta rechaza el envío o no responde.
     * @throws RuntimeException si Meta acepta el envío sin devolver un id.
     */
    public function enviarLista(WhatsappNumero $numero, WhatsappConversacion $conversacion, string $texto, array $opciones, string $tituloBoton = 'Ver opciones'): string
    {
        $opciones = array_slice($opciones, 0, 10, true);

        return $this->enviar($numero, $conversacion, [
            'type' => 'interactive',
            'interactive' => [
                'type' => 'list',
                'body' => ['text' => $texto],
                'action' => [
                    'button' => mb_substr($tituloBoton, 0, self::MAX_TITULO_BOTON),
                    'sections' => [[
                        'title' => 'Opciones',
                        'rows' => array_map(
                            fn (string $id, string $titulo) => ['id' => $id, 'title' => mb_substr($titulo, 0, 24)],
                            array_keys($opciones),
                            array_values($opciones),
                        ),
                    ]],
                ],
            ],
        ]);
    }

    /**
     * Un mensaje con un botón que abre un enlace (spec tenant/043, §7). Meta admite uno solo por
     * mensaje, con hasta 20 caracteres en el botón; el enlace también va escrito en el texto, por si
     * el WhatsApp del cliente no muestra el botón.
     *
     * @return string El id que Meta le asignó al mensaje.
     *
     * @throws RequestException si Meta rechaza el envío o no responde.
     * @throws RuntimeException si Meta acepta el envío sin devolver un id.
     */
    public function enviarEnlace(WhatsappNumero $numero, WhatsappConversacion $conversacion, string $texto, string $tituloBoton, string $url): string
    {
        return $this->enviar($numero, $conversacion, [
            'type' => 'interactive',
            'interactive' => [
                'type' => 'cta_url',
                'body' => ['text' => $texto],
                'action' => [
                    'name' => 'cta_url',
                    'parameters' => [
                        'display_text' => mb_substr($tituloBoton, 0, self::MAX_TITULO_BOTON),
                        'url' => $url,
                    ],
                ],
            ],
        ]);
    }

    /**
     * Marca el mensaje del cliente como leído y le muestra "escribiendo…" mientras se arma la
     * respuesta. Meta quita el indicador al llegar la respuesta o a los 25 segundos.
     *
     * Es cortesía: si Meta falla solo se anota, para no retrasar ni impedir la respuesta.
     */
    public function mostrarEscribiendo(WhatsappNumero $numero, string $wamid): void
    {
        try {
            Http::withToken($numero->access_token)
                ->timeout(5)
                ->post($this->urlGraph("{$numero->phone_number_id}/messages"), [
                    'messaging_product' => 'whatsapp',
                    'status' => 'read',
                    'message_id' => $wamid,
                    'typing_indicator' => ['type' => 'text'],
                ])
                ->throw();
        } catch (\Throwable $e) {
            Log::warning('WhatsApp: no se pudo mostrar "escribiendo".', ['wamid' => $wamid, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Un aviso con plantilla aprobada (RN-27 y RN-49). Se manda a un teléfono, porque un pedido del
     * Panel no siempre tiene conversación.
     *
     * @param  list<string>  $variables  En el orden de los `{{n}}` de la plantilla.
     * @param  list<string>  $cargasBotones  El `payload` de cada botón de respuesta rápida, en su
     *                                       orden (spec tenant/046, RN-37). Vacío si no lleva botones.
     * @return string El id que Meta le asignó al mensaje.
     *
     * @throws RequestException si Meta rechaza el envío, por ejemplo con la plantilla sin aprobar.
     * @throws RuntimeException si Meta acepta el envío sin devolver un id.
     */
    public function enviarPlantilla(WhatsappNumero $numero, string $telefono, string $plantilla, array $variables, array $cargasBotones = []): string
    {
        $componentes = [[
            'type' => 'body',
            'parameters' => array_map(fn (string $valor) => ['type' => 'text', 'text' => $valor], $variables),
        ]];

        foreach (array_values($cargasBotones) as $indice => $carga) {
            $componentes[] = [
                'type' => 'button',
                'sub_type' => 'quick_reply',
                'index' => (string) $indice,
                'parameters' => [['type' => 'payload', 'payload' => $carga]],
            ];
        }

        return $this->enviar($numero, ['to' => $telefono], [
            'type' => 'template',
            'template' => [
                'name' => $plantilla,
                'language' => ['code' => PlantillasWhatsapp::IDIOMA],
                'components' => $componentes,
            ],
        ]);
    }

    /**
     * El código de la prueba gratis, con la plantilla de Autenticación (spec 051, D-02 y RN-06). Meta
     * exige el código dos veces: en el texto y en el botón "Copiar código".
     *
     * @return string El id que Meta le asignó al mensaje.
     *
     * @throws RequestException
     */
    public function enviarCodigo(WhatsappNumero $numero, string $telefono, string $codigo): string
    {
        return $this->enviar($numero, ['to' => $telefono], [
            'type' => 'template',
            'template' => [
                'name' => PlantillasWhatsapp::CODIGO_PRUEBA,
                'language' => ['code' => PlantillasWhatsapp::IDIOMA],
                'components' => [
                    ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $codigo]]],
                    ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $codigo]]],
                ],
            ],
        ]);
    }

    /**
     * Da de alta la plantilla de Autenticación del código de la prueba (spec 051, PD-01; tenant/031
     * RN-179). El texto lo pone Meta; solo se elige la recomendación de seguridad, la vigencia y el
     * botón de copiar.
     *
     * @return array<string, mixed>
     *
     * @throws RequestException
     */
    public function crearPlantillaCodigo(WhatsappNumero $numero): array
    {
        return Http::withToken($numero->access_token)
            ->timeout(15)
            ->post($this->urlGraph("{$numero->waba_id}/message_templates"), [
                'name' => PlantillasWhatsapp::CODIGO_PRUEBA,
                'language' => PlantillasWhatsapp::IDIOMA,
                'category' => 'AUTHENTICATION',
                'components' => [
                    ['type' => 'BODY', 'add_security_recommendation' => true],
                    ['type' => 'FOOTER', 'code_expiration_minutes' => (int) config('prueba.codigo.vence_minutos')],
                    ['type' => 'BUTTONS', 'buttons' => [['type' => 'OTP', 'otp_type' => 'COPY_CODE', 'text' => 'Copiar código']]],
                ],
            ])
            ->throw()
            ->json();
    }

    /**
     * Da de alta una plantilla de utilidad en la cuenta de WhatsApp (RN-53).
     *
     * @param  list<string>  $ejemplo
     * @param  list<string>  $botones  Títulos de los botones de respuesta rápida (spec tenant/046).
     * @return array<string, mixed>
     *
     * @throws RequestException
     */
    public function crearPlantilla(WhatsappNumero $numero, string $nombre, string $texto, array $ejemplo, array $botones = []): array
    {
        $componentes = [[
            'type' => 'BODY',
            'text' => $texto,
            'example' => ['body_text' => [$ejemplo]],
        ]];

        if ($botones !== []) {
            $componentes[] = [
                'type' => 'BUTTONS',
                'buttons' => array_map(fn (string $titulo) => ['type' => 'QUICK_REPLY', 'text' => $titulo], $botones),
            ];
        }

        return Http::withToken($numero->access_token)
            ->timeout(15)
            ->post($this->urlGraph("{$numero->waba_id}/message_templates"), [
                'name' => $nombre,
                'language' => PlantillasWhatsapp::IDIOMA,
                'category' => 'UTILITY',
                'components' => $componentes,
            ])
            ->throw()
            ->json();
    }

    /**
     * El estado de cada plantilla en Meta: APPROVED, PENDING, REJECTED, PAUSED…
     *
     * @return array<string, string> nombre => estado
     *
     * @throws RequestException
     */
    public function estadoPlantillas(WhatsappNumero $numero): array
    {
        $plantillas = Http::withToken($numero->access_token)
            ->timeout(15)
            ->get($this->urlGraph("{$numero->waba_id}/message_templates"), ['fields' => 'name,status,language', 'limit' => 100])
            ->throw()
            ->json('data') ?? [];

        return collect($plantillas)
            ->filter(fn ($p) => ($p['language'] ?? null) === PlantillasWhatsapp::IDIOMA)
            ->mapWithKeys(fn ($p) => [(string) $p['name'] => (string) $p['status']])
            ->all();
    }

    /**
     * @param  WhatsappConversacion|array{to: string}  $destino
     * @param  array<string, mixed>  $contenido
     */
    private function enviar(WhatsappNumero $numero, WhatsappConversacion|array $destino, array $contenido): string
    {
        $url = $this->urlGraph("{$numero->phone_number_id}/messages");

        // Meta puede omitir el teléfono de quien adoptó un nombre de usuario (RN-12).
        $destinatario = match (true) {
            is_array($destino) => $destino,
            $destino->telefono !== null => ['to' => $destino->telefono],
            default => ['recipient' => $destino->usuario_whatsapp],
        };

        $respuesta = Http::withToken($numero->access_token)
            ->timeout(15)
            ->post($url, [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                ...$destinatario,
                ...$contenido,
            ])
            ->throw();

        $wamid = $respuesta->json('messages.0.id');

        if (! is_string($wamid) || $wamid === '') {
            throw new RuntimeException('Meta aceptó el mensaje sin devolver su id.');
        }

        return $wamid;
    }

    private function urlGraph(string $ruta): string
    {
        return sprintf('https://graph.facebook.com/%s/%s', config('services.whatsapp.graph_version'), $ruta);
    }
}
