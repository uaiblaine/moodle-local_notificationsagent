# owner_may_use_availability() does not ask whether the owner may still write an availability tree.
s~return rule::availability_allowed\(\\context_course::instance\(\(int\) \$courseid\), \$ownerid\);~return true;~;
