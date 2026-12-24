# Q02: an enrolment in an instance without the mode counts (method that filters its instances itself).
s#(foreach \(\$DB->get_records_sql\("SELECT e\.\* \$from", \$params\) as \$instance\) \{\s+)if \(\(\$plugin->get_enforcement_check_modes\(\$instance\) & \$mode\) === \$mode\) \{#$1if (true) {# or die "Q02";
