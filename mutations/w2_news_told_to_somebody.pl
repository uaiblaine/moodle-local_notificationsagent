# What was told student by student is news for the class.
s~return \$userid !== notificationsagent::GENERIC_USERID \|\| !\$rule->has_told_everybody\(\$courseid, \(int\) \$happened\);~return true;~;
