<?php

use App\Jobs\ProcessWhatsAppWebhookReceiptJob;
use App\Models\AutomationRun;
use App\Models\ScheduledMessage;
use App\Models\UserNotification;
use App\Models\WebhookDelivery;
use App\Models\WhatsAppWebhookReceipt;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Purga los deliveries de webhooks más viejos que la retención configurada
// (config/webhooks.php). Requiere que el scheduler corra en el deploy
// (servicio `scheduler` en docker-compose.prod.yml).
Schedule::command('model:prune', ['--model' => [WebhookDelivery::class]])->daily();
Schedule::call(function (): void {
    WhatsAppWebhookReceipt::query()
        ->where(function ($query): void {
            $query->where('status', 'pending')
                ->orWhere(function ($stale): void {
                    $stale->where('status', 'processing')
                        ->where('processing_at', '<', now()->subMinutes(4));
                });
        })
        ->orderBy('id')
        ->limit(100)
        ->get()
        ->each(function (WhatsAppWebhookReceipt $receipt): void {
            ProcessWhatsAppWebhookReceiptJob::dispatch($receipt->id, $receipt->queue_name);
        });

    WhatsAppWebhookReceipt::query()
        ->where(function ($query): void {
            $query->where(fn ($completed) => $completed->where('status', 'completed')->where('processed_at', '<', now()->subDays(7)))
                ->orWhere(fn ($failed) => $failed->where('status', 'failed')->where('created_at', '<', now()->subDays(30)));
        })
        ->delete();
})->everyMinute();
// withoutOverlapping(N): expira el lock a los N minutos en vez del default de
// 24h. Si el scheduler muere a mitad de una corrida, un lock de 24h bloquea el
// comando todo ese tiempo; con el minutero acotado, se autolibera pronto.
Schedule::command('automations:dispatch-due')->everyMinute()->withoutOverlapping(5);
Schedule::command('broadcasts:dispatch-due')->everyMinute()->withoutOverlapping(5);
Schedule::command('messages:dispatch-scheduled')->everyMinute()->withoutOverlapping(5);
// Reglas del bot desde Langfuse y versiones de los prompts de tenant hacia
// Langfuse. En segundo plano: si Langfuse tarda, no demora a los comandos de abajo.
Schedule::command('langfuse:sync-prompts')->everyMinute()->withoutOverlapping(5)->runInBackground();
// Compra por WhatsApp: recordatorios de carrito y de pago, vencimiento de la reserva de stock.
Schedule::command('whatsapp-checkouts:follow-up')->everyFiveMinutes()->withoutOverlapping(10);
// Polling IMAP de los canales de email. Los canales de chat usan webhooks; el
// correo no, así que la latencia de entrada es el intervalo de este schedule.
Schedule::command('mail:sync-channels')->everyMinute()->withoutOverlapping(10);
Schedule::command('mail:purge-expired-intakes')->daily()->withoutOverlapping();
Schedule::command('model:prune', ['--model' => [AutomationRun::class]])->dailyAt('02:15');
Schedule::command('model:prune', ['--model' => [ScheduledMessage::class]])->dailyAt('02:20');
// Notificaciones in-app: leídas > 30 días o cualquiera > 90 (UserNotification::prunable).
Schedule::command('model:prune', ['--model' => [UserNotification::class]])->dailyAt('02:30');
// Detecta difusiones trabadas en la cola: si un destinatario lleva más de 15
// minutos en `queued`, algo está tapando el worker (ver retry_after en
// config/queue.php) y hoy nadie se entera hasta que el cliente se queja.
Schedule::command('broadcasts:check-stuck')->everyFifteenMinutes()->withoutOverlapping(10);
// La creación de un grupo de WhatsApp es asíncrona (Meta confirma por
// webhook); si nunca llega, el grupo queda "creando…" para siempre sin esto.
Schedule::command('whatsapp-groups:expire-stale')->everyFifteenMinutes()->withoutOverlapping(10);

// Un worker muerto a mitad de una extracción (OOM, deploy) deja la fila en
// processing y el claim compare-and-set impide que otro job la retome: sin este
// barrido el usuario ve un spinner eterno.
Schedule::command('extractions:reclaim')->everyFiveMinutes()->withoutOverlapping();

// El upload del PDF y el encolado son dos requests: si el usuario cierra el
// diálogo entre medio, el archivo queda en disco sin que nada lo referencie.
Schedule::command('extractions:purge-orphans')->dailyAt('03:30')->withoutOverlapping();

// Una sugerencia de etapa de la IA que nadie miró en una semana ya no refleja
// la charla: se vence para que no la acepten tarde.
Schedule::command('lead-qualifier:expire-suggestions')->dailyAt('03:45')->withoutOverlapping();

// Avanza el ciclo de cobranza de los contactos vencidos. El scheduler corre
// en UTC; el command evalúa internamente si para cada tenant ya corresponde
// (BillingConfig.timezone + last_rolled_at), así que hourly es solo el
// intervalo de chequeo, no el momento real del corte.
Schedule::command('billing:roll-cycle')->hourly()->withoutOverlapping(30);
// Etapas "Contactar <mes siguiente>": el nombre se recalcula con la hora de
// la app (America/Argentina/Buenos_Aires). Hourly en vez de monthlyOn(1) para
// que, si el scheduler no corrió justo el 01 a las 00:00, se corrija en la hora.
Schedule::command('pipeline-stages:refresh-month-names')->hourly()->withoutOverlapping(10);
Schedule::command('invoices:dispatch-due')->everyMinute()->withoutOverlapping(5);
Schedule::command('workspaces:purge')->dailyAt('04:00')->withoutOverlapping(30);
// Notificación in-app a owners cuando faltan 3 y 1 día de trial (hora local del server).
Schedule::command('notifications:trial-reminders')->dailyAt('10:00')->withoutOverlapping(10);
// Campana de "Mi día": tareas por vencer/vencidas y cumpleaños (cada aviso sale una vez).
Schedule::command('notifications:my-day-reminders')->everyFiveMinutes()->withoutOverlapping(10);
// Mercado Libre, diario: renueva el token de cada cuenta conectada (aunque no
// sincronice) y resincroniza las que sí, cubriendo los updates masivos sin eventos.
Schedule::command('mercadolibre:sync')->dailyAt('05:00')->withoutOverlapping(30);
// Avisos de ZonaProp de los tenants con sync diario (corre en Apify; se paga por aviso).
Schedule::command('zonaprop:sync')->dailyAt('05:30')->withoutOverlapping(30);
