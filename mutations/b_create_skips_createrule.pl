# require_create_allowed() no longer asks createrule.
s~if \(!has_capability\(.local/notificationsagent:createrule., \$context\)\) \{\s*throw \$refusal;\s*\}~~;
