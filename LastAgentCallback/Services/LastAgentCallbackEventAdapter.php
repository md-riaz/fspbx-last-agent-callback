<?php

namespace Modules\LastAgentCallback\Services;

class LastAgentCallbackEventAdapter
{
    public function __construct(
        private readonly LastAgentCallbackRecorder $recorder,
        private readonly LastAgentCallbackEligibility $eligibility
    ) {
    }

    public function handle(object $event): void
    {
        if (strtoupper($this->header($event, 'Event-Name')) !== 'CHANNEL_ANSWER'
            || strtolower($this->header($event, 'variable_call_direction')) !== 'inbound'
            || strtolower($this->header($event, 'Call-Direction')) !== 'outbound'
            || $this->isQueueAgentChannel($event)) {
            return;
        }

        $values = [
            'domain_uuid' => $this->header($event, 'variable_domain_uuid'),
            'route_uuid' => $this->header($event, 'variable_dialplan_uuid'),
            'agent_uuid' => $this->header($event, 'CC-Agent-UUID'),
            'extension_uuid' => $this->header($event, 'variable_extension_uuid'),
            'source_call_uuid' => $this->header($event, 'Channel-Call-UUID'),
            'original_queue_uuid' => $this->optionalUuid($event, ['CC-Queue-UUID', 'variable_cc_queue_uuid']),
            'fallback_destination' => $this->firstHeader($event, ['variable_fallback_destination', 'fallback_destination']),
            'customer_number' => $this->header($event, 'Caller-Caller-ID-Number'),
            'presented_did' => $this->header($event, 'variable_destination_number'),
            'external' => true,
            'answered' => true,
        ];

        if (in_array('', [$values['domain_uuid'], $values['route_uuid'], $values['agent_uuid'], $values['extension_uuid'], $values['source_call_uuid'], $values['customer_number'], $values['presented_did']], true)
            || ! $this->validIdentityUuids(array_filter([$values['domain_uuid'], $values['route_uuid'], $values['agent_uuid'], $values['extension_uuid'], $values['source_call_uuid'], $values['original_queue_uuid'] ?? null]))
            || $this->eligibility->resolveRoute($values['domain_uuid'], $values['presented_did']) !== $values['route_uuid']
            || ! $this->eligibility->agentCanReceiveCallback($values['domain_uuid'], $values['agent_uuid'], $values['extension_uuid'])) {
            return;
        }

        $this->recorder->recordEligibleCall($values);
    }

    private function validIdentityUuids(array $uuids): bool
    {
        foreach ($uuids as $uuid) {
            if (! is_string($uuid) || ! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $uuid)) {
                return false;
            }
        }

        return true;
    }

    private function isQueueAgentChannel(object $event): bool
    {
        foreach (['variable_cc_side', 'variable_cc_agent', 'variable_cc_member_uuid', 'variable_cc_member_session_uuid', 'variable_cc_queue', 'variable_cc_agent_uuid', 'CC-Agent'] as $header) {
            if ($this->header($event, $header) !== '') {
                return true;
            }
        }

        return false;
    }

    private function header(object $event, string $name): string
    {
        return method_exists($event, 'getHeader') ? trim((string) ($event->getHeader($name) ?? '')) : '';
    }

    private function firstHeader(object $event, array $names): ?string
    {
        foreach ($names as $name) {
            $value = $this->header($event, $name);
            if ($value !== '') {
                return $value;
            }
        }
        return null;
    }

    private function optionalUuid(object $event, array $names): ?string
    {
        $value = $this->firstHeader($event, $names);
        return $value !== null && $this->validIdentityUuids([$value]) ? $value : null;
    }
}
