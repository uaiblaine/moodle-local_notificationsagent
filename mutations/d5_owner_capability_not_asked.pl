# owner_may_execute() no longer asks the owner's capability.
s~ \|\| !\$this->check_capability\(\$target \?\? \$coursecontext, \$ownerid\)~~;
