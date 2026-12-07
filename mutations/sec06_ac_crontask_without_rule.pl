# The availability cron evaluates a tree with no rule set (functional regression gate: the owner check then refuses every tree).
s~\$context->set_rule\(rule::create_instance\(\(int\) \$condition->ruleid\)\);~~;
