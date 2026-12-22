<?php

declare(strict_types=1);

namespace App\Services\Agente\Eventos;

use App\Events\Tenant\AvisoAgenteActualizado;
use App\Jobs\InvestigarAvisoAgente;
use App\Models\Tenant\AgenteAviso;
use App\Models\Tenant\ConductorEstado;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoModificacion;
use App\Services\PedidoEstadoService;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * El ciclo de vida de los avisos del agente (spec tenant/050, §5.8): registrarlos sin duplicados,
 * agruparlos por envío, revisarlos con reglas fijas, cerrarlos cuando los datos muestran que se
 * resolvió y pasarlos a una persona cuando siguen igual. La IA no entra aquí: solo la investigación
 * (`InvestigadorDeAvisos`), y solo cuando el aviso pasó estos filtros.
 */
class AvisosAgente
{
    /** Un aviso nuevo que no se investigó en esto se vuelve a mandar a la cola (reinicios). */
    public const MINUTOS_PARA_RECUPERAR = 5;

    /** Cuántas veces se intenta investigar antes de dejar el aviso con texto fijo. */
    public const MAX_INTENTOS = 3;

    /**
     * Registra la situación si no estaba ya registrada. `null` si es un duplicado o si los avisos
     * están apagados en la flotilla.
     *
     * @param  array<string, mixed>  $contexto
     */
    public function registrar(string $tipo, ?Pedido $pedido, ?int $idConductor, string $ancla, array $contexto): ?AgenteAviso
    {
        if (! ConfiguracionTenant::agenteEventos()) {
            return null;
        }

        $llave = mb_substr($tipo.':'.($pedido?->id_pedido ?? '-').':'.($idConductor ?? '-').':'.$ancla, 0, 120);

        if (AgenteAviso::where('llave', $llave)->exists()) {
            return null;
        }

        $correlacion = $pedido !== null
            ? AgenteAviso::abiertos()->where('id_pedido', $pedido->id_pedido)->value('correlacion')
            : null;

        try {
            $aviso = AgenteAviso::create([
                'tipo' => $tipo,
                'llave' => $llave,
                'correlacion' => $correlacion ?? (string) Str::uuid(),
                'id_pedido' => $pedido?->id_pedido,
                'id_conductor' => $idConductor,
                'prioridad' => AgenteAviso::PRIORIDADES[$tipo] ?? AgenteAviso::MEDIA,
                'estado' => AgenteAviso::NUEVO,
                'contexto' => array_filter(['folio' => $pedido?->numero_pedido, 'estado' => $pedido?->estado, ...$contexto], fn ($v) => $v !== null),
                'detectado_en' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Otro proceso lo registró en el mismo instante.
            return null;
        }

        $this->difundir($aviso);
        InvestigarAvisoAgente::dispatch(tenant(), $aviso->id_aviso);

        return $aviso;
    }

    /**
     * `null` si la situación sigue igual; si no, la evidencia de que ya no pasa. Lee siempre el
     * estado actual: un aviso pudo quedar desactualizado mientras esperaba.
     */
    public function evidenciaDeCierre(AgenteAviso $aviso): ?string
    {
        if ($aviso->tipo === AgenteAviso::CERRADO_CON_PROBLEMA) {
            return null;
        }

        $pedido = $aviso->id_pedido !== null ? Pedido::find($aviso->id_pedido) : null;

        if ($pedido === null) {
            return 'El envío ya no está en el Panel.';
        }

        if (in_array($pedido->estado, PedidoEstadoService::ESTADOS_FINALES, true)) {
            return 'El envío quedó '.strtolower($pedido->estado).'.';
        }

        $contexto = $aviso->contexto ?? [];

        return match ($aviso->tipo) {
            AgenteAviso::SIN_REPARTIDOR, AgenteAviso::PROGRAMADO_SIN_TOMAR => match (true) {
                $pedido->id_conductor !== null => 'Ya lo tomó un repartidor.',
                $this->marca($pedido->fecha_publicacion) !== ($contexto['publicado'] ?? null) => 'Se volvió a publicar.',
                default => null,
            },
            AgenteAviso::RETRASO_RECOGIDA, AgenteAviso::RETRASO_ENTREGA, AgenteAviso::DESTINATARIO_AUSENTE => $pedido->estado !== ($contexto['estado'] ?? null)
                ? 'El envío avanzó a '.strtolower($pedido->estado).'.'
                : null,
            AgenteAviso::GPS_PERDIDO => match (true) {
                $pedido->id_conductor !== $aviso->id_conductor => 'El envío cambió de repartidor.',
                $this->marca($this->estadoDe($aviso->id_conductor)?->ultima_posicion_en) !== ($contexto['ultima_ubicacion'] ?? null) => 'El repartidor volvió a mandar ubicación.',
                default => null,
            },
            AgenteAviso::REPARTIDOR_DESCONECTADO => match (true) {
                $pedido->id_conductor !== $aviso->id_conductor => 'El envío cambió de repartidor.',
                $this->volvioAConectarse($aviso) => 'El repartidor volvió a conectarse.',
                default => null,
            },
            AgenteAviso::DEVUELTO_POR_REPARTIDOR => $pedido->id_conductor !== null ? 'Ya lo tomó otro repartidor.' : null,
            AgenteAviso::AUTORIZACION_VENCIDA => PedidoModificacion::where('id_pedido', $pedido->id_pedido)
                ->where('id_modificacion', '>', (int) ($contexto['id_modificacion'] ?? 0))->exists()
                ? 'Se mandó otra solicitud de cambio de ruta.'
                : null,
            default => null,
        };
    }

    /**
     * Cada minuto (E5-06): cierra lo que ya se resolvió, revisa lo que toca, pasa a una persona lo
     * que siguió igual, vence lo que nadie atendió y recupera lo que se quedó sin investigar.
     */
    public function darSeguimiento(): void
    {
        $tiempos = ConfiguracionTenant::agenteEventosTiempos();

        AgenteAviso::abiertos()->orderBy('id_aviso')->get()->each(function (AgenteAviso $aviso) use ($tiempos): void {
            try {
                $this->seguir($aviso, $tiempos);
            } catch (\Throwable $e) {
                Log::warning('Agente: no se pudo dar seguimiento a un aviso.', ['id_aviso' => $aviso->id_aviso, 'error' => $e->getMessage()]);
            }
        });
    }

    /**
     * @param  array<string, int>  $tiempos
     */
    private function seguir(AgenteAviso $aviso, array $tiempos): void
    {
        if ($aviso->estado === AgenteAviso::NUEVO) {
            // Reinicios: el trabajo se perdió o se quedó esperando. Con tres intentos sale con texto fijo.
            if ($aviso->updated_at->lte(now()->subMinutes(self::MINUTOS_PARA_RECUPERAR))) {
                $aviso->touch();
                InvestigarAvisoAgente::dispatch(tenant(), $aviso->id_aviso);
            }

            return;
        }

        $evidencia = $this->evidenciaDeCierre($aviso);

        if ($evidencia !== null) {
            $this->cerrar($aviso, AgenteAviso::RESUELTO, $evidencia);

            return;
        }

        if ($aviso->detectado_en->lte(now()->subHours(AgenteAviso::HORAS_DE_VIDA))) {
            $this->cerrar($aviso, AgenteAviso::VENCIDO, 'Se cerró solo a las '.AgenteAviso::HORAS_DE_VIDA.' horas sin que nadie lo marcara.');

            return;
        }

        if ($aviso->estado !== AgenteAviso::ABIERTO || $aviso->proxima_revision === null || $aviso->proxima_revision->isFuture()) {
            return;
        }

        $revisiones = $aviso->revisiones + 1;

        if ($revisiones >= $tiempos['revisiones_max']) {
            $aviso->update(['revisiones' => $revisiones, 'estado' => AgenteAviso::NECESITA_PERSONA, 'proxima_revision' => null, 'intentos' => 0]);
            $this->difundir($aviso);
            InvestigarAvisoAgente::dispatch(tenant(), $aviso->id_aviso, escalar: true);

            return;
        }

        $aviso->update(['revisiones' => $revisiones, 'proxima_revision' => now()->addMinutes($tiempos['revisar_cada'])]);
    }

    public function cerrar(AgenteAviso $aviso, string $estado, string $cierre, ?int $idUsuario = null): void
    {
        $aviso->update([
            'estado' => $estado,
            'cierre' => mb_substr($cierre, 0, 255),
            'cerrado_en' => now(),
            'proxima_revision' => null,
            'id_usuario_atendio' => $idUsuario,
        ]);

        $this->difundir($aviso);
    }

    /** Solo al Panel (E5-05): el repartidor nunca lo recibe. */
    public function difundir(AgenteAviso $aviso): void
    {
        $slug = tenant()?->slug;

        if ($slug === null) {
            return;
        }

        try {
            AvisoAgenteActualizado::dispatch($aviso->id_aviso, $aviso->id_pedido, $slug);
        } catch (\Throwable $e) {
            // Sin socket el Panel lo verá al recargar; el aviso ya quedó guardado.
            Log::warning('Agente: no se pudo avisar al Panel.', ['id_aviso' => $aviso->id_aviso, 'error' => $e->getMessage()]);
        }
    }

    /** Un instante como texto estable para comparar y para la llave. */
    public function marca(?CarbonInterface $fecha): ?string
    {
        return $fecha?->copy()->utc()->format('Y-m-d H:i:s');
    }

    private function estadoDe(?int $idConductor): ?ConductorEstado
    {
        return $idConductor !== null ? ConductorEstado::where('id_conductor', $idConductor)->first() : null;
    }

    private function volvioAConectarse(AgenteAviso $aviso): bool
    {
        $estado = $this->estadoDe($aviso->id_conductor);

        return $estado?->estado === 'ONLINE'
            && $estado->ultima_actualizacion !== null
            && $estado->ultima_actualizacion->greaterThan($aviso->detectado_en);
    }
}
