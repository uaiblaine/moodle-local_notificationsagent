# A date rule whose restriction nobody meets on the day is never asked again.
s~\$askagain = !\$this->get_isgeneric\(\) \|\| .*?;~\$askagain = !\$this->get_isgeneric();~;
