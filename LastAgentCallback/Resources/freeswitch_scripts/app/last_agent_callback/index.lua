require 'resources.functions.config'
local Database = require 'resources.functions.database'
local lib = require 'app.last_agent_callback.lib'

if not session or not session:ready() or lib.get(session, 'last_agent_callback_processed') == 'true' then return end
local function get(name) return lib.get(session, name) end
local domain = lib.uuid(get('domain_uuid'))
local name = get('domain_name')
if domain == '' or not name:match('^[%w.%-]+$') then return end
local direction = get('call_direction')

if direction == 'outbound' or (direction == 'local' and get('user_exists') == 'false') then
    -- Stock directory variables (agent_call_track.lua) authenticate the A-leg.
    local extension = lib.uuid(get('fspbx_cc_extension_uuid'))
    local agent = lib.uuid(get('fspbx_cc_agent_uuid'))
    local user = get('sip_auth_username')
    local owner = user ~= '' and (user == get('fspbx_cc_extension') or user == get('fspbx_cc_number_alias'))
    local customer = lib.normalize(get('destination_number'))
    if extension == '' or agent == '' or customer == '' or not owner
        or get('sip_authorized') ~= 'true' or get('fspbx_cc_domain_uuid') ~= domain
        or get('fspbx_cc_domain_name') ~= name or get('cc_side') == 'agent'
        or lib.uuid(get('uuid')) == '' then return end
    -- Do not replace another application's hook. The native outbound route sets
    -- effective_caller_id_number and call_direction later; capture at hangup.
    if get('api_hangup_hook') ~= '' or (get('api_reporting_hook') ~= '' and get('session_in_hangup_hook') ~= 'true') then return end
    session:setVariable('last_agent_callback_processed', 'true')
    session:setVariable('last_agent_callback_domain_uuid', domain)
    session:setVariable('last_agent_callback_extension_uuid', extension)
    session:setVariable('last_agent_callback_agent_uuid', agent)
    session:setVariable('last_agent_callback_source_call_uuid', get('uuid'))
    session:setVariable('session_in_hangup_hook', 'true')
    session:setVariable('api_hangup_hook', 'lua app.lua last_agent_callback_hangup')
    return
end
if direction ~= 'inbound' then return end

-- The stock public Phone Number route exports original_did before entering
-- the tenant context. No fallback to a mutable/internal destination_number.
local customer = lib.normalize(get('caller_id_number'))
local did = lib.normalize(get('original_did'))
local call = lib.uuid(get('uuid'))
if customer == '' or did == '' or call == '' then return end
session:setVariable('last_agent_callback_processed', 'true')

lib.with_db(Database, function(dbh)
    local route = lib.inbound_route(dbh, domain, did)
    if route == '' then return end
    local row = dbh:first_row([[
        SELECT uuid, version, agent_uuid, extension_uuid
          FROM last_agent_callbacks
         WHERE domain_uuid = :domain AND route_uuid = :route
           AND customer_number = :customer AND presented_did = :did
           AND status = 'active' AND expires_at > now()
    ]], {domain = domain, route = route, customer = customer, did = did})
    if not row then return end
    local agent, extension, uuid = lib.uuid(row.agent_uuid), lib.uuid(row.extension_uuid), lib.uuid(row.uuid)
    local old_version = tonumber(row.version)
    if agent == '' or extension == '' or uuid == '' or not old_version or old_version < 1 or old_version % 1 ~= 0 then return end
    local user = lib.agent_extension(dbh, domain, name, agent, extension, true)
    if user == '' then return end
    local claim = dbh:first_row([[
        UPDATE last_agent_callbacks
           SET status = 'claimed', claimed_at = now(), claimed_call_uuid = :call,
               version = version + 1, updated_at = now()
         WHERE uuid = :uuid AND domain_uuid = :domain AND route_uuid = :route
           AND version = :version AND status = 'active' AND expires_at > now()
        RETURNING uuid, version
    ]], {call = call, uuid = uuid, domain = domain, route = route, version = string.format("%d", old_version)})
    if not claim then return end
    local version = tonumber(claim.version)
    if not version or version % 1 ~= 0 or version < 1 then return end

    local previous_hangup, previous_continue = get('hangup_after_bridge'), get('continue_on_fail')
    -- The B-leg consumes exactly this claim on answer. If it cannot answer,
    -- release only our still-claimed row and let the native route continue.
    session:setVariable('last_agent_callback_answered', '')
    session:setVariable('originate_disposition', '')
    local ok = pcall(function()
        session:setVariable('hangup_after_bridge', 'true')
        session:setVariable('continue_on_fail', 'true')
        local dial = "{ignore_early_media=true,return_ring_ready=false,execute_on_answer='lua app.lua last_agent_callback_consume " .. uuid .. " " .. string.format('%d', version) .. " " .. call .. "'}user/" .. user .. '@' .. name
        session:execute('bridge', dial)
    end)
    if session:ready() then
        session:setVariable('hangup_after_bridge', previous_hangup)
        session:setVariable('continue_on_fail', previous_continue)
    end
    -- With early-media and ring-ready success disabled, native "call accepted"
    -- means the dialed agent answered. The B-leg hook also records an answer
    -- before DB access, including if the caller hangs up during establishment.
    if get('last_agent_callback_answered') == uuid or get('originate_disposition') == 'call accepted' then
        lib.consume(dbh, uuid, version, call)
    else
        assert(dbh:query([[
            UPDATE last_agent_callbacks
               SET status = 'active', claimed_at = NULL, claimed_call_uuid = NULL,
                   last_failure_reason = 'bridge_failed', version = version + 1, updated_at = now()
             WHERE uuid = :uuid AND version = :version AND status = 'claimed' AND claimed_call_uuid = :call
        ]], {uuid = uuid, version = string.format("%d", version), call = call}))
    end
    if not ok then freeswitch.consoleLog('WARNING', '[last_agent_callback] bridge failed; ordinary routing retained\n') end
end)
