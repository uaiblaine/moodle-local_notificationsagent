# The late scheduler replaces only its own condition's trigger, so two observed conditions leave two.
s~\['\(userid = \? AND courseid = \? AND ruleid = \?\)'\],~['(userid = ? AND courseid = ? AND conditionid = ?)'],~;
s~\[\$userid, \$courseid, \$ruleid\]~[\$userid, \$courseid, \$conditionid]~;
