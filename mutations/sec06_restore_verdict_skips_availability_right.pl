# restore_verdict() accepts an availability tree whatever the deciding user may write.
s~\n\s*\|\| \(\$isac && trim\(\(string\) \$plugin->get_parameters\(\)\) !== ''\s*&& !self::availability_allowed\(\$context, \$userid\)\)~~;
