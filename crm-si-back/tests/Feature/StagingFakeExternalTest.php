<?php

namespace Tests\Feature;

use App\Support\StagingFakeExternal;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class StagingFakeExternalTest extends TestCase
{
    public function test_when_enabled_outgoing_requests_get_a_fake_success(): void
    {
        config(['app.staging_fake_external' => true]);
        StagingFakeExternal::register();

        $response = Http::post('https://graph.facebook.com/v21.0/123/messages', ['to' => '5491100000000']);

        $this->assertTrue($response->successful());
        $this->assertStringStartsWith('wamid.fake.', $response->json('messages.0.id'));
    }

    public function test_it_is_ignored_in_production(): void
    {
        config(['app.staging_fake_external' => true]);
        $this->app['env'] = 'production';
        Http::preventStrayRequests();

        StagingFakeExternal::register();

        $this->expectException(\RuntimeException::class);
        Http::get('https://graph.facebook.com/v21.0/me');
    }
}
