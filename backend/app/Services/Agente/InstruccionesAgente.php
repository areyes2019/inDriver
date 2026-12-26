<?php

declare(strict_types=1);

namespace App\Services\Agente;

use InvalidArgumentException;

/**
 * Las instrucciones fijas del agente, en archivos versionados (spec tenant/050, §5.9, E6-07).
 *
 * Cada papel se arma con partes de `resources/agente/prompts/`: la identidad común y el papel (con el
 * cliente o con el despachador). Una parte nunca se edita después de desplegada: un cambio es un
 * archivo nuevo con la versión siguiente y una entrada nueva aquí. Las reglas de negocio no viven en
 * estos textos sino en Laravel, y el contexto y los mensajes del cliente llegan aparte.
 */
class InstruccionesAgente
{
    public const CLIENTE = 'cliente';

    public const DESPACHADOR = 'despachador';

    /** La versión que atiende hoy. */
    public const ACTIVA = 'v3';

    /** Las partes de cada versión, por papel. La v1 es el texto de antes de la etapa 06, sin identidad. */
    public const VERSIONES = [
        'v1' => [
            self::CLIENTE => ['cliente.v1'],
            self::DESPACHADOR => ['despachador.v1'],
        ],
        'v2' => [
            self::CLIENTE => ['identidad.v1', 'cliente.v2'],
            self::DESPACHADOR => ['identidad.v1', 'despachador.v2'],
        ],
        // Comparación del 2026-12-22: ofrecer una persona no es pasarlo, y botones en las preguntas cerradas.
        'v3' => [
            self::CLIENTE => ['identidad.v1', 'cliente.v3'],
            self::DESPACHADOR => ['identidad.v1', 'despachador.v2'],
        ],
        // 2026-12-24: la identidad casi literal del dueño e iniciativa comercial sin insistir. En
        // evaluación: no se activa hasta pasar la corrida y la prueba por WhatsApp.
        'v4' => [
            self::CLIENTE => ['identidad.v2', 'cliente.v4'],
            self::DESPACHADOR => ['identidad.v2', 'despachador.v2'],
        ],
        // 2026-12-24: v4 sin sus fallas (no repite precios sin consultarlos, cotiza cuando hay dos
        // lugares y pregunta papeles solo si son ambiguos). En evaluación, sin activar.
        'v5' => [
            self::CLIENTE => ['identidad.v2', 'cliente.v5'],
            self::DESPACHADOR => ['identidad.v2', 'despachador.v2'],
        ],
        // 2026-12-24, solo para separar causas en la evaluación: la identidad literal con el papel de
        // v3 (v6) y la identidad corta con el papel comercial de v5 (v7). Ninguna se activa así.
        'v6' => [
            self::CLIENTE => ['identidad.v2', 'cliente.v3'],
            self::DESPACHADOR => ['identidad.v2', 'despachador.v2'],
        ],
        'v7' => [
            self::CLIENTE => ['identidad.v1', 'cliente.v5'],
            self::DESPACHADOR => ['identidad.v1', 'despachador.v2'],
        ],
        // 2026-12-24, tras las pruebas por WhatsApp (§5.9, W3-W5, W9, W11): v3 con cotizar en cuanto
        // haya dos lugares, sin pedir su teléfono, saludo breve, un envío a la vez, sin doble asterisco y
        // parque o colonia cuando el nombre es ambiguo.
        'v8' => [
            self::CLIENTE => ['identidad.v1', 'cliente.v6'],
            self::DESPACHADOR => ['identidad.v1', 'despachador.v2'],
        ],
        // 2026-12-25: v8 repitió el precio sin consultarlo (inv-13): sin precio en el ejemplo de las
        // negritas y con la regla de v5 de escribir la cifra solo en el mensaje en que se obtuvo.
        'v9' => [
            self::CLIENTE => ['identidad.v1', 'cliente.v7'],
            self::DESPACHADOR => ['identidad.v1', 'despachador.v2'],
        ],
        // 2026-12-25, etapa 07 ciclo 1 (§5.10, E7-07): v9 con cuatro arreglos de conducta. Anota en
        // la hoja el lugar de siempre cuando sus envíos salen del mismo sitio (E4-02); comida de
        // restaurante solo si quien escribe es el negocio (un particular con un pastel es envío
        // normal); cambiar de idea a "me lo traen" es recibir; nombre y teléfono de quien recibe se
        // anotan en el mismo turno, sin confundirlo con quien entrega ni con un negocio. La compra
        // por encargo no cambia (C-07, 031 RN-133). En evaluación, sin activar.
        'v10' => [
            self::CLIENTE => ['identidad.v1', 'cliente.v8'],
            self::DESPACHADOR => ['identidad.v1', 'despachador.v2'],
        ],
        // 2026-12-25, etapa 07 ciclo 2 (§5.10, E7-03, E7-07): v10 con tres casos que pasan directo a
        // una persona en el mismo turno, sin ofrecerlo con botones: dice que ya pagó o pide confirmar
        // un pago, insiste en la urgencia y pide ayuda, o pide una compra por encargo, que no se
        // promete ni se pregunta en qué tienda (C-07, 031 RN-133). En evaluación, sin activar.
        'v11' => [
            self::CLIENTE => ['identidad.v1', 'cliente.v9'],
            self::DESPACHADOR => ['identidad.v1', 'despachador.v2'],
        ],
        // 2026-12-25, etapa 07 ciclo 3 (§5.10, E7-03, E7-07): v11 sin generalizar el paso directo a
        // una persona. Solo pasan directo los tres casos de v11; agrupar varias entregas no es uno de
        // ellos: cada envío sale por separado y se ofrece armarlos uno por uno (W9). Lo que el cliente
        // ya dio, incluido quien recibe, se anota en la hoja en el mismo turno aunque falte confirmar
        // un lugar con botones. En evaluación, sin activar.
        'v12' => [
            self::CLIENTE => ['identidad.v1', 'cliente.v10'],
            self::DESPACHADOR => ['identidad.v1', 'despachador.v2'],
        ],
    ];

