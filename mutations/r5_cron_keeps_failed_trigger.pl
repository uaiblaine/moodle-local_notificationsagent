# A failing trigger of a shared rule is not dropped.
s~\$this->leave_queue\(\$trigger\);(\s+\$key)~$1~;
