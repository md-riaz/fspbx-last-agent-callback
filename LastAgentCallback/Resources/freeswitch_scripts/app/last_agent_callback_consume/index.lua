local Database = require 'resources.functions.database'
local lib = require 'app.last_agent_callback.lib'
local uuid = lib.uuid(arg and arg[1])
local version = tonumber((arg and arg[2]) or '')
local call = lib.uuid(arg and arg[3])
if uuid == '' or not version or call == '' then return end
local ok, dbh = pcall(Database.new, 'system')
if ok and dbh and dbh:connected() then
  pcall(function() dbh:query([[update last_agent_callbacks set status='consumed',answered_at=now(),consumed_at=now(),updated_at=now() where uuid=:uuid and version=:version and status='claimed' and claimed_call_uuid=:call]], {uuid=uuid,version=version,call=call}) end)
  pcall(function() dbh:release() end)
end
