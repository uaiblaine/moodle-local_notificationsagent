# The recipient picker shows the e-mail address whatever identity fields the viewer may see.
s~\\core_user\\fields::for_identity\(\$context\)->get_required_fields\(\)~['email']~;
