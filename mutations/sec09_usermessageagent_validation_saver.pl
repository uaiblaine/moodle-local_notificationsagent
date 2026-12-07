# validation() judges the recipient as whoever saves or restores, not as the rule's owner.
s~\$ownerid = \(int\) \(\$this->rule->createdby \?\? 0\) \?: \(int\) \$USER->id;~\$ownerid = (int) \$USER->id;~;
