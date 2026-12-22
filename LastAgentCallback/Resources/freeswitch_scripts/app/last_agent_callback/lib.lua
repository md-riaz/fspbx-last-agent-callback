local M = {}

function M.normalize(raw)
  local d = tostring(raw or ''):gsub('%D+', '')
  if d:sub(1,2) == '00' and #d > 4 then d = d:sub(3) end
  if #d < 7 or #d > 15 then return '' end
  return '+' .. d
end

function M.uuid(value)
  local v = tostring(value or '')
  return v:match('^[0-9a-fA-F][0-9a-fA-F][0-9a-fA-F][0-9a-fA-F][0-9a-fA-F][0-9a-fA-F][0-9a-fA-F][0-9a-fA-F]%-[0-9a-fA-F][0-9a-fA-F][0-9a-fA-F][0-9a-fA-F]%-[1-5][0-9a-fA-F][0-9a-fA-F][0-9a-fA-F]%-[89aAbB][0-9a-fA-F][0-9a-fA-F][0-9a-fA-F]%-[0-9a-fA-F][0-9a-fA-F][0-9a-fA-F][0-9a-fA-F][0-9a-fA-F][0-9a-fA-F][0-9a-fA-F][0-9a-fA-F][0-9a-fA-F][0-9a-fA-F][0-9a-fA-F][0-9a-fA-F]$') and v or ''
end

function M.safe_fallback(value)
  local v = tostring(value or '')
  return v ~= '' and #v <= 64 and v:match('^[0-9%*%+#]+$') and v or ''
end

function M.same_hook(value, current)
  return value ~= nil and value ~= '' and value ~= current
end

return M
