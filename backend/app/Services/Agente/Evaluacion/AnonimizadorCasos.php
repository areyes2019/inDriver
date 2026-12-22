<?php

declare(strict_types=1);

namespace App\Services\Agente\Evaluacion;

use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappMensaje;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Saca las visitas de WhatsApp de una flotilla y las anonimiza en el servidor (spec tenant/050,
 * §5.6, E3C-02): los teléfonos y los nombres conocidos se cambian por inventados, el número exterior
 * de las direcciones se cambia (la calle se queda, para que se pueda seguir ubicando) y los correos y
 * enlaces se quitan. Las ubicaciones compartidas, los audios y los archivos no se copian.
 *
 * Nunca devuelve texto sin anonimizar: lo que sale de aquí es lo único que puede leer Claude Code.
 */
class AnonimizadorCasos
{
    /** Una pausa más larga que esto empieza otra visita, como la hoja (031 RN-45). */
    public const HORAS_ENTRE_VISITAS = 2;

    /** Las columnas con nombres de personas: se cambian el nombre completo y el primer nombre. */
    private const PERSONAS = [
        ['clientes', 'nombre'],
        ['usuarios', 'nombre'],
        ['usuarios', 'apellido_paterno'],
        ['usuarios', 'apellido_materno'],
        ['pedidos', 'nombre_solicitante'],
        ['pedidos', 'nombre_cliente'],
        ['pedidos', 'nombre_contacto'],
        ['pedidos', 'destinatario_nombre'],
        ['pedidos', 'contacto_recogida_nombre'],
        ['whatsapp_solicitudes', 'destinatario_nombre'],
        ['whatsapp_solicitudes', 'contacto_recogida_nombre'],
        ['whatsapp_solicitudes', 'nombre_contacto'],
        ['whatsapp_conversaciones', 'nombre_perfil'],
    ];

    /** Las columnas con nombres de negocios: se cambian solo completos. */
    private const NEGOCIOS = [
        ['clientes', 'nombre_negocio'],
        ['whatsapp_solicitudes', 'nombre_negocio'],
    ];

    /** Palabras que pueden ser parte de un nombre pero también del texto normal. */
    private const NO_CAMBIAR = [
        'de', 'del', 'la', 'las', 'los', 'el', 'y', 'san', 'santa', 'casa', 'centro', 'don', 'doña',
        'señor', 'señora', 'sr', 'sra', 'hola', 'buenas', 'cliente', 'usuario', 'whatsapp', 'moto', 'panda',
        'comida', 'envio', 'envío', 'pedido', 'mandado', 'paquete', 'restaurante', 'negocio', 'tienda', 'prueba', 'test',
    ];

    private const NOMBRES_INVENTADOS = [
        'Lucía', 'Mateo', 'Valeria', 'Diego', 'Camila', 'Andrés', 'Renata', 'Emilio', 'Ximena', 'Bruno',
        'Paola', 'Tomás', 'Regina', 'Iván', 'Natalia', 'Óscar', 'Daniela', 'Gael', 'Fernanda', 'Rubén',
    ];

    private const APELLIDOS_INVENTADOS = ['Rivas', 'Olvera', 'Cuevas', 'Paredes', 'Salinas', 'Mejía', 'Robles', 'Zamora', 'Ibarra', 'Quiroz'];

    /** @var array<string, string> original en minúsculas => inventado */
    private array $reemplazos = [];

    /** @var array<string, string> teléfono real de 10 dígitos => inventado */
    private array $telefonos = [];

    /**
     * Las visitas anonimizadas de la flotilla iniciada, de la más vieja a la más nueva.
     *
     * @return list<array{id: string, turnos: list<array<string, string>>, omitidos: int}>
     */
    public function visitas(string $prefijo): array
    {
        $this->prepararReemplazos();
        $visitas = [];

        WhatsappConversacion::query()->orderBy('id_conversacion')->each(function (WhatsappConversacion $conversacion) use (&$visitas, $prefijo): void {
            foreach ($this->partirEnVisitas($conversacion) as $mensajes) {
                $visita = $this->visita($mensajes);

                if ($visita['turnos'] !== [] && collect($visita['turnos'])->contains(fn (array $t) => isset($t['cliente']))) {
                    $visitas[] = ['id' => sprintf('%s-%03d', $prefijo, count($visitas) + 1), ...$visita];
                }
            }
        });

        return $visitas;
    }

