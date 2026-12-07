# The import modal no longer asks require_use_allowed().
s~rule::require_use_allowed\(\$context\);(\s*if \(!has_capability\(.local/notificationsagent:importrule.)~${1}~;
