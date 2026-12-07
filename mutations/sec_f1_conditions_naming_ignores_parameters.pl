# A condition whose column names the deleted item but whose parameters name something else is judged broken.
s~ && \(int\) \(\$parameters\[notificationplugin::UI_ACTIVITY\] \?\? 0\) === \$objectid~~;
