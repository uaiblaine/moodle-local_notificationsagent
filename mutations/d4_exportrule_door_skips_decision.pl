# exportrule.php exports the rule without the manage decision.
s~\$rule = rule::require_manage_allowed\(\s*\$context,\s*\$ruleid,\s*'[^']*',\s*rule::EFFECT_\w+,\s*rule::RULE_ADD\s*\);~\$rule = new rule(\$ruleid, rule::RULE_TYPE, rule::RULE_ADD);~;
