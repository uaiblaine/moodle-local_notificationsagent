# An evaluation leaves the user's other triggers of the rule beside the new one.
s~\['\(userid = \? AND courseid = \? AND ruleid = \?\)'\],~[],~;
s~array_values\(\$owner\)\n~[]\n~;
