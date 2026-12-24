# An activity that has not opened yet counts as opened.
s~if \(\$timeaccess <= \$cmstarttime \+ \$params->\{self::UI_TIME\}\) \{~if (\$timeaccess <= \$cmstarttime + \$params->{self::UI_TIME} && \$timeaccess >= \$cmstarttime) {~;
