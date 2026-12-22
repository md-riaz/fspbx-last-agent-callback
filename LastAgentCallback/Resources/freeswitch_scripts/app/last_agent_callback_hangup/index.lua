local Database = require 'resources.functions.database'
local lib = require 'app.last_agent_callback.lib'
if not session or session:getVariable('last_agent_callback_hangup_processed') == 'true' then return end
session:setVariable('last_agent_callback_hangup_processed', 'true')

local dbh
local ok = pcall(function() dbh = Database.new('system') end)
if ok and dbh and dbh:connected() then
  local uuid = lib.uuid(session:getVariable('last_agent_callback_source_call_uuid'))
  local domain = lib.uuid(session:getVariable('last_agent_callback_domain_uuid'))
  local customer = lib.normalize(session:getVariable('last_agent_callback_customer_number'))
  local did = lib.normalize(session:getVariable('last_agent_callback_presented_did') or session:getVariable('destination_number'))
  local route = lib.uuid(session:getVariable('last_agent_callback_route_uuid'))
  local ext = lib.uuid(session:getVariable('last_agent_callback_extension_uuid'))
  local agent = lib.uuid(session:getVariable('fspbx_cc_agent_uuid'))
  local answered = tonumber(session:getVariable('answer_uepoch') or '0') or 0
  if uuid ~= '' and domain ~= '' and customer ~= '' and did ~= '' and route ~= '' and ext ~= '' and agent ~= '' and answered > 0 then
    pcall(function() dbh:query([[insert into last_agent_callbacks(uuid,domain_uuid,route_uuid,customer_number,presented_did,agent_uuid,extension_uuid,source_call_uuid,fallback_destination,status,version,expires_at,created_at,updated_at) select gen_random_uuid(),:domain,dialplan_uuid,:customer,:did,:agent,:ext,:source,:fallback,'active',1,now()+interval '24 hours',now(),now() from v_dialplans where dialplan_uuid=:route and dialplan_enabled='true' limit 1]], {domain=domain,customer=customer,did=did,agent=agent,ext=ext,source=uuid,fallback=lib.safe_fallback(session:getVariable('last_agent_callback_fallback_destination')),route=route}) end)
  end
  pcall(function() dbh:release() end)
end

local previous = session:getVariable('last_agent_callback_previous_hook') or ''
local current = 'lua app.lua last_agent_callback_hangup'
if lib.same_hook(previous, current) then pcall(function() freeswitch.API():executeString(previous) end) end
