# detach_context() erases every rule it detaches, assigned elsewhere or not.
s~\$erased = array_values\(array_diff\(\$ruleids, array_map\('intval', \$stillassigned\)\)\);~\$erased = \$ruleids;~;
