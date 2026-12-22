<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas;

use App\Models\Tenant\WhatsappSolicitud;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\NivelHerramienta;
use App\Services\Agente\ResultadoHerramienta;
use App\Services\OfertaPedidoService;
use App\Services\Promociones\PromocionService;
use App\Services\Whatsapp\FrasesBot;
use App\Services\Whatsapp\HojaEnvioService;
use App\Services\Whatsapp\ResumenEnvioService;

/**
 * Manda al cliente el resumen del servidor con Confirmar, Corregir y Cancelar (spec tenant/050, §8 y
 * §5.5; 031 RN-42). Deja la hoja como la deja el bot (`CONFIRMANDO`, con la promoción que aplica), así
 * que el botón Confirmar de siempre crea el envío (E1-02). El texto y el precio los arma el servidor;
 * en la Fase 2 no se envía: queda en las salidas del contexto (F2-02).
 */
class MostrarResumen extends HerramientaDeHoja
{
    /** Un mensaje interactivo de WhatsApp lleva hasta 1024 caracteres. */
    private const MAX_CARACTERES = 1024;

    public function __construct(
        HojaEnvioService $hojas,
        private readonly ResumenEnvioService $resumenes,
        private readonly PromocionService $promociones,
        private readonly OfertaPedidoService $ofertas,
        private readonly FrasesBot $frases,
    ) {
        parent::__construct($hojas);
    }

    public function nombre(): string
    {
        return 'mostrar_resumen';
    }

    public function descripcion(): string
    {
        return 'Cuando la hoja ya no tiene faltantes, le manda al cliente el resumen con el precio y los botones Confirmar, Corregir y Cancelar. '
            .'El envío se crea solo si el cliente toca Confirmar.';
    }

    public function esquema(): array
    {
        return ['type' => 'object', 'properties' => [], 'required' => [], 'additionalProperties' => false];
    }

    public function nivel(): NivelHerramienta
    {
        return NivelHerramienta::Presentacion;
    }

    public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta
    {
        $hoja = $this->hojaAbierta($contexto);

        if ($hoja instanceof ResultadoHerramienta) {
            return $hoja;
        }

        $faltan = $this->faltan($hoja, $contexto);

        if ($faltan !== []) {
            return ResultadoHerramienta::error('HOJA_INCOMPLETA', 'Todavía faltan datos: '.implode('; ', array_column($faltan, 'falta')).'.', true);
        }

        if ($hoja->importe_envio === null && $this->hojas->cotizar($hoja) === null) {
            $hoja->save();

            return ResultadoHerramienta::error('SIN_PRECIO', 'No se pudo calcular el precio de este envío.', false, ['Pasa a una persona.']);
        }

        // spec tenant/044, RN-20: la hoja recuerda con qué promoción se mandó el resumen.
        $promocion = $this->promociones->promocionPara($contexto->telefonoDePromociones());
        $hoja->paso = 'confirmacion';
        $hoja->estado = WhatsappSolicitud::CONFIRMANDO;
        $hoja->id_promocion = $promocion?->id_promocion;
        $hoja->save();

        $texto = $this->resumenes->resumen($hoja, $contexto->cliente?->avisos_whatsapp !== false, $promocion, $contexto->telefonoDePromociones());

        // 031 RN-139: si ya no hay motos, se avisa antes de confirmar.
        $sinMotos = ! $hoja->programada() && ! $this->ofertas->hayConductoresDisponibles();

        if ($sinMotos) {
            $texto = $this->frases->decir('sin_motos_resumen')."\n\n".$texto;
        }

        $contexto->agregarSalida(mb_substr($texto, 0, self::MAX_CARACTERES), $this->resumenes->botonesDelResumen($hoja));

        return ResultadoHerramienta::ok([
            'mostrado' => true,
            'importe_envio' => $promocion !== null ? 0.0 : (float) $hoja->importe_envio,
            'precio_en_texto' => ResumenEnvioService::enPesos($promocion !== null ? 0.0 : (float) $hoja->importe_envio),
            'km' => $hoja->km,
            'promocion' => $promocion?->codigo,
            'sin_motos_ahora' => $sinMotos,
            'botones' => array_values($this->resumenes->botonesDelResumen($hoja)),
        ], [
            'El cliente ya ve el resumen con los botones: no lo repitas. Di en una frase que revise y toque Confirmar si todo está bien.',
            'Si quiere corregir algo, anótalo con anotar_en_hoja y vuelve a mostrar el resumen.',
        ]);
    }
}
