# restore_verdict() believes the stored complementary flag of a condition.
s~\s*\|\| \(\$type === notificationplugin::TYPE_CONDITION && !in_array\(\(int\) \$row->complementary, \$flags, true\)\)~~;
