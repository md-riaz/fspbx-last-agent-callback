local Database = require 'resources.functions.database'
local lib = require 'app.last_agent_callback.lib'
-- Native app.lua loads the entry point with argv: [1] is the app name.
local uuid = lib.uuid(argv and argv[2])
local version = tonumber(argv and argv[3] or '')
local call = lib.uuid(argv and argv[4])
if uuid == '' or not version or version < 1 or version % 1 ~= 0 or call == '' then return end

lib.with_db(Database, function(dbh)
    assert(dbh:query([[
        UPDATE last_agent_callbacks
           SET status = 'consumed', answered_at = now(), consumed_at = now(), updated_at = now()
         WHERE uuid = :uuid AND version = :version AND status = 'claimed' AND claimed_call_uuid = :call
    ]], {uuid = uuid, version = string.format("%d", version), call = call}))
end)
