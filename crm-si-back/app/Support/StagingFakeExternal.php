<?php

namespace App\Support;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Simulador de integraciones externas para staging y local.
 *
 * Con STAGING_FAKE_EXTERNAL=true, toda llamada saliente hecha con el facade
 * Http (Meta: WhatsApp/Instagram/Messenger, MercadoPago, MercadoLibre,
 * WooCommerce, Langfuse, etc.) se intercepta y devuelve una respuesta falsa de
 * éxito: nada sale a internet y la app se comporta como si el envío hubiera
 * funcionado (ej. un mensaje queda "enviado" con un wamid inventado).
 *
 * Seguro anti-producción: con APP_ENV=production se ignora aunque esté en true.
 *
 * Límite conocido: los clientes que usan Guzzle directo (AnthropicProvider,
 * OpenAiProvider, GoogleCalendarClient) no pasan por acá. En staging se dejan
 * sin claves, así que fallan sin salir.
 */
class StagingFakeExternal
{
    public static function enabled(): bool
    {
        return (bool) config('app.staging_fake_external', false);
    }

    public static function register(): void
    {
        if (! self::enabled()) {
            return;
        }

        if (app()->environment('production')) {
            Log::warning('STAGING_FAKE_EXTERNAL está en true con APP_ENV=production: se ignora.');

            return;
        }

        Http::fake(function (Request $request) {
            $fakeId = 'fake.'.Str::uuid()->toString();

            Log::info('[staging-fake] '.$request->method().' '.$request->url());

            return Http::response([
                'success' => true,
                'id' => $fakeId,
                'message_id' => $fakeId,
                'recipient_id' => 'fake.recipient',
                'messaging_product' => 'whatsapp',
                'messages' => [['id' => 'wamid.'.$fakeId]],
                'contacts' => [],
                'data' => [],
                'paging' => ['cursors' => []],
            ], 200);
        });
    }
}
