<?php
// Prints the hash of the administrator password, for admin_password_hash in config.php.
// Usage: php bin/hash-password.php   (asks for the password; it is not echoed)

if (PHP_SAPI !== 'cli') {
    exit;
}
fwrite(STDERR, 'Password: ');
system('stty -echo');
$pass = rtrim((string) fgets(STDIN), "\r\n");
system('stty echo');
fwrite(STDERR, "\n");
if (strlen($pass) < 12) {
    fwrite(STDERR, "Use at least 12 characters.\n");
    exit(1);
}
echo password_hash($pass, PASSWORD_DEFAULT), "\n";
