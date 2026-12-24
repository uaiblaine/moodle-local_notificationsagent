# What the rule told once is news again when it repeats.
s~return \$happened > \(\$history\[1\] \?\? 0\);~return true;~;
