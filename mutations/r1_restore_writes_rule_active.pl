# A restored rule is written active, not paused.
s~\$record->status = rule::PAUSE_RULE;~\$record->status = rule::RESUME_RULE;~;