    /**
     * Anonimiza un texto con los reemplazos ya preparados.
     */
    public function anonimizar(string $texto): string
    {
        $texto = preg_replace('/https?:\/\/\S+|www\.\S+/iu', '[enlace]', $texto) ?? $texto;
        $texto = preg_replace('/[\w.+-]+@[\w-]+\.[\w.]+/u', '[correo]', $texto) ?? $texto;

        // Teléfonos: 10 dígitos o más, con espacios, guiones o el +52 en medio.
        $texto = preg_replace_callback('/\+?\d[\d\s\-().]{8,}\d/u', function (array $m): string {
            $digitos = preg_replace('/\D/', '', $m[0]) ?? '';

            return strlen($digitos) >= 10 ? $this->telefonoInventado(substr($digitos, -10)) : $m[0];
        }, $texto) ?? $texto;

        // El número exterior de una dirección: "Hidalgo 120", "#45", "No. 7", "número 300".
        // También en minúsculas ("seminario 122") cuando el número tiene 2 cifras o más, salvo cantidades y horas.
        $texto = preg_replace_callback('/(#|\bno\.?\s*|\bnúm(?:ero)?\.?\s*|\b\p{Lu}[\p{L}.]+\s|\b(?!(?:las|los|unos|unas|son|como|más|mas|cada|tengo|por|para|entre|desde|hasta|con|sin)\s)\p{Ll}[\p{L}.]{2,}\s(?=\d{2}))(\d{1,5})(?!\d)(?!\s*(?:pesos|min|minutos|hrs?|horas|am|pm|kg|km|metros|cajas|piezas|paquetes))/u',
            fn (array $m): string => $m[1].$this->numeroInventado((int) $m[2]), $texto) ?? $texto;

        foreach ($this->reemplazos as $original => $inventado) {
            $texto = preg_replace($this->patron($original), $inventado, $texto) ?? $texto;
        }

        return $texto;
    }

    /**
     * Revisa que no quede nada de lo que se quiso cambiar: teléfonos reales y nombres conocidos.
     *
     * @param  list<array{id: string, turnos: list<array<string, string>>, omitidos: int}>  $visitas
     * @return array{telefonos: int, nombres: int}
     */
    public function fugas(array $visitas): array
    {
        // Los botones son identificadores del sistema (sentido_comida, confirmar…), no texto de personas.
        $texto = collect($visitas)->flatMap(fn (array $v) => collect($v['turnos'])->flatMap(fn (array $t) => array_values(array_diff_key($t, ['boton' => true]))))->implode("\n");
        $soloDigitos = preg_replace('/\D/', '', $texto) ?? '';

        // Un nombre real que coincide con uno inventado no cuenta: es el inventado.
        $inventados = array_map('mb_strtolower', array_merge(array_values($this->reemplazos), self::NOMBRES_INVENTADOS, self::APELLIDOS_INVENTADOS));
        $nombres = array_filter(array_keys($this->reemplazos), fn (string $n) => ! in_array($n, $inventados, true)
            && preg_match($this->patron($n), $texto) === 1);

        return [
            'telefonos' => count(array_filter(array_keys($this->telefonos), fn (string $t) => str_contains($soloDigitos, $t))),
            'nombres' => count($nombres),
        ];
    }

