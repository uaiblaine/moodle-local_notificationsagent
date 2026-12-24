# The late scheduler ignores what the student was already sent.
s~return rule::get_times_sent\(\$ruleid, \$courseid, \$userid\) < \$owed;~return \$owed > 0;~;
