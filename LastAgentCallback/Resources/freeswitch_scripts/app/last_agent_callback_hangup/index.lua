local Database = require 'resources.functions.database'
local lib = require 'app.last_agent_callback.lib'
if not session or lib.get(session, 'last_agent_callback_hangup_processed') == 'true' then return end
session:setVariable('last_agent_callback_hangup_processed', 'true')
local function get(name) return lib.get(session, name) end

local call = lib.uuid(get('last_agent_callback_source_call_uuid'))
local domain = lib.uuid(get('last_agent_callback_domain_uuid'))
local name = get('domain_name')
-- Native OutboundRouteService sets callee_id_number to the captured
-- destination expression ($1), excluding any route access prefix.
local customer = lib.normalize(get('callee_id_number'))
-- OutboundRouteService assigns this at the outbound route, after order 45.
-- It is the PBX-presented business DID, NOT the outgoing customer number.
local did = lib.normalize(get('effective_caller_id_number'))
local extension = lib.uuid(get('last_agent_callback_extension_uuid'))
local agent = lib.uuid(get('last_agent_callback_agent_uuid'))
if call == '' or domain == '' or customer == '' or did == '' or extension == '' or agent == ''
    or customer == did or get('uuid') ~= call or get('domain_uuid') ~= domain or get('call_direction') ~= 'outbound'
    or not name:match('^[%w.%-]+$')
    or (tonumber(get('answer_uepoch')) or 0) <= 0 or (tonumber(get('bridge_uepoch')) or 0) <= 0 then return end

lib.with_db(Database, function(dbh)
    local route = lib.inbound_route(dbh, domain, did)
    if route == '' or lib.agent_extension(dbh, domain, name, agent, extension, false) == '' then return end
    -- The existing partial unique index serializes repeated outbound calls.
    -- Do not overwrite an unexpired claim while another callback is being bridged.
    assert(dbh:query([[
        INSERT INTO last_agent_callbacks
            (uuid, domain_uuid, route_uuid, customer_number, presented_did, agent_uuid,
             extension_uuid, source_call_uuid, status, version, expires_at, created_at, updated_at)
        VALUES (gen_random_uuid(), :domain, :route, :customer, :did, :agent,
                :extension, :source, 'active', 1, now() + interval '24 hours', now(), now())
        ON CONFLICT (domain_uuid, route_uuid, customer_number) WHERE status IN ('active', 'claimed')
        DO UPDATE SET presented_did = EXCLUDED.presented_did, agent_uuid = EXCLUDED.agent_uuid,
                      extension_uuid = EXCLUDED.extension_uuid, source_call_uuid = EXCLUDED.source_call_uuid,
                      expires_at = EXCLUDED.expires_at, last_failure_reason = NULL, updated_at = now(),
                      status = 'active', claimed_at = NULL, claimed_call_uuid = NULL,
                      version = last_agent_callbacks.version + 1
        WHERE last_agent_callbacks.status = 'active' OR last_agent_callbacks.expires_at <= now()
    ]], {domain = domain, route = route, customer = customer, did = did,
         agent = agent, extension = extension, source = call}))
end)
