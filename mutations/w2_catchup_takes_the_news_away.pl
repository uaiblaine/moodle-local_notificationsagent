# A catch-up estimates again what only its event knew.
s~if \(\(\$context->is_catchup\(\) \|\| \$duringrebuild\) && \$subplugin->is_known_by_event_only\(\)\) \{~if (\$duringrebuild && !\$context->is_catchup() && \$subplugin->is_known_by_event_only()) {~;
