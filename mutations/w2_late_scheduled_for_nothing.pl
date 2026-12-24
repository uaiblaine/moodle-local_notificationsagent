# A late student is scheduled in a rule none of whose actions is for them.
s~ \|\| !\$rule->has_action_for\(\$userid\)~~;
