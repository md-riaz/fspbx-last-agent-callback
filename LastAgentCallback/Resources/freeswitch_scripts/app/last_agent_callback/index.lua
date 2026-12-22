require 'resources.functions.config'
local Database = require 'resources.functions.database'
local lib = require 'app.last_agent_callback.lib'

if not session or not session:ready() or session:getVariable('last_agent_callback_processed') == 'true' then return end
session:setVariable('last_agent_callback_processed', 'true')

local function release(dbh)
  if dbh then pcall(function() dbh:release() end) end
end

local domain = session:getVariable('domain_uuid') or ''
local name = session:getVariable('domain_name') or ''
if lib.uuid(domain) == '' or name == '' then return end
local direction = session:getVariable('call_direction') or ''
local ok, dbh = pcall(Database.new, 'system')
if not ok or not dbh or not dbh:connected() then return end

if direction == 'outbound' or (direction == 'local' and session:getVariable('user_exists') == 'false') then
  local did = lib.normalize(session:getVariable('destination_number'))
  local ext = lib.uuid(session:getVariable('extension_uuid'))
  local route = lib.uuid(session:getVariable('variable_dialplan_uuid'))
  if did == '' or ext == '' or route == '' then release(dbh); return end
  session:setVariable('last_agent_callback_domain_uuid', domain)
  session:setVariable('last_agent_callback_customer_number', did)
  session:setVariable('last_agent_callback_extension_uuid', ext)
  session:setVariable('last_agent_callback_source_call_uuid', session:getVariable('uuid') or '')
  session:setVariable('last_agent_callback_route_uuid', route)
  session:setVariable('last_agent_callback_presented_did', did)
  session:setVariable('last_agent_callback_fallback_destination', lib.safe_fallback(session:getVariable('fallback_destination')))
  session:setVariable('last_agent_callback_previous_hook', session:getVariable('api_hangup_hook') or '')
  session:setVariable('api_hangup_hook', 'lua app.lua last_agent_callback_hangup')
  release(dbh); return
end
if direction ~= 'inbound' then release(dbh); return end

local customer = lib.normalize(session:getVariable('caller_id_number'))
local did = lib.normalize(session:getVariable('caller_destination') or session:getVariable('destination_number'))
local route = lib.uuid(session:getVariable('variable_dialplan_uuid'))
local call = lib.uuid(session:getVariable('uuid'))
if customer == '' or did == '' or route == '' or call == '' then release(dbh); return end

local row = dbh:first_row([[select uuid,version,extension_uuid,fallback_destination from last_agent_callbacks where domain_uuid=:domain and route_uuid=:route and customer_number=:customer and presented_did=:did and status='active' and expires_at>now() limit 1]], {domain=domain,route=route,customer=customer,did=did})
if not row then release(dbh); return end
local c = dbh:first_row([[update last_agent_callbacks set status='claimed',claimed_at=now(),claimed_call_uuid=:call,version=version+1,updated_at=now() where uuid=:uuid and version=:version and status='active' returning uuid,version,extension_uuid]], {call=call,uuid=row.uuid,version=row.version})
if not c then release(dbh); return end

session:setVariable('hangup_after_bridge', 'true')
session:setVariable('continue_on_fail', 'true')
local target = 'user/' .. tostring(c.extension_uuid) .. '@' .. name
local dial = "{execute_on_answer='lua app.lua last_agent_callback_consume "..c.uuid.." "..tostring(c.version).." "..call.."'}" .. target
session:execute('bridge', dial)
local answered = (tonumber(session:getVariable('answer_uepoch') or '0') or 0) > 0
local bridged = (session:getVariable('bridge_uuid') or '') ~= '' or answered
if not bridged then
  local fallback = lib.safe_fallback(row.fallback_destination)
  if fallback ~= '' then
    session:execute('bridge', fallback)
    answered = (tonumber(session:getVariable('answer_uepoch') or '0') or 0) > 0
    bridged = (session:getVariable('bridge_uuid') or '') ~= '' or answered
  end
end
if not bridged then
  pcall(function() dbh:query([[update last_agent_callbacks set status='active',claimed_at=null,claimed_call_uuid=null,last_failure_reason='bridge_failed',version=version+1,updated_at=now() where uuid=:uuid and version=:version and status='claimed' and claimed_call_uuid=:call]], {uuid=c.uuid,version=c.version,call=call}) end)
end
release(dbh)
