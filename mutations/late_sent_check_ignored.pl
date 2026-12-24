# A newcomer is owed a rule that has written to them as often as it went out.
s~return \$times < \$wentout && \$last < \$latest;~return true;~;
