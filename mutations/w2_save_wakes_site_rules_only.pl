# A rule saved in its course keeps its old dates in the others.
s~\$this->wake_triggers\(\);~if (\$data->courseid == SITEID) { \$this->wake_triggers(); }~;
