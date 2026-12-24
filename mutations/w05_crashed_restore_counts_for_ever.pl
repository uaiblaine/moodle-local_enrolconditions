# W05: a restore no process finishes counts for ever.
s#\$since = time\(\) - DAYSECS;#\$since = -1;# or die "W05";
