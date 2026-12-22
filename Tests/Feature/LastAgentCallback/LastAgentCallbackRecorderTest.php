<?php

namespace Tests\Feature\LastAgentCallback;

use App\Models\Destinations;
use App\Models\Dialplans;
use App\Services\PhoneNumberService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class LastAgentCallbackRecorderTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_stores_an_answered_eligible_external_call_as_the_current_mapping(): void
    {
        $domainUuid = '11111111-1111-1111-1111-111111111111';
        $routeUuid = '22222222-2222-2222-2222-222222222222';
        $agentUuid = '33333333-3333-3333-3333-333333333333';
        $extensionUuid = '44444444-4444-4444-4444-444444444444';
        $callUuid = '55555555-5555-5555-5555-555555555555';

        app(\Modules\LastAgentCallback\Services\LastAgentCallbackRecorder::class)->recordEligibleCall([
            'domain_uuid' => $domainUuid,
            'route_uuid' => $routeUuid,
            'agent_uuid' => $agentUuid,
            'extension_uuid' => $extensionUuid,
            'source_call_uuid' => $callUuid,
            'customer_number' => '+8801711223344',
            'presented_did' => '+8809613829992',
            'external' => true,
            'answered' => true,
        ]);

        $this->assertDatabaseHas('last_agent_callbacks', [
            'domain_uuid' => $domainUuid,
            'route_uuid' => $routeUuid,
            'agent_uuid' => $agentUuid,
            'extension_uuid' => $extensionUuid,
            'source_call_uuid' => $callUuid,
            'customer_number' => '+8801711223344',
            'presented_did' => '+8809613829992',
            'status' => 'active',
            'version' => 1,
        ]);

        app(\Modules\LastAgentCallback\Services\LastAgentCallbackRecorder::class)->recordEligibleCall([
            'domain_uuid' => $domainUuid,
            'route_uuid' => $routeUuid,
            'agent_uuid' => $agentUuid,
            'extension_uuid' => $extensionUuid,
            'source_call_uuid' => '66666666-6666-6666-6666-666666666666',
            'customer_number' => '8801711223344',
            'presented_did' => '8809613829992',
            'external' => true,
            'answered' => true,
        ]);

        $this->assertDatabaseHas('last_agent_callbacks', [
            'domain_uuid' => $domainUuid,
            'route_uuid' => $routeUuid,
            'customer_number' => '+8801711223344',
            'source_call_uuid' => '66666666-6666-6666-6666-666666666666',
            'version' => 2,
        ]);
        $this->assertSame(1, $this->getConnection()->table('last_agent_callbacks')->count());
    }

    public function test_it_resolves_an_enabled_routing_did_for_the_callback_tenant(): void
    {
        $domainUuid = '11111111-1111-1111-1111-111111111111';
        $routeUuid = '22222222-2222-2222-2222-222222222222';
        Destinations::query()->create([
            'destination_uuid' => '33333333-3333-3333-3333-333333333333',
            'domain_uuid' => $domainUuid,
            'dialplan_uuid' => $routeUuid,
            'destination_number' => '+8809613829992',
            'destination_enabled' => 'true',
        ]);
        Dialplans::query()->create([
            'dialplan_uuid' => $routeUuid,
            'domain_uuid' => $domainUuid,
            'dialplan_enabled' => 'true',
            'dialplan_destination' => 'true',
            'dialplan_number' => 'callback',
        ]);

        $service = app(\Modules\LastAgentCallback\Services\LastAgentCallbackEligibility::class);
        $this->assertSame($routeUuid, $service->resolveRoute($domainUuid, '+8809613829992'));
    }

    public function test_it_finds_an_unexpired_mapping_by_tenant_customer_and_did(): void
    {
        $row = $this->createMapping();
        $service = app(\Modules\LastAgentCallback\Services\LastAgentCallbackRecorder::class);

        $found = $service->findActive($row->domain_uuid, '8801711223344', '8809613829992');

        $this->assertNotNull($found);
        $this->assertSame($row->uuid, $found->uuid);
        $this->assertNull($service->findActive('99999999-9999-9999-9999-999999999999', '8801711223344', '8809613829992'));
        $this->assertNull($service->findActive($row->domain_uuid, '8801711223344', '8809613829993'));
    }

    public function test_it_claims_an_unexpired_active_mapping_once_and_consumes_only_matching_claim(): void
    {
        $row = $this->createMapping();
        $service = app(\Modules\LastAgentCallback\Services\LastAgentCallbackRecorder::class);

        $claimed = $service->claimActive($row->uuid, $row->domain_uuid, $row->presented_did, '77777777-7777-7777-7777-777777777777', '22222222-2222-2222-2222-222222222222');

        $this->assertNotNull($claimed);
        $this->assertSame('claimed', $claimed->status);
        $this->assertSame(2, $claimed->version);
        $this->assertNull($service->claimActive($row->uuid, $row->domain_uuid, $row->presented_did, '88888888-8888-8888-8888-888888888888', '99999999-9999-9999-9999-999999999999'));
        $this->assertNull($service->claimActive($row->uuid, $row->domain_uuid, $row->presented_did, '88888888-8888-8888-8888-888888888888', '22222222-2222-2222-2222-222222222222'));
        $this->assertTrue($service->consume($row->uuid, 2, '77777777-7777-7777-7777-777777777777'));
        $this->assertFalse($service->consume($row->uuid, 2, '99999999-9999-9999-9999-999999999999'));
        $this->assertDatabaseHas('last_agent_callbacks', ['uuid' => $row->uuid, 'status' => 'consumed']);
    }

    public function test_it_releases_a_claim_without_changing_a_newer_version(): void
    {
        $row = $this->createMapping();
        $service = app(\Modules\LastAgentCallback\Services\LastAgentCallbackRecorder::class);

        $service->claimActive($row->uuid, $row->domain_uuid, $row->presented_did, '77777777-7777-7777-7777-777777777777');

        $this->assertTrue($service->releaseClaim($row->uuid, 2, 'no_answer'));
        $this->assertDatabaseHas('last_agent_callbacks', [
            'uuid' => $row->uuid,
            'status' => 'active',
            'version' => 3,
            'last_failure_reason' => 'no_answer',
        ]);
        $this->assertFalse($service->releaseClaim($row->uuid, 2, 'stale'));
    }

    private function createMapping(): object
    {
        $this->getConnection()->table('last_agent_callbacks')->insert([
            'uuid' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa',
            'domain_uuid' => '11111111-1111-1111-1111-111111111111',
            'route_uuid' => '22222222-2222-2222-2222-222222222222',
            'customer_number' => '+8801711223344',
            'presented_did' => '+8809613829992',
            'agent_uuid' => '33333333-3333-3333-3333-333333333333',
            'extension_uuid' => '44444444-4444-4444-4444-444444444444',
            'status' => 'active',
            'version' => 1,
            'expires_at' => now()->addHour(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (object) $this->getConnection()->table('last_agent_callbacks')->where('uuid', 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa')->first();
    }
}
