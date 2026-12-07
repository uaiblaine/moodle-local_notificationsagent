# set_rule_assigned_contexts writes a rule without the manage decision.
s~\$instance = rule::require_manage_allowed\(\s*\$context,\s*\$ruleid,\s*'[^']*',\s*rule::EFFECT_\w+\s*\);~\$instance = new rule(\$ruleid, rule::RULE_TYPE, rule::RULE_ONLY);~;
