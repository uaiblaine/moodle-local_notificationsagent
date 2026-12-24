# The upgrade looks at the last day alone.
s~\$time >= \$from; \$time = ~\$time >= \$until; \$time = ~;
