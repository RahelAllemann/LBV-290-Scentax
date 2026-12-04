<?php
// --- Verbindungseinstellungen ---------------------------------------------
$host    = 'localhost';        // hier 'localhost' verwenden, wenn die Datei direkt auf Plesk läuft
                               // von einer anderen Maschine benötigen wir hier die IP
$port    = 3306;
$dbname  = 'Datenbankname';
$user    = 'username';
$pass    = 'passwort';
$charset = 'utf8mb4';

// --- Verbindung mit PDO herstellen ----------------------------------------
$dsn = "mysql:host=$host;port=$port;dbname=$dbname;charset=$charset";

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,   // bei Fehlern Exceptions werfen
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,         // Zeilen als assoziative Arrays
    PDO::ATTR_EMULATE_PREPARES   => false,                    // echte Prepared Statements
];

try {
    $pdo = new PDO($dsn, $user, $pass, $options);
    echo "Verbindung erfolgreich!<br>";
} catch (PDOException $e) {
    error_log($e->getMessage());
    exit("Verbindung fehlgeschlagen. Bitte Host, Datenbankname, Benutzer und Passwort prüfen.");
}

// --- Beispielabfrage (Prepared Statement) ---------------------------------
try {
    $stmt = $pdo->prepare("SELECT * FROM client WHERE id = :id");
    $stmt->execute([':id' => 1]);
    $rows = $stmt->fetchAll();

    foreach ($rows as $row) {
        echo htmlspecialchars(print_r($row, true));
    }
} catch (PDOException $e) {
    error_log($e->getMessage());
    echo "Abfrage fehlgeschlagen (existiert die Tabelle?).";
}
