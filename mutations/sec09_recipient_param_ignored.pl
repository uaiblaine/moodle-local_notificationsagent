# owner_may_execute() takes the user the rule is evaluated for as the target, not the recipient the action names.
s~\(int\) \(\$recipient \?\? \$context->get_userid\(\)\)~(int) \$context->get_userid()~;
