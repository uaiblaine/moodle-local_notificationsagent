# get_contexts_for_userid() no longer finds a rule assigned nowhere in the system context.
s~if \(rule_eraser::unassigned_rules\(\[\$userid\]\)\) \{~if (false) {~;
