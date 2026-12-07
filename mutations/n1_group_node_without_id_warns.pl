# A group node without an id is read as if it had one (a PHP warning on every validation).
s~\$groupid = \$child->id \?\? 0\) \{~\$groupid = \$child->id) {~;
