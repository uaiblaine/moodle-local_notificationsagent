# update_rule_status resumes a rule without the element checks of a save.
s~if \(!\$status\) \{\s*\$instance->require_resume_allowed\(\);\s*\}~~;
