<?php

use App\Jobs\EnviarLatido;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// spec tenant/019, RN-04.
Schedule::command('conductor:apagar-inactivos')->everyMinute();

// spec tenant/021, RN-08.
Schedule::command('conductor:purgar-posiciones-antiguas')->daily();

// spec tenant/024: los pedidos agendados se publican 15 minutos antes de su horario.
Schedule::command('pedidos:publicar-agendados')->everyMinute();

// spec tenant/046: los cambios de ruta sin respuesta vencen solos (RN-46.2).
Schedule::command('modificaciones:vencer')->everyMinute();

// spec tenant/024: el worker de colas, sin supervisor. Los jobs con `delay()` del sistema
// (ExpirarOfertaPedido, AvisarSinConfirmar) no tienen otra forma de correr en producción, donde no
// hay ningún proceso permanente vigilado — solo este `schedule:run`.
//
// Sin `--stop-when-empty` a propósito: ambos son jobs diferidos, y un worker que se apaga en
// cuanto la cola está vacía se iría justo antes de que el job venza. Se queda los 55s sondeando.
// `runInBackground` es obligatorio: en primer plano bloquearía al resto de tareas del minuto.
Schedule::command('queue:work --max-time=55 --sleep=1 --tries=3')
    ->everyMinute()
    ->withoutOverlapping(2)
    ->runInBackground();

// spec tenant/031: WhatsApp tiene su propio worker, para que una respuesta lenta de Meta o de la IA
// no retrase `ExpirarOfertaPedido`.
// Desde la etapa 5 un mensaje puede esperar a la IA, a dos geocodificaciones y a la ruta; desde la
// 031 v1.10 (D33), también a que Gemini pase un audio a texto: 120 s de techo (`retry_after` de la
// cola es mayor), y el candado dura más que eso para que no arranquen dos workers a la vez.
// 40 s y no 55 (spec tenant/050 §5.9): el worker termina el mensaje que tiene en la mano antes de
// irse; con 55 s se pasaba del minuto, `withoutOverlapping` saltaba el arranque siguiente y un
// mensaje esperaba hasta un minuto sin nadie que lo contestara.
Schedule::command('queue:work --queue=whatsapp --max-time=40 --sleep=1 --tries=3 --timeout=120')
    ->everyMinute()
    ->withoutOverlapping(3)
    ->runInBackground();

// spec tenant/031, RN-30.
Schedule::command('whatsapp:purgar-mensajes')->daily();
// spec tenant/050, T-10 y E3-01: la traza y los objetivos del agente, a los 90 días.
Schedule::command('agente:purgar')->daily();
// spec tenant/049, RN-46 y RN-52.
Schedule::command('whatsapp:limpiar-ventas')->daily();

// spec tenant/034, RN-07: reoferta, cancelación sin conductor y pedidos atorados del modo automático.
Schedule::command('automatico:atender-sin-conductor')->everyMinute()->withoutOverlapping(2);

// spec tenant/034, RN-27.
Schedule::command('automatico:purgar-bitacora')->daily();

// spec tenant/050 §5.8: avisos del agente por eventos operativos (reglas fijas; la IA va en la cola).
Schedule::command('agente:atender-eventos')->everyMinute()->withoutOverlapping(2);

// spec tenant/035, sección 7: códigos de acceso (24 h) y llaves de pedido (48 h) de la app de clientes.
Schedule::command('clientes:purgar-codigos')->daily();

// spec tenant/034, RN-28: sin `LATIDO_URL` el job no hace nada.
Schedule::job(new EnviarLatido)->everyMinute();

// spec 051, RN-01: lo que alguien dejó a medias en "Quiero una prueba" no se guarda.
Schedule::command('prueba:purgar-verificaciones')->daily();
