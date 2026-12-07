# "add" with a rule id is a creation again.
s~\$action === self::RULE_ADD && empty\(\$ruleid\)~\$action === self::RULE_ADD~;
