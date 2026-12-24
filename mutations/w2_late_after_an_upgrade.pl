# What went out student by student before the upgrade is not told to who joins later.
s~'ruleid = \? AND courseid = \? AND timesfired > 0'~'ruleid = ? AND courseid = ? AND timesfired < 0'~;
