# after_restore_course() does not erase a restored rule whose element has a malformed parameter.
s~\$this->drop_malformed_rules\(\$this->get_restored_ruleids\(\)\)~\$this->get_restored_ruleids()~;
