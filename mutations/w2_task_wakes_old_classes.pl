# A rule about each student is scheduled in every course of its category.
s~\(!\$assigned && rule::create_instance\(\$id\)\?->is_about_each_student\(\)\)~false~;
