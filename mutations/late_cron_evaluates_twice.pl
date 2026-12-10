# The trigger cron evaluates a rule again for a later row of the same course and user.
s~if \(isset\(\$evaluated\[\$key\]\)\) \{~if (false) {~;
