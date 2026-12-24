# A new submission leaves the rule stopped.
s~return \$file \? \(int\) \$file->timemodified \+ \(int\) \$time : null;~return null;~;
