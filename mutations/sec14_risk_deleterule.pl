# deleterule declares no data-loss risk.
s~('local/notificationsagent:deleterule' => \[)\s*'riskbitmask' => RISK_DATALOSS,~${1}~;
