<?php

namespace Tests\Unit\LastAgentCallback;

use Mockery;
use Modules\LastAgentCallback\Services\LastAgentCallbackEligibility;
use Modules\LastAgentCallback\Services\LastAgentCallbackEventAdapter;
use Modules\LastAgentCallback\Services\LastAgentCallbackRecorder;
use PHPUnit\Framework\TestCase;

class LastAgentCallbackEventAdapterTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_it_records_an_answered_external_queue_call(): void
    {
        $recorder = Mockery::mock(LastAgentCallbackRecorder::class);
        $eligibility = Mockery::mock(LastAgentCallbackEligibility::class);
        $eligibility->shouldReceive('resolveRoute')->once()->with('11111111-1111-4111-8111-111111111111', '+8809613829992')->andReturn('22222222-2222-4222-8222-222222222222');
        $eligibility->shouldReceive('agentCanReceiveCallback')->once()->with('11111111-1111-4111-8111-111111111111', '33333333-3333-4333-8333-333333333333', '44444444-4444-4444-8444-444444444444')->andReturnTrue();
        $recorder->shouldReceive('recordEligibleCall')->once()->with([
            'domain_uuid' => '11111111-1111-4111-8111-111111111111',
            'route_uuid' => '22222222-2222-4222-8222-222222222222',
            'agent_uuid' => '33333333-3333-4333-8333-333333333333',
            'extension_uuid' => '44444444-4444-4444-8444-444444444444',
            'source_call_uuid' => '55555555-5555-4555-8555-555555555555',
            'original_queue_uuid' => null,
            'fallback_destination' => null,
            'customer_number' => '+8801711223344',
            'presented_did' => '+8809613829992',
            'external' => true,
            'answered' => true,
        ]);

        $event = new FakeEvent([
            'Event-Name' => 'CHANNEL_ANSWER',
            'variable_call_direction' => 'inbound',
            'Call-Direction' => 'outbound',
            'variable_domain_uuid' => '11111111-1111-4111-8111-111111111111',
            'variable_dialplan_uuid' => '22222222-2222-4222-8222-222222222222',
            'CC-Agent-UUID' => '33333333-3333-4333-8333-333333333333',
            'variable_extension_uuid' => '44444444-4444-4444-8444-444444444444',
            'Channel-Call-UUID' => '55555555-5555-4555-8555-555555555555',
            'Caller-Caller-ID-Number' => '+8801711223344',
            'variable_destination_number' => '+8809613829992',
        ]);

        (new LastAgentCallbackEventAdapter($recorder, $eligibility))->handle($event);
        $this->addToAssertionCount(Mockery::getContainer()->mockery_getExpectationCount());
    }

    public function test_it_ignores_an_answer_event_with_an_invalid_identity_uuid(): void
    {
        $recorder = Mockery::mock(LastAgentCallbackRecorder::class);
        $recorder->shouldReceive('recordEligibleCall')->never();
        $eligibility = Mockery::mock(LastAgentCallbackEligibility::class);

        $event = new FakeEvent([
            'Event-Name' => 'CHANNEL_ANSWER',
            'variable_call_direction' => 'inbound',
            'Call-Direction' => 'outbound',
            'variable_domain_uuid' => 'not-a-uuid',
            'variable_dialplan_uuid' => '22222222-2222-4222-8222-222222222222',
            'CC-Agent-UUID' => '33333333-3333-4333-8333-333333333333',
            'variable_extension_uuid' => '44444444-4444-4444-8444-444444444444',
            'Channel-Call-UUID' => '55555555-5555-4555-8555-555555555555',
            'Caller-Caller-ID-Number' => '+8801711223344',
            'variable_destination_number' => '+8809613829992',
        ]);

        (new LastAgentCallbackEventAdapter($recorder, $eligibility))->handle($event);
        $this->addToAssertionCount(Mockery::getContainer()->mockery_getExpectationCount());
    }
}

final class FakeEvent
{
    public function __construct(private array $headers) {}

    public function getHeader(string $name): ?string
    {
        return $this->headers[$name] ?? null;
    }
}
