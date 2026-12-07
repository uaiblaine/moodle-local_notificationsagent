# Only a hidden item, not a hidden grade, counts as hidden.
s~if \(empty\(\$item->hidden\) && empty\(\$grade->hidden\)\) \{~if (empty(\$item->hidden)) {~;
