# require_create_allowed() no longer asks require_use_allowed().
s~(throw \$refusal;\s*\}\s*)self::require_use_allowed\(\$context\);(\s*if \(!has_capability\(.local/notificationsagent:createrule.)~${1}${2}~;
