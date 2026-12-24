# What was told student by student is news for the class.
s~\(\$userid === notificationsagent::GENERIC_USERID \? '' : ' AND userid = :userid'\)~' AND userid = ' . \$userid~; s~\(\$userid === notificationsagent::GENERIC_USERID \? \[\] : \['userid' => \$userid\]\)~[]~;
