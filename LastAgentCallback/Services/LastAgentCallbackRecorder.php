<?php

namespace Modules\LastAgentCallback\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

class LastAgentCallbackRecorder
{
    public function recordEligibleCall(array $call): void
    {
        if (($call['external'] ?? false) !== true || ($call['answered'] ?? false) !== true) {
            return;
        }

        foreach (['domain_uuid', 'route_uuid', 'customer_number', 'presented_did', 'agent_uuid', 'extension_uuid'] as $field) {
            if (!isset($call[$field]) || $call[$field] === '') {
                throw new InvalidArgumentException("Missing callback field: {$field}");
            }
        }

        $now = now();
        $customerNumber = $this->normalizeNumber($call['customer_number']);
        $presentedDid = $this->normalizeNumber($call['presented_did']);

        DB::transaction(function () use ($call, $customerNumber, $presentedDid, $now): void {
            $key = [
                'domain_uuid' => $call['domain_uuid'],
                'route_uuid' => $call['route_uuid'],
                'customer_number' => $customerNumber,
            ];
            $existing = DB::table('last_agent_callbacks')->where($key)->lockForUpdate()->first();
            $values = [
                'presented_did' => $presentedDid,
                'agent_uuid' => $call['agent_uuid'],
                'extension_uuid' => $call['extension_uuid'],
                'source_call_uuid' => $call['source_call_uuid'] ?? null,
                'original_queue_uuid' => $call['original_queue_uuid'] ?? null,
                'fallback_destination' => $call['fallback_destination'] ?? null,
                'status' => 'active',
                'claimed_at' => null,
                'claimed_call_uuid' => null,
                'answered_at' => null,
                'consumed_at' => null,
                'last_failure_reason' => null,
                'expires_at' => $now->copy()->addHours(24),
                'updated_at' => $now,
            ];

            if ($existing) {
                DB::table('last_agent_callbacks')->where('uuid', $existing->uuid)->update(array_merge($values, [
                    'version' => $existing->version + 1,
                ]));
                return;
            }

            try {
                DB::table('last_agent_callbacks')->insert(array_merge($key, $values, [
                    'uuid' => (string) Str::uuid(),
                    'version' => 1,
                    'created_at' => $now,
                ]));
            } catch (QueryException $exception) {
                if (! str_contains($exception->getMessage(), 'last_agent_callbacks_active_unique')) {
                    throw $exception;
                }

                $concurrent = DB::table('last_agent_callbacks')->where($key)->lockForUpdate()->first();
                if (! $concurrent) {
                    throw $exception;
                }

                DB::table('last_agent_callbacks')->where('uuid', $concurrent->uuid)->update(array_merge($values, [
                    'version' => $concurrent->version + 1,
                ]));
            }
        });
    }

    public function findActive(string $domainUuid, string $customerNumber, string $presentedDid, ?string $routeUuid = null): ?object
    {
        $query = DB::table('last_agent_callbacks')
            ->where('domain_uuid', $domainUuid)
            ->where('customer_number', $this->normalizeNumber($customerNumber))
            ->where('presented_did', $this->normalizeNumber($presentedDid))
            ->whereIn('status', ['active', 'claimed'])
            ->where('expires_at', '>', now());
        if ($routeUuid !== null) {
            $query->where('route_uuid', $routeUuid);
        }
        return $query->first();
    }

    public function claimActive(string $uuid, string $domainUuid, string $presentedDid, string $callUuid, ?string $routeUuid = null): ?object
    {
        $did = $this->normalizeNumber($presentedDid);
        return DB::transaction(function () use ($uuid, $domainUuid, $did, $callUuid, $routeUuid): ?object {
            $mapping = DB::table('last_agent_callbacks')
                ->where('uuid', $uuid)
                ->where('domain_uuid', $domainUuid)
                ->where('presented_did', $did)
                ->when($routeUuid !== null, fn ($query) => $query->where('route_uuid', $routeUuid))
                ->where('status', 'active')
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->first();
            if (!$mapping) {
                return null;
            }
            DB::table('last_agent_callbacks')->where('uuid', $uuid)->update([
                'status' => 'claimed',
                'claimed_at' => now(),
                'claimed_call_uuid' => $callUuid,
                'version' => $mapping->version + 1,
                'updated_at' => now(),
            ]);
            return DB::table('last_agent_callbacks')->where('uuid', $uuid)->first();
        });
    }

    public function consume(string $uuid, int $version, string $callUuid): bool
    {
        return DB::table('last_agent_callbacks')->where([
            'uuid' => $uuid, 'version' => $version, 'status' => 'claimed', 'claimed_call_uuid' => $callUuid,
        ])->update(['status' => 'consumed', 'answered_at' => now(), 'consumed_at' => now(), 'updated_at' => now()]) === 1;
    }

    public function releaseClaim(string $uuid, int $version, string $reason, ?string $callUuid = null): bool
    {
        $query = DB::table('last_agent_callbacks')->where([
            'uuid' => $uuid, 'version' => $version, 'status' => 'claimed',
        ]);
        if ($callUuid !== null) {
            $query->where('claimed_call_uuid', $callUuid);
        }
        return $query->update([
            'status' => 'active', 'claimed_at' => null, 'claimed_call_uuid' => null,
            'last_failure_reason' => $reason, 'version' => $version + 1, 'updated_at' => now(),
        ]) === 1;
    }

    private function normalizeNumber(string $number): string
    {
        $digits = preg_replace('/\\D+/', '', $number);
        if ($digits === '' || strlen($digits) < 7 || strlen($digits) > 15) {
            throw new InvalidArgumentException('Invalid callback number');
        }
        return "+{$digits}";
    }
}