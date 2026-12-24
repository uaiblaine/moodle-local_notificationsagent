# A rule that waited for its days longer than a week is too late when they come.
s~\s*\|\| \(!\$unknown && \$underway && self::waited_for_its_days\(\$rule, \$context, \$due\)\)~~;
