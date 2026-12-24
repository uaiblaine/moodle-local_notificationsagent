# The upgrade drops the repeats of a rule that has gone out.
s~AND NOT EXISTS \((\s*SELECT 1\s*FROM \{notificationsagent_launched\})~AND 1 = 1 OR EXISTS ($1~;
