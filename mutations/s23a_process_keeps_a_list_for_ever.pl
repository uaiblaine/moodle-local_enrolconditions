# S23a: a process never reads a list again.
s#if \(\$entry === null \|\| !self::is_current\(\$entry, \$ttl > 0 \? \$ttl : self::UNCACHED_TTL\)\) \{#if (\$entry === null) {# or die "S23a";
