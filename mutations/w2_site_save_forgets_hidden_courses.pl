# The save of a site rule drops the triggers of the courses it cannot schedule now.
s~(            )(\$this->delete_cache\(\);\s*schedule_rules_task::queue)~$1\$this->delete_triggers();\n$1$2~;
