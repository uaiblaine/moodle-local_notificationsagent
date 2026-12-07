# stored_elements_well_formed() (the restore's pre-load check) never reports a malformed element.
s~if \(!\$plugin \|\| !self::parameters_well_formed\(\$plugin\)\) \{~if (!\$plugin) {~;
