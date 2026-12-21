<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant as TenantCentral;
use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappSolicitud;
use App\Services\Whatsapp\VentasWhatsappService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Tareas diarias del agente de ventas (spec tenant/049): cierra las pruebas y cotizaciones con más
 * de 7 días sin moverse (RN-46) y vacía la ficha de quien no es cliente y no escribe hace 12 meses
 * (RN-52).
 */
#[Signature('whatsapp:limpiar-ventas')]
#[Description('Cierra las pruebas y cotizaciones de WhatsApp vencidas y vacía las fichas de prospectos sin mensajes en 12 meses')]
class LimpiarVentasWhatsapp extends Command
{
    public const MESES_DE_FICHA = 12;

    public function handle(VentasWhatsappService $ventas): int
    {
        TenantCentral::all()->each(function (TenantCentral $tenant) use ($ventas) {
            tenancy()->initialize($tenant);

            WhatsappSolicitud::query()
                ->whereIn('modo', [WhatsappSolicitud::SIMULACION, WhatsappSolicitud::COTIZACION])
                ->whereIn('estado', [WhatsappSolicitud::ABIERTA, WhatsappSolicitud::CONFIRMANDO])
                ->where('updated_at', '<', now()->subDays(WhatsappSolicitud::DIAS_DE_VIDA_COMERCIAL))
                ->each(fn (WhatsappSolicitud $solicitud) => $ventas->cerrarHoja($solicitud, WhatsappSolicitud::DESCARTADA));

            WhatsappConversacion::query()
                ->whereNull('id_cliente')
                ->where('ultimo_mensaje_en', '<', now()->subMonths(self::MESES_DE_FICHA))
                ->where(fn ($q) => $q->whereNotNull('estado_comercial')
                    ->orWhereNotNull('nombre_contacto')
                    ->orWhereNotNull('nombre_negocio')
                    ->orWhereNotNull('recogida_direccion'))
                ->update([
                    'estado_comercial' => null,
                    'paso_comercial' => null,
                    'nombre_contacto' => null,
                    'nombre_negocio' => null,
                    'tipo_cliente' => null,
                    'recogida_direccion' => null,
                    'recogida_lat' => null,
                    'recogida_lng' => null,
                    'pruebas_completadas' => 0,
                    'cotizaciones' => 0,
                ]);

            tenancy()->end();
        });

        return self::SUCCESS;
    }
}
