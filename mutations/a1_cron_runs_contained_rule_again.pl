# A rule contained earlier in the run is evaluated again for its later rows of the batch.
s~if \(isset\(\$contained\[\$trigger->ruleid\]\) \|\| isset\(\$contained\[\$trigger->ruleid \. '/' \. \$trigger->courseid\]\)\) \{~if (false) {~;
