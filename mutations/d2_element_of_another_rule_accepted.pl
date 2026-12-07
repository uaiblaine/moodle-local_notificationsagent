# An update or delete entry may name an element of another rule.
s~if \(!is_int\(\$key\) \|\| \(\$rows\[\$key\] \?\? null\) !== \$pluginname\) \{~if (false) {~;