    private function prepararReemplazos(): void
    {
        $personas = collect();
        foreach (self::PERSONAS as [$tabla, $columna]) {
            $personas = $personas->merge($this->valores($tabla, $columna));
        }

        foreach ($personas->unique() as $nombre) {
            $palabras = array_values(array_filter(preg_split('/\s+/u', $nombre) ?: [], fn (string $p) => mb_strlen($p) >= 3 && ! in_array(mb_strtolower($p), self::NO_CAMBIAR, true)));
            $inventado = $this->nombreInventado($nombre);

            $this->agregar($nombre, $inventado);
            if ($palabras !== []) {
                $this->agregar($palabras[0], explode(' ', $inventado)[0]);
            }
        }

        foreach (self::NEGOCIOS as [$tabla, $columna]) {
            foreach ($this->valores($tabla, $columna) as $negocio) {
                $this->agregar($negocio, 'Negocio '.self::APELLIDOS_INVENTADOS[crc32(mb_strtolower($negocio)) % count(self::APELLIDOS_INVENTADOS)]);
            }
        }

        // Los más largos primero, para no cambiar "Ana" dentro de "Ana López" antes que el completo.
        uksort($this->reemplazos, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));
    }

    /**
     * Cómo se busca un nombre en el texto. El completo ("ana lópez") en cualquier forma de escribirse;
     * una sola palabra solo con mayúscula inicial y sin artículo o "colonia" antes, porque muchos
     * nombres y apellidos también son palabras comunes ("pato de goma", "colonia Las Flores").
     */
    private function patron(string $original): string
    {
        $buscado = preg_quote($original, '/');

        if (str_contains($original, ' ')) {
            return '/(?<![\p{L}\p{N}])'.$buscado.'(?![\p{L}\p{N}])/iu';
        }

        $primera = preg_quote(mb_strtoupper(mb_substr($original, 0, 1)), '/');
        $resto = preg_quote(mb_substr($original, 1), '/');
        $antes = '(?<!(?i:las) )(?<!(?i:los) )(?<!(?i:la) )(?<!(?i:el) )(?<!(?i:del) )(?<!(?i:colonia) )(?<!(?i:col\.) )(?<!(?i:calle) )(?<!(?i:av\.) )(?<!(?i:avenida) )(?<!(?i:fracc\.) )';

        return '/'.$antes.'(?<![\p{L}\p{N}])'.$primera.'(?i:'.$resto.')(?![\p{L}\p{N}])/u';
    }

    private function agregar(string $original, string $inventado): void
    {
        $original = mb_strtolower(trim($original));

        if (mb_strlen($original) >= 3 && ! in_array($original, self::NO_CAMBIAR, true)) {
            $this->reemplazos[$original] ??= $inventado;
        }
    }

    /**
     * @return Collection<int, string>
     */
    private function valores(string $tabla, string $columna): Collection
    {
        if (! Schema::connection('tenant')->hasColumn($tabla, $columna)) {
            return collect();
        }

        return DB::connection('tenant')->table($tabla)->whereNotNull($columna)->distinct()->pluck($columna)
            ->map(fn ($v) => trim((string) $v))
            ->filter(fn (string $v) => mb_strlen($v) >= 3)
            ->values();
    }

    /**
     * @return list<Collection<int, WhatsappMensaje>>
     */
    private function partirEnVisitas(WhatsappConversacion $conversacion): array
    {
        $visitas = [];
        $actual = collect();
        $anterior = null;

        foreach ($conversacion->mensajes()->orderBy('id_mensaje')->get() as $mensaje) {
            $cuando = Carbon::parse($mensaje->enviado_en ?? $mensaje->created_at);

            if ($anterior !== null && $anterior->diffInHours($cuando) >= self::HORAS_ENTRE_VISITAS && $actual->isNotEmpty()) {
                $visitas[] = $actual;
                $actual = collect();
            }

            $actual->push($mensaje);
            $anterior = $cuando;
        }

        if ($actual->isNotEmpty()) {
            $visitas[] = $actual;
        }

        return $visitas;
    }

    /**
     * @param  Collection<int, WhatsappMensaje>  $mensajes
     * @return array{turnos: list<array<string, string>>, omitidos: int}
     */
    private function visita(Collection $mensajes): array
    {
        $turnos = [];
        $omitidos = 0;

        foreach ($mensajes as $mensaje) {
            $texto = trim((string) $mensaje->texto);

            if ($mensaje->direccion === WhatsappMensaje::ENTRANTE) {
                if ($mensaje->boton !== null && $mensaje->boton !== '') {
                    $turnos[] = ['boton' => (string) $mensaje->boton];
                } elseif ($mensaje->tipo === 'text' && $texto !== '') {
                    $turnos[] = ['cliente' => $this->anonimizar($texto)];
                } else {
                    $omitidos++;
                }

                continue;
            }

            if ($mensaje->tipo !== WhatsappMensaje::TIPO_AVISO && $texto !== '') {
                $turnos[] = ['bot' => $this->anonimizar($texto)];
            }
        }

        return ['turnos' => $turnos, 'omitidos' => $omitidos];
    }

    private function nombreInventado(string $original): string
    {
        $hash = crc32(mb_strtolower($original));
        $nombre = self::NOMBRES_INVENTADOS[$hash % count(self::NOMBRES_INVENTADOS)];

        return str_contains(trim($original), ' ')
            ? $nombre.' '.self::APELLIDOS_INVENTADOS[intdiv($hash, 7) % count(self::APELLIDOS_INVENTADOS)]
            : $nombre;
    }

    private function telefonoInventado(string $real): string
    {
        return $this->telefonos[$real] ??= '461999'.str_pad((string) (count($this->telefonos) + 1), 4, '0', STR_PAD_LEFT);
    }

    private function numeroInventado(int $real): int
    {
        return ($real * 7 + 13) % 997 + 1;
    }
}
