# require_manage_allowed() no longer asks the door capability.
s~if \(\$capability !== null && !has_capability\(\$capability, \$context\)\) \{\s*throw \$refusal;\s*\}~~;
