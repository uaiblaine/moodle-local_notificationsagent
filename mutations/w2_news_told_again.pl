# What the rule told once is news again when it repeats.
s~return !\$launched \|\| \$happened > \$launched->timemodified;~return true;~;
