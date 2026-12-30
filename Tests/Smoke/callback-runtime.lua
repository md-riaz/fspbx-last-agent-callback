-- Actual module Lua entry points against disposable PostgreSQL.
-- FreeSWITCH session/bridge and database transport are fixtures, not live SIP.
local json = require 'cjson'
local root = arg[1] or '.'
local stock = assert(arg[2], 'Pass the stock FS PBX checkout')
local scripts = root .. '/LastAgentCallback/Resources/freeswitch_scripts/'
package.path = scripts .. '?.lua;' .. scripts .. '?/init.lua;' .. package.path
local function shell_quote(s) return "'" .. s:gsub("'", "'\\''") .. "'" end
local function sql_quote(s) return "'" .. tostring(s):gsub("'", "''") .. "'" end
local function run(sql)
    local pipe = assert(io.popen('"' .. assert(os.getenv('PGBIN')) .. '/psql" -X -qAt -v ON_ERROR_STOP=1 -c ' .. shell_quote(sql), 'r'))
    local output = pipe:read('*a')
    assert(pipe:close(), 'PostgreSQL query failed')
    return output
end
local function rows(sql, params)
    sql = sql:gsub(':([%w_]+)', function(key) return sql_quote(assert(params[key], key)) end)
    if sql:match('^%s*SELECT') then
        return json.decode(run("SELECT COALESCE(json_agg(q),'[]') FROM (" .. sql .. ") q"))
    elseif sql:find('RETURNING') then
        return json.decode(run("WITH q AS (" .. sql .. ") SELECT COALESCE(json_agg(q),'[]') FROM q"))
    end
    run(sql)
    return {}
end
local DB = {}
local fail_open, fail_consume, fail_marker, expected_warning
function DB.new()
    if fail_open then return nil end
    return setmetatable({}, {__index = DB})
end
function DB:connected() return true end
function DB:release() end
function DB:query(sql, params, callback)
    if fail_consume and sql:find("SET status = 'consumed'", 1, true) then return false end
    local result = rows(sql, params)
    if callback then for _, row in ipairs(result) do callback(row) end end
    return true
end
function DB:first_row(sql, params) return rows(sql, params)[1] end
package.preload['resources.functions.database'] = function() return DB end
package.preload['resources.functions.config'] = function() scripts_dir = scripts:gsub('/$', ''); return true end
freeswitch = {
    consoleLog = function(_, message)
        if expected_warning then expected_warning = false; return end
        error('Unexpected runtime warning: ' .. message)
    end,
    API = function()
        return {executeString = function(_, command)
            local call, uuid = command:match('^uuid_setvar ([%x%-]+) last_agent_callback_answered ([%x%-]+)$')
            assert(call == session.vars.uuid and uuid)
            if fail_marker then return '-ERR' end
            session.vars.last_agent_callback_answered = uuid
            return '+OK'
        end}
    end,
}

local domain = '11111111-1111-4111-8111-111111111111'
local other = '22222222-2222-4222-8222-222222222222'
local route = '33333333-3333-4333-8333-333333333333'
local other_route = '44444444-4444-4444-8444-444444444444'
local alternate_route = '55555555-5555-4555-8555-555555555555'
local extension = '66666666-6666-4666-8666-666666666666'
local agent = '77777777-7777-4777-8777-777777777777'
local call = '88888888-8888-4888-8888-888888888888'
local call2 = '99999999-9999-4999-8999-999999999999'
local customer, did, second_did = '+8801711000001', '+8809613000002', '+8809613000003'

local function ck(ok, what) assert(ok, what); print('PASS ' .. what) end
local function value(sql) return run(sql):match('^%s*(.-)%s*$') end
local function mappings() return tonumber(value('SELECT count(*) FROM last_agent_callbacks')) end

