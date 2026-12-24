# A date rule whose restriction nobody meets on the day is never asked again.
s~\$askagain = !\$this->is_broadcast\(\) \|\| .*?;~\$askagain = !\$this->is_broadcast();~s;
