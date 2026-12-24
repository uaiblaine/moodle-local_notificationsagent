# The copy of a required rule is required, and out of its writer's hands.
s~\$this->ruleaction == self::RULE_CLONE \? self::NONFORCED_RULE : \$rule->forced~\$rule->forced~;
