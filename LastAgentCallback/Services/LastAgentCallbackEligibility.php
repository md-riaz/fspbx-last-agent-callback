<?php

namespace Modules\LastAgentCallback\Services;

use App\Models\Destinations;
use App\Models\Dialplans;
use App\Services\PhoneNumberService;
use libphonenumber\PhoneNumberFormat;

class LastAgentCallbackEligibility
{
    public function __construct(private readonly PhoneNumberService $phoneNumbers)
    {
    }

    public function agentCanReceiveCallback(string $domainUuid, string $agentUuid, string $extensionUuid): bool
    {
        $agent = \App\Models\CallCenterAgents::query()
            ->where('domain_uuid', $domainUuid)
            ->where('call_center_agent_uuid', $agentUuid)
            ->where('agent_status', 'Available')
            ->first();
        if (! $agent) {
            return false;
        }

        return \App\Models\Extensions::query()
            ->where('domain_uuid', $domainUuid)
            ->where('extension_uuid', $extensionUuid)
            ->where('extension', $agent->agent_id)
            ->where('enabled', 'true')
            ->where('do_not_disturb', 'false')
            ->exists();
    }

    public function resolveRoute(string $domainUuid, string $presentedDid): ?string
    {
        $presentedDid = $this->phoneNumbers->formatForDomain($presentedDid, $domainUuid, PhoneNumberFormat::E164);
        if ($presentedDid === null) {
            return null;
        }

        $destinations = Destinations::query()
            ->where('domain_uuid', $domainUuid)
            ->where('destination_enabled', 'true')
            ->get();

        foreach ($destinations as $destination) {
            if ($this->phoneNumbers->originalDid($destination) !== $presentedDid) {
                continue;
            }

            $dialplan = Dialplans::query()
                ->where('dialplan_uuid', $destination->dialplan_uuid)
                ->where('domain_uuid', $domainUuid)
                ->first();

            if ($dialplan && $dialplan->isRoutingDestination()) {
                return $dialplan->dialplan_uuid;
            }
        }

        return null;
    }
}
