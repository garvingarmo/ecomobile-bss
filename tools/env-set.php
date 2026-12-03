<?php

/*
| Sets one value in this app's .env without ever printing it.
|
|   <command that outputs the value> | php tools/env-set.php KEY
|
| The value is read from standard input (first line; surrounding quotes and spaces removed) and written as
| KEY='value' (single quotes: nothing inside is interpreted). The line is replaced if KEY exists, added otherwise.
| The file keeps its owner and permissions. Prints only "KEY set (N characters)".
*/

$key = $argv[1] ?? '';
if (! preg_match('/^[A-Z][A-Z0-9_]*$/', $key)) {
    fwrite(STDERR, "Usage: <value on stdin> | php tools/env-set.php KEY\n");
    exit(2);
}

$value = rtrim((string) fgets(STDIN), "\r\n");
$value = trim($value);
if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && substr($value, -1) === $value[0]) {
    $value = substr($value, 1, -1);
}
if ($value === '') {
    fwrite(STDERR, "{$key}: no value received - .env not changed.\n");
    exit(1);
}
if (str_contains($value, "'") || str_contains($value, "\n")) {
    fwrite(STDERR, "{$key}: the value contains a single quote or a line break - set it by hand.\n");
    exit(1);
}

$file = dirname(__DIR__).'/.env';
if (! is_file($file) || ! is_writable($file)) {
    fwrite(STDERR, ".env not found or not writable: {$file}\n");
    exit(1);
}

$lines = file($file, FILE_IGNORE_NEW_LINES);
$line = "{$key}='{$value}'";
$found = false;
foreach ($lines as $i => $l) {
    if (preg_match('/^\s*'.preg_quote($key, '/').'\s*=/', $l)) {
        $lines[$i] = $line;
        $found = true;
    }
}
if (! $found) {
    $lines[] = $line;
}

// Rewrites the existing file in place, so owner and permissions stay as they are.
file_put_contents($file, implode("\n", $lines)."\n", LOCK_EX);
echo "{$key} set (".strlen($value)." characters)\n";
