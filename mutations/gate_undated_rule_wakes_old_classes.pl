# A rule with no date reaches a course whatever its age.
s~\(\$unknown && !\$times && \$underway\)~(\$unknown && !\$times)~;
