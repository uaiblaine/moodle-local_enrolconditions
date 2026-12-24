# W02: "not completed" is believed while a restore replaces the course.
s#if \(!\$completed && self::restore_running\(\[\$courseid\]\)\) \{#if (false) {# or die "W02";
