<?php

namespace Tests\Unit\Jobs;

use App\Jobs\SendAiSignalScoreJob;
use App\Services\Observability\Langfuse\TraceReference;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SendAiSignalScoreJobTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'langfuse.enabled' => true,
            'langfuse.host' => 'https://cloud.langfuse.com',
            'langfuse.public_key' => 'pk',
            'langfuse.secret_key' => 'sk',
            'langfuse.environment' => 'production',
        ]);
        Http::fake(['cloud.langfuse.com/*' => Http::response(['message' => 'Accepted'], 202)]);
    }

    public function test_boolean_signal_is_sent_as_boolean_score(): void
    {
        $this->job(false)->handle();

        Http::assertSent(fn (Request $request) => $request->url() === 'https://cloud.langfuse.com/api/public/scores'
            && $request->data() === [[
                'id' => 'crm-production-trace-abc-handoff',
                'traceId' => str_repeat('a', 32),
                'observationId' => str_repeat('b', 16),
                'name' => 'handoff',
                'value' => 0,
                'dataType' => 'BOOLEAN',
                'timestamp' => '2026-11-28T10:00:00Z',
                'environment' => 'production',
            ]]);
    }

    public function test_text_signal_is_sent_as_categorical_score(): void
    {
        $this->job('won')->handle();

        Http::assertSent(fn (Request $request) => $request->data()[0]['value'] === 'won'
            && $request->data()[0]['dataType'] === 'CATEGORICAL');
    }

    private function job(bool|string $value): SendAiSignalScoreJob
    {
        return new SendAiSignalScoreJob(
            'trace-abc-handoff',
            new TraceReference(str_repeat('a', 32), str_repeat('b', 16)),
            'handoff',
            $value,
            Carbon::parse('2026-11-28T10:00:00Z')->setTimezone(config('app.timezone')),
        );
    }
}
