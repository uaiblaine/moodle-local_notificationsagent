# execute_action() replies in a discussion of a group the owner is not in.
s~if \(!self::owner_may_reply_in_group\(\$cm, \$ownerid, \(int\) \$thread->groupid\)\) \{~if (false) {~;
