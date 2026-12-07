# restore_verdict() accepts a rule that fires more than once with no time between firings.
s~if \(\(int\) \$this->get_timesfired\(\) > self::MINIMUM_EXECUTION && \(int\) \$this->get_runtime\(\) < self::MINIMUM_RUNTIME\) \{~if (false) {~;
