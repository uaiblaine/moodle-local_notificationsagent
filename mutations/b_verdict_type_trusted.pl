# restore_verdict() believes the stored type of a row.
s~\$plugin = \$row->type === \$type\s*\?~\$plugin = true\n                    ?~;