-- Only required stock columns, with their v2.4.0 PostgreSQL types and native
-- original_did detail export. The business table uses the migration's index.
run([[
CREATE TABLE v_domains (domain_uuid uuid PRIMARY KEY, domain_name text, domain_enabled boolean);
CREATE TABLE v_dialplans (dialplan_uuid uuid PRIMARY KEY, domain_uuid uuid, dialplan_enabled text, dialplan_context text);
CREATE TABLE v_destinations (destination_uuid uuid PRIMARY KEY, domain_uuid uuid, dialplan_uuid uuid, destination_enabled text);
CREATE TABLE v_dialplan_details (dialplan_uuid uuid, domain_uuid uuid, dialplan_detail_tag text, dialplan_detail_type text, dialplan_detail_enabled boolean, dialplan_detail_data text);
CREATE TABLE v_extensions (extension_uuid uuid PRIMARY KEY, domain_uuid uuid, extension text, enabled text, do_not_disturb text);
CREATE TABLE v_call_center_agents (call_center_agent_uuid uuid PRIMARY KEY, domain_uuid uuid, agent_type text, agent_contact text, agent_status text);
CREATE TABLE last_agent_callbacks (
 uuid uuid PRIMARY KEY, domain_uuid uuid, route_uuid uuid, customer_number text, presented_did text,
 agent_uuid uuid, extension_uuid uuid, source_call_uuid uuid, status text, version integer,
 expires_at timestamptz, created_at timestamptz, updated_at timestamptz, claimed_at timestamptz,
 claimed_call_uuid uuid, answered_at timestamptz, consumed_at timestamptz, last_failure_reason text
);
CREATE UNIQUE INDEX last_agent_callbacks_active_unique ON last_agent_callbacks (domain_uuid, route_uuid, customer_number) WHERE status IN ('active','claimed');
]])
local function insert(table_name, values)
    local parts = {}
    for i, v in ipairs(values) do parts[i] = sql_quote(v) end
    run('INSERT INTO ' .. table_name .. ' VALUES (' .. table.concat(parts, ',') .. ')')
end
local function phone(tenant, id, number)
    insert('v_dialplans', {id, tenant, 'true', 'public'})
    run('INSERT INTO v_destinations VALUES (gen_random_uuid(),' .. sql_quote(tenant) .. ',' .. sql_quote(id) .. ",'true')")
    insert('v_dialplan_details', {id, tenant, 'action', 'export', 'true', 'original_did=' .. number})
end
insert('v_domains', {domain, 'tenant.example', 'true'})
insert('v_domains', {other, 'other.example', 'true'})
phone(domain, route, did)
phone(other, other_route, did)
phone(domain, alternate_route, second_did)
insert('v_extensions', {extension, domain, '101', 'true', 'false'})
insert('v_call_center_agents', {agent, domain, 'callback', 'user/101@tenant.example', 'Available'})

local function entry(name, arguments)
    argv = arguments or {[0]='app.lua', [1]=name}
    assert(loadfile(stock .. '/resources/freeswitch_scripts/app.lua'))()
