# S23a: a process never reads a list again.
s#if \(\$entry === null \|\| \$entry\['time'\] <= time\(\) - \(\$ttl > 0 \? \$ttl : self::UNCACHED_TTL\)\) \{#if (\$entry === null) {# or die "S23a";
