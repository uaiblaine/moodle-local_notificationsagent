# editrule.php loads the rule without the editor decision.
s~\$rule = rule::require_editor_allowed\(\$context, \$typeaction, \$ruleid, \$ruletype\);~\$rule = new rule(\$ruleid, \$ruletype, \$typeaction);~;
