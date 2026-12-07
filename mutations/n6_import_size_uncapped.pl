# An import file of any size is read.
s~if \(\$size === false \|\| \$size > self::MAX_BYTES\)~if (\$size === false)~;
