# rules_applying_to_course() lists a paused rule.
s~AND nr\.status = :active~AND (nr.status = :active OR nr.status >= 0)~;
