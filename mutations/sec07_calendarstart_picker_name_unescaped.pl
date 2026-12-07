# The picker prints the event name through format_text() (HTML kept) instead of format_string().
s~format_string\(\$event->name\) \. " - "~format_text(\$event->name) . " - "~;
