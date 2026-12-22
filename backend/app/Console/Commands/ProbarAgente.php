<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant as TenantCentral;
use App\Services\Agente\CicloAgente;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\PoliticaAutonomia;
use App\Services\Agente\ResultadoCiclo;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Prueba del agente con datos reales (spec tenant/050, §5.3 E1-05 y §5.5 F2-02).
 *
 * Corre el ciclo para un teléfono de la flotilla y muestra qué herramientas eligió, qué devolvieron,
 * lo que el servidor le habría mandado al cliente (el resumen con sus botones) y la respuesta que
 * habría dado. No manda nada a WhatsApp ni a nadie, y todo corre dentro de una transacción que se
 * deshace al terminar: lo que escriben la hoja, las notas y el aviso a una persona se borra.
 */
#[Signature('agente:probar {flotilla : Slug de la flotilla} {telefono : Teléfono del cliente, 10 dígitos} {mensaje : Lo que escribiría el cliente} {--telefono-flotilla= : Teléfono de contacto de la flotilla para las respuestas frecuentes} {--detalle : Muestra el resultado completo de cada herramienta} {--solo-consulta : Solo herramientas de consulta, como en la etapa 01} {--y-luego=* : Mensajes siguientes del cliente, en la misma prueba y con el historial de los anteriores}')]
#[Description('Prueba el agente de logística sin enviar ni guardar nada')]
class ProbarAgente extends Command
{
    public function handle(CicloAgente $ciclo): int
    {
        if ((string) config('services.anthropic.api_key') === '') {
            $this->error('Falta ANTHROPIC_API_KEY.');

            return self::FAILURE;
        }

        $tenant = TenantCentral::where('slug', $this->argument('flotilla'))->first();

        if ($tenant === null) {
            $this->error('No existe esa flotilla.');

            return self::FAILURE;
        }

        tenancy()->initialize($tenant);
        $conexion = DB::connection('tenant');
        $conexion->beginTransaction();

        $politica = $this->option('solo-consulta') ? PoliticaAutonomia::soloConsulta() : PoliticaAutonomia::conversacion();

        try {
            $contexto = ContextoAgente::paraTelefono((string) $this->argument('telefono'), $this->option('telefono-flotilla'));

            $this->line('Flotilla: '.$tenant->slug.' · Modelo: '.config('services.anthropic.modelo_agente').' · Política: '.$politica->nombre);
            $this->line('Cliente: '.($contexto->cliente !== null ? "registrado (#{$contexto->cliente->id_cliente})" : 'no registrado')
                .' · Conversación: '.($contexto->conversacion !== null ? 'sí' : 'no'));
            $this->newLine();

            $mensajes = [(string) $this->argument('mensaje'), ...array_map('strval', (array) $this->option('y-luego'))];
            $historial = [];
            $usable = true;

            foreach ($mensajes as $turno => $mensaje) {
                if (count($mensajes) > 1) {
                    $this->info('Turno '.($turno + 1).': "'.$mensaje.'"');
                }

                $salidasAntes = count($contexto->salidas());
                $resultado = $ciclo->atender($mensaje, $contexto, $politica, $historial);
                $this->mostrar($resultado, array_slice($contexto->salidas(), $salidasAntes));
                $usable = $usable && $resultado->usable();

                if (! $resultado->usable()) {
                    break;
                }

                $historial[] = ['cliente' => $mensaje, 'agente' => (string) $resultado->respuesta];
            }
        } finally {
            $conexion->rollBack();
            tenancy()->end();
        }

        return $usable ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  list<array{texto: string, botones: array<string, string>}>  $salidas
     */
    private function mostrar(ResultadoCiclo $resultado, array $salidas): void
    {
        foreach ($resultado->ejecuciones as $i => $ejecucion) {
            $this->line(sprintf(
                '%d. %s %s → %s (%d ms%s)',
                $i + 1,
                $ejecucion->herramienta,
                json_encode($ejecucion->entrada === [] ? new \stdClass : $ejecucion->entrada, JSON_UNESCAPED_UNICODE),
                $ejecucion->resultado->estado,
                $ejecucion->milisegundos,
                $ejecucion->deMemoria ? ', de memoria' : ($ejecucion->intentos > 1 ? ", {$ejecucion->intentos} intentos" : ''),
            ));

            if ($this->option('detalle') || $ejecucion->resultado->fallo()) {
                $this->line('   '.json_encode($ejecucion->resultado->toArray(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            }
        }

        foreach ($salidas as $salida) {
            $this->newLine();
            $this->info('El servidor habría mandado (no se envió):');
            $this->line($salida['texto']);

            if ($salida['botones'] !== []) {
                $this->line('[ '.implode(' ] [ ', $salida['botones']).' ]');
            }
        }

        $this->newLine();
        $this->line("Final: {$resultado->final}".($resultado->detalle !== null ? " ({$resultado->detalle})" : ''));

        if ($resultado->cifrasInventadas !== []) {
            $this->warn('Cifras sin respaldo (la respuesta se descartaría): '.implode(', ', $resultado->cifrasInventadas));
        }

        if ($resultado->respuesta !== null) {
            $this->info('Respuesta que habría dado:');
            $this->line($resultado->respuesta);
        }

        $this->newLine();
        $this->line(sprintf(
            'Vueltas: %d · Tokens: %d de entrada, %d de salida, %d leídos de caché, %d escritos en caché · %d ms',
            $resultado->vueltas,
            $resultado->tokens['entrada'],
            $resultado->tokens['salida'],
            $resultado->tokens['cache_leida'],
            $resultado->tokens['cache_escrita'],
            $resultado->milisegundos,
        ));
        $this->newLine();
    }
}
