# A restriction that is all a rule asks is not asked again.
s~\$askagain = !\$this->is_broadcast\(\)~\$askagain = !\$this->get_isgeneric()~;
