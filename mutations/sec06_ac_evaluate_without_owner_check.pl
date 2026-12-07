# evaluate() runs a tree for an owner who may no longer use availability.
s~if \(!self::owner_may_use_availability\(\$context, \$courseid\)\) \{\s*return false;\s*\}~~;
