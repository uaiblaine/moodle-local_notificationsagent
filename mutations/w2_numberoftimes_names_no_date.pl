# A rule that waits for its number of times has no next date.
s~return max\(notificationsagent::now\(\), \$launched->timemodified \+ \$params->\{self::UI_TIME\}\);~return null;~;
