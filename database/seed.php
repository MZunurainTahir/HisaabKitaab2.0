<?php
declare(strict_types=1);

/**
 * Creates the database schema and the sample "Hunza & Skardu" ledger.
 *
 *   php database/seed.php                 -> creates schema + demo account with a RANDOM password (printed once)
 *   php database/seed.php --fresh         -> deletes the old database file first
 *   php database/seed.php --user=zun --password='MyPass123'   -> choose your own demo account
 *
 * No password is stored in the repository.
 */
if (PHP_SAPI !== 'cli') {
    exit("Run this script from the command line.\n");
}
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/Ledger.php';

$opts = getopt('', ['fresh', 'user::', 'password::']);
$path = app_db_path();
if (isset($opts['fresh']) && is_file($path)) {
    unlink($path);
}
@mkdir(dirname($path), 0775, true);

db()->exec(file_get_contents(__DIR__ . '/schema.sql'));

$user = $opts['user'] ?? 'demo';
$password = $opts['password'] ?? bin2hex(random_bytes(5));

$st = db()->prepare('SELECT COUNT(*) FROM users WHERE username = :u');
$st->execute([':u' => $user]);
if ((int) $st->fetchColumn() > 0) {
    echo "User '$user' already exists. Use --fresh to start over.\n";
    exit(0);
}
Ledger::createAccount($user, $password);
echo "Database ready: $path\n";
echo "Demo account  ->  username: $user   password: $password\n";
echo "Start the app ->  php -S localhost:8000 -t public\n";
