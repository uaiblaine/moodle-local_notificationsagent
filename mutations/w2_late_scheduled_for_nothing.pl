# A late student is scheduled in a rule none of whose actions is for them.
s~fn\(int \$userid\): bool => \$rule->has_action_for\(\$userid\)~fn(int \$userid): bool => true~;
