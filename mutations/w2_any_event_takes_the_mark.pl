# An event that schedules nothing takes away the mark of a stopped rule.
s~!\$context->is_catchup\(\) && \$insertdata;~!\$context->is_catchup();~;
