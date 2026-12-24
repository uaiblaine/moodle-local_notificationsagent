# The upgrade forgets the content that waits for its day.
s~ AND NOT EXISTS \(.*?AND t\.userid = \{notificationsagent_cache\}\.userid\)~ AND :ruleid > 0~s;
