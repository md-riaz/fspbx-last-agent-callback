local Database = require 'resources.functions.database'
local lib = require 'app.last_agent_callback.lib'
-- Native app.lua loads the entry point with argv: [1] is the app name.
local uuid = lib.uuid(argv and argv[2])
local version = tonumber(argv and argv[3] or '')
local call = lib.uuid(argv and argv[4])
if uuid == '' or not version or version < 1 or version % 1 ~= 0 or call == '' then return end

-- Record the B-leg answer on the caller before touching the database.
-- The caller can finish consumption if this hook's DB connection fails.
pcall(function()
    freeswitch.API():executeString('uuid_setvar ' .. call .. ' last_agent_callback_answered ' .. uuid)
end)
lib.with_db(Database, function(dbh)
    lib.consume(dbh, uuid, version, call)
end)
