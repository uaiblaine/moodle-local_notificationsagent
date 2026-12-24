# Whoever holds the rule back is asked about each day.
s~\$next = \$until === \$now \? \$next : max\(\$next, strtotime\('tomorrow', \$until - 1\)\);~~;
