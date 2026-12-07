# execute_action() asks the owner about the evaluated user, not about the recipient it messages.
s~owner_may_execute\(\$context, null, \$userto\)~owner_may_execute(\$context)~;
