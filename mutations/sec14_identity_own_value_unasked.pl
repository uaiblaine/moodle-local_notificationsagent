# identity_value() no longer lets the user read their own field before the visibility checks.
s~if \(\$readerid === \(int\) \$person->id\) \{\s*return \$value;\s*\}~~;
