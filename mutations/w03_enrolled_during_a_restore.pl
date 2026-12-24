# W03: "not enrolled" is believed while a restore replaces the course.
s#if \(!\$met && self::restore_running\(\$courseids\)\) \{#if (false) {# or die "W03";
