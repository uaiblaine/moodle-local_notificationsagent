# A newcomer is owed a rule that has written to them as often as it went out.
s~\$missed = \$times < \$wentout && \$last < \$latest;~\$missed = true;~;
