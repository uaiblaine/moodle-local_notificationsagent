# require_targets_allowed() no longer asks assignrule in a category.
s~if \(!\$category \|\| !\$context \|\| !has_capability\(\$capability, \$context\)\) \{~if (!\$category || !\$context) {~;
