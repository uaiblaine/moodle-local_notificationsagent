# A rule that waited for its days longer than a week is too late when they come.
s~if \(\$calendar >= \$recent && \(\$underway \|\| \$saved\)\) \{~if (false) {~;
