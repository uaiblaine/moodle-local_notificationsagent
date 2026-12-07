# owner_may_execute() no longer asks the owner's capability.
s~if \(!\$this->check_capability\(\$target \?\? \$coursecontext, \$ownerid\)\) \{\s*return false;\s*\}~~;
