# Joining a course passes for new content.
s~if \(!\$recorded\) \{\s*return false;\s*\}~\$recorded = \$recorded ?: self::now();~;
