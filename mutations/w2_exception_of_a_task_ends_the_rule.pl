# A date rule held by an exception only a task sees end is never asked again.
s~\$askagain = \$context->is_complementary\(\) && \$element->is_seen_by_task_only\(\);~\$askagain = false;~;
