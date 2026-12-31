local M = {}

function M.normalize(raw)
    local value = tostring(raw or ''):match('^%s*(.-)%s*$')
    if not value:match('^%+?[%d%s().%-]+$') then return '' end
    local digits = value:gsub('%D+', '')
    if digits:sub(1, 2) == '00' then digits = digits:sub(3) end
    if #digits < 7 or #digits > 15 then return '' end
    return '+' .. digits
end

function M.uuid(value)
    local v = tostring(value or '')
    return v:match('^%x%x%x%x%x%x%x%x%-%x%x%x%x%-[1-5]%x%x%x%-[89aAbB]%x%x%x%-%x%x%x%x%x%x%x%x%x%x%x%x$') and v or ''
end

function M.get(session, name)
    return session:getVariable(name) or ''
end

-- FS PBX v2.4.0 generates an original_did export on literal Phone Number
-- routes. Resolve that canonical identity in the SAME enabled tenant. Do not
-- use the outbound route UUID or demand a dialplan UUID before routing.
function M.inbound_route(dbh, domain, did)
    local rows = {}
    local ok = dbh:query([[
        SELECT DISTINCT p.dialplan_uuid
          FROM v_destinations d
          JOIN v_dialplans p ON p.dialplan_uuid = d.dialplan_uuid AND p.domain_uuid = d.domain_uuid
          JOIN v_dialplan_details detail ON detail.dialplan_uuid = p.dialplan_uuid AND detail.domain_uuid = p.domain_uuid
          JOIN v_domains account ON account.domain_uuid = p.domain_uuid
         WHERE p.domain_uuid = :domain AND account.domain_enabled = 'true'
           AND p.dialplan_enabled = 'true' AND COALESCE(d.destination_enabled, 'true') = 'true'
           AND (p.dialplan_context = 'public' OR p.dialplan_context LIKE 'public@%' OR p.dialplan_context LIKE '%.public')
           AND detail.dialplan_detail_tag = 'action' AND detail.dialplan_detail_type = 'export'
           AND detail.dialplan_detail_enabled = 'true' AND detail.dialplan_detail_data = :original_did
    ]], {domain = domain, original_did = 'original_did=' .. did}, function(row)
        rows[#rows + 1] = row.dialplan_uuid
    end)
    if not ok or #rows ~= 1 then return '' end
    return M.uuid(rows[1])
end

-- Verify the current directory identity against the same tenant, never dial a
-- stored extension UUID as if it were the SIP user. The native Contact Center
-- agent 'callback' contact is user/<extension>@<domain>.
function M.agent_extension(dbh, domain, name, agent, extension, available)
    local row = dbh:first_row([[
        SELECT e.extension, e.do_not_disturb, a.agent_status, a.agent_contact
          FROM v_extensions e
          JOIN v_call_center_agents a ON a.domain_uuid = e.domain_uuid
          JOIN v_domains account ON account.domain_uuid = e.domain_uuid
         WHERE e.domain_uuid = :domain AND account.domain_name = :name
           AND account.domain_enabled = 'true' AND e.extension_uuid = :extension
           AND e.enabled = 'true' AND a.call_center_agent_uuid = :agent
           AND a.agent_type = 'callback'
    ]], {domain = domain, name = name, agent = agent, extension = extension})
    if not row then return '' end
    local user = tostring(row.extension or '')
    if not user:match('^%d+$') or row.agent_contact ~= 'user/' .. user .. '@' .. name then return '' end
    if available and (row.do_not_disturb == 'true' or row.do_not_disturb == true or row.agent_status ~= 'Available') then
        return ''
    end
    return user
end

function M.consume(dbh, uuid, version, call)
    assert(dbh:query([[
        UPDATE last_agent_callbacks
           SET status = 'consumed', answered_at = now(), consumed_at = now(), updated_at = now()
         WHERE uuid = :uuid AND version = :version AND status = 'claimed' AND claimed_call_uuid = :call
    ]], {uuid = uuid, version = string.format("%d", version), call = call}))
end

function M.with_db(Database, work)
    local ok, dbh = pcall(Database.new, 'system')
    if not ok or not dbh then return end
    local worked, err = pcall(function()
        if dbh:connected() then work(dbh) end
    end)
    pcall(function() dbh:release() end)
    if not worked then freeswitch.consoleLog('WARNING', '[last_agent_callback] database or callback operation failed; ordinary routing retained\n') end
end

return M