end
local function new_session(vars, answer)
    return {
        vars = vars, bridges = {}, live = true,
        getVariable = function(self, key) return self.vars[key] end,
        setVariable = function(self, key, val) self.vars[key] = val end,
        ready = function(self) return self.live end,
        execute = function(self, app, data)
            assert(app == 'bridge')
            self.bridges[#self.bridges + 1] = data
            if answer then
                local id, ver, source = data:match('last_agent_callback_consume ([%x%-]+) (%d+) ([%x%-]+)')
                assert(id and ver and source)
                assert(data:find('ignore_early_media=true', 1, true))
                assert(data:find('return_ring_ready=false', 1, true))
                -- Mirror the STOCK app.lua argv layout, not global arg.
                fail_open = answer ~= true
                fail_marker = answer == 'native_only'
                entry('last_agent_callback_consume', {[0]='app.lua', [1]='last_agent_callback_consume', [2]=id, [3]=ver, [4]=source})
                fail_open, fail_marker = false, false
                self.vars.originate_disposition = answer == 'caller_cancelled' and 'ORIGINATOR_CANCEL' or 'call accepted'
                if answer == 'db_outage' then fail_consume, expected_warning = true, true end
                self.live = false
            else
                self.vars.originate_disposition = 'NO_ANSWER'
            end
        end,
    }
end

local function outbound(uuid, answered, vars)
    session = new_session({
        uuid=uuid, domain_uuid=domain, domain_name='tenant.example', call_direction='local',
        user_exists='false', destination_number=customer, sip_auth_username='101',
        sip_authorized='true', fspbx_cc_domain_uuid=domain, fspbx_cc_domain_name='tenant.example',
        fspbx_cc_extension='101', fspbx_cc_extension_uuid=extension, fspbx_cc_agent_uuid=agent,
    })
    for k,v in pairs(vars or {}) do session.vars[k] = v end
    entry('last_agent_callback')
    if session.vars.api_hangup_hook ~= 'lua app.lua last_agent_callback_hangup' then return false end
    assert(session.vars.session_in_hangup_hook == 'true')
    session.vars.call_direction = 'outbound'
    session.vars.effective_caller_id_number = did
    session.vars.callee_id_number = customer
    session.vars.answer_uepoch = answered and '100' or '0'
    session.vars.bridge_uepoch = answered and '101' or '0'
    entry('last_agent_callback_hangup')
    return true
end
local function inbound(tenant, number, answer)
    session = new_session({
        uuid=call2, domain_uuid=tenant, domain_name=tenant == domain and 'tenant.example' or 'other.example',
        call_direction='inbound', original_did=number, caller_id_number=customer,
        hangup_after_bridge='false', continue_on_fail='false',
        destination_number='800', -- internal queue transfer; deliberately not the DID
    }, answer)
    entry('last_agent_callback')
    fail_consume = false
    return session
end

local normalize = require('app.last_agent_callback.lib').normalize
ck(normalize('(0044) 20 7946 0958') == '+442079460958'
    and normalize('0044 20 7946 0958') == '+442079460958'
    and normalize('+44 20 7946 0958') == '+442079460958', 'international prefix normalized after removing formatting')
ck(outbound(call, false) and mappings() == 0, 'unanswered source call not recorded')
ck(not outbound(call, true, {sip_authorized='false'}) and mappings() == 0, 'unauthenticated source ignored')
ck(not outbound(call, true, {api_hangup_hook='other_hook'}) and mappings() == 0, 'existing hangup hook preserved')
ck(outbound(call, true) and mappings() == 1, 'answered outward call creates mapping without seeded row')
ck(value("SELECT customer_number || '/' || presented_did || '/' || route_uuid FROM last_agent_callbacks") == customer .. '/' .. did .. '/' .. route, 'distinct customer and DID, inbound route scoped to same tenant')
ck(outbound(call2, true) and mappings() == 1 and value('SELECT version FROM last_agent_callbacks') == '2', 'repeat outbound updates one active mapping')
ck(#inbound(other, did, true).bridges == 0, 'other tenant does not match')
ck(#inbound(domain, second_did, true).bridges == 0, 'other DID does not match')
run("UPDATE v_extensions SET do_not_disturb='true'")
ck(#inbound(domain, did, true).bridges == 0, 'DND uses ordinary routing')
run("UPDATE v_extensions SET do_not_disturb='false'")
run("UPDATE last_agent_callbacks SET expires_at=now()-interval '1 second'")
ck(#inbound(domain, did, true).bridges == 0, 'expired mapping uses ordinary routing')
run("UPDATE last_agent_callbacks SET expires_at=now()+interval '1 hour'")
local failed = inbound(domain, did, false)
ck(#failed.bridges == 1 and failed.bridges[1]:match('user/101@tenant%.example$'), 'bridges extension number not UUID')
ck(value('SELECT status FROM last_agent_callbacks') == 'active', 'failed bridge releases claim')
ck(failed.vars.hangup_after_bridge == 'false' and failed.vars.continue_on_fail == 'false', 'normal dialplan bridge settings restored')
local success = inbound(domain, did, true)
ck(#success.bridges == 1 and value('SELECT status FROM last_agent_callbacks') == 'consumed', 'native app argv layout consumes exact claim on answer')
ck(#inbound(domain, did, true).bridges == 0, 'consumed mapping not reused')
ck(outbound(call, true) and mappings() == 2, 'new call after consumption preserves history')
ck(#inbound(domain, did, 'caller_cancelled').bridges == 1
    and value("SELECT count(*) FROM last_agent_callbacks WHERE status='consumed'") == '2',
    'answer marker recovers hook DB failure even if caller cancels')
ck(outbound(call, true) and #inbound(domain, did, 'native_only').bridges == 1
    and value("SELECT count(*) FROM last_agent_callbacks WHERE status='consumed'") == '3',
    'native answer-only originate result recovers when marker is unavailable')
ck(outbound(call, true) and #inbound(domain, did, 'db_outage').bridges == 1
    and not expected_warning and value("SELECT count(*) FROM last_agent_callbacks WHERE status='claimed'") == '1',
    'complete DB write outage leaves claim unavailable, never reactivated')
ck(#inbound(domain, did, true).bridges == 0 and outbound(call, true)
    and value("SELECT count(*) FROM last_agent_callbacks WHERE status='claimed'") == '1',
    'unexpired ambiguous claim cannot be reused or overwritten')
run("UPDATE last_agent_callbacks SET expires_at=now()-interval '1 second' WHERE status='claimed'")
ck(outbound(call, true) and value("SELECT count(*) FROM last_agent_callbacks WHERE status='active' AND claimed_at IS NULL AND claimed_call_uuid IS NULL") == '1',
    'new eligible outbound call can replace expired claim without a cleanup job')
run("UPDATE v_destinations SET destination_enabled='false' WHERE dialplan_uuid=" .. sql_quote(route))
ck(#inbound(domain, did, true).bridges == 0, 'disabled DID uses ordinary routing')
run("UPDATE v_destinations SET destination_enabled='true' WHERE dialplan_uuid=" .. sql_quote(route))
phone(domain, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', did)
ck(#inbound(domain, did, true).bridges == 0, 'ambiguous native DID routes fail closed')
print('Callback runtime fixture passed (PostgreSQL, simulated channel/media)')
