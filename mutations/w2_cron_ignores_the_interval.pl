# A repeating rule fires before its interval ends.
s~ && !\$rule->waits_for_interval\(\$context\)~~;
