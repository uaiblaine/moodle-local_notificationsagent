# owner_may_execute() asks the course, never the module the action acts in.
s~\$this->check_capability\(\$target \?\? \$coursecontext, \$ownerid\)~\$this->check_capability(\$coursecontext, \$ownerid)~;
