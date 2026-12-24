# One event rewrites the triggers of every student of the rule.
s~self::consolidate_rule_triggers\(\$ruleid, \$courseid, \$written, \$news\);~self::consolidate_rule_triggers(\$ruleid, \$courseid);~;
