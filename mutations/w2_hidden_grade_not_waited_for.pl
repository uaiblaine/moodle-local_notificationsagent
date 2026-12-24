# Nothing looks again on the day a hidden grade is shown.
s~return \$meets && \$until > notificationsagent::now\(\) \? \$until : null;~return null;~;
