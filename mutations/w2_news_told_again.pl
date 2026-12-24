# What the rule told once is news again when it repeats.
s~return \$happened > \(int\) \$context->get_rule\(\)\?->get_last_fired\(\$context\);~return true;~;
