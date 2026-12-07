# rule::runtime_missing() never finds the runtime missing.
s~return empty\(\$runtimegroup\[.runtime_days.\]\)~return false \&\& empty(\$runtimegroup['runtime_days'])~;
