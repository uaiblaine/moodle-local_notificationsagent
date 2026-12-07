# The card list prints the export link unescaped.
s~<a href="\{\{ exporturl \}\}"><i class="fa fa-download me-2"></i>\{\{\#str\}\}export, local_notificationsagent\{\{/str\}\}</a>\s*\{\{/ iscontextsite\}\}~<a href="{{{ exporturl }}}"><i class="fa fa-download me-2"></i>{{#str}}export, local_notificationsagent{{/str}}</a>\n                        {{/ iscontextsite}}~;
