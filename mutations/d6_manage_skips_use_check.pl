# require_manage_allowed() no longer asks require_use_allowed().
s~(throw \$refusal;\s*\}\s*)self::require_use_allowed\(\$context\);(\s*if \(\$capability !== null)~${1}${2}~;
