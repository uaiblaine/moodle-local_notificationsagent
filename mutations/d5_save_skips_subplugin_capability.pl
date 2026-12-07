# require_elements_allowed() no longer asks the subplugin's check_capability().
s~if \(!\$plugin \|\| !\$plugin->check_capability\(\$context\)\) \{~if (!\$plugin) {~;
