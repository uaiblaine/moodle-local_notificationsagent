# viewassistantreport declares no personal-data risk.
s~('local/notificationsagent:viewassistantreport' => \[)\s*'riskbitmask' => RISK_PERSONAL,~${1}~;
