<?php
// Verbindungseinstellungen
$host    = 'localhost';
$port    = 3306;
$dbname  = 'DEIN_DATENBANKNAME';
$user    = 'DEIN_BENUTZERNAME';
$pass    = 'DEIN_PASSWORT';
$charset = 'utf8mb4';

// Verbindung mit PDO herstellen
$dsn = "mysql:host=$host;port=$port;dbname=$dbname;charset=$charset";

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $user, $pass, $options);
} catch (PDOException $e) {
    error_log($e->getMessage());
    exit("Verbindung fehlgeschlagen!");
}
