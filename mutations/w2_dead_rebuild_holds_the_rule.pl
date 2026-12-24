# The mark of a rebuild that died holds the rule for ever.
s~ && \(int\) \$since > self::now\(\) - self::REBUILD_LIMIT~~;
