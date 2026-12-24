# A rule with no date of its own goes to the courses from before the upgrade.
s~\$dates->startdate < \$upgraded \|\| ~~;