    /** Lo que se agrega cuando un aviso pasa a una persona (§5.8). */
    public const AL_ESCALAR = 'despachador-escalar.v1';

    private string $version = self::ACTIVA;

    /** @var array<string, string> */
    private array $leidas = [];

    /** Otra versión para esta corrida: solo la evaluación la cambia (E6-08). */
    public function usar(string $version): void
    {
        if (! isset(self::VERSIONES[$version])) {
            throw new InvalidArgumentException("No existe la versión de instrucciones {$version}.");
        }

        $this->version = $version;
    }

    public function version(): string
    {
        return $this->version;
    }

    /**
     * El texto del papel con el nombre de la flotilla (E6-01) y la etiqueta de sus partes para la traza.
     *
     * @param  list<string>  $extras  Partes que se agregan al final, como `AL_ESCALAR`.
     * @return array{texto: string, partes: string}
     */
    public function armar(string $papel, array $extras = []): array
    {
        $partes = [...(self::VERSIONES[$this->version][$papel] ?? throw new InvalidArgumentException("No existe el papel {$papel}.")), ...$extras];
        $texto = implode("\n\n", array_map(fn (string $parte) => $this->leer($parte), $partes));

        return [
            'texto' => str_replace('{flotilla}', $this->nombreDeLaFlotilla(), $texto),
            'partes' => implode('+', $partes),
        ];
    }

    private function leer(string $parte): string
    {
        return $this->leidas[$parte] ??= trim((string) file_get_contents(resource_path("agente/prompts/{$parte}.md")));
    }

    private function nombreDeLaFlotilla(): string
    {
        $nombre = trim((string) tenant()?->nombre_comercial);

        return $nombre !== '' ? $nombre : 'el asistente de la flotilla';
    }
}
