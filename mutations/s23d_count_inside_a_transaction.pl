# S23d: count() runs the query inside an open transaction.
s#(public static function count\(.*?)self::require_runnable\(\$sql\);#$1#s or die "S23d";
