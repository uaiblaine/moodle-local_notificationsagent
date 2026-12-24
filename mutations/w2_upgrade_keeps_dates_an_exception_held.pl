# The upgrade keeps the old dates of a rule that an exception held.
s~WHERE e\.ruleid = t\.ruleid AND e\.complementary = 1~WHERE e.ruleid = t.ruleid AND e.complementary = 2~;
