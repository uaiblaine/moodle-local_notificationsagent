# Only a hidden item, not a hidden grade, counts as hidden.
s~\$grade instanceof \\grade_grade \? \$grade->is_hidden\(\) : !empty\(\$item->hidden\) \|\| !empty\(\$grade->hidden\)~\$item instanceof \\grade_item ? \$item->is_hidden() : !empty(\$item->hidden)~;
