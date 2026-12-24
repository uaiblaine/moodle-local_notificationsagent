# rules_applying_to_course() lists a paused rule.
s~\$paused \? '' : ' AND nr\.status = 0'~\$paused ? '' : ''~;
