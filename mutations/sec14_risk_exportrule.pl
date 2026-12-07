# exportrule declares no personal-data risk.
s~('local/notificationsagent:exportrule' => \[)\s*'riskbitmask' => RISK_PERSONAL,~${1}~;
