# The owner is told of a rule that is no longer paused.
s~ AND nr\.status = :paused~ AND nr.status IN (0, :paused)~;
