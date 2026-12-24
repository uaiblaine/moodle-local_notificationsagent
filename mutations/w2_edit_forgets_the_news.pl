# Any save of a condition forgets what an event recorded for it.
s~\$this->changed = \$stored !== \$dataplugin->parameters;~\$this->changed = true;~;
