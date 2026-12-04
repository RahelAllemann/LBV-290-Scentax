<?php
// Datenbankverbindung einbinden
require_once 'db.php';

// Vorhandene Tabellen
$tabellen = [
    'kunden_adresse',
    'produktart',
    'spaday',
    'bestellung'
];

// Ausgewählte Tabelle bestimmen
$tabelle = $_GET['tabelle'] ?? 'kunden_adresse';

// Prüfen, ob die Tabelle erlaubt ist
if (!in_array($tabelle, $tabellen, true)) {
    exit("Ungültige Tabelle!");
}

// Daten aus der ausgewählten Tabelle laden
try {
    $stmt = $pdo->prepare("SELECT * FROM `$tabelle`");
    $stmt->execute();
    $rows = $stmt->fetchAll();

} catch (PDOException $e) {
    error_log($e->getMessage());
    exit("Daten konnten nicht geladen werden.");
}
?>

<!DOCTYPE html>
<html lang="de">

<head>
    <meta charset="UTF-8">
    <title>SpaDay Datenbankverwaltung</title>
</head>

<body>

<h1>SpaDay Datenbankverwaltung</h1>

<!-- Tabelle auswählen -->
<form method="GET">

    <label>SQL-Tabelle auswählen:</label>

    <select name="tabelle">

        <?php foreach ($tabellen as $name) { ?>

            <option value="<?= htmlspecialchars($name) ?>"
                <?= $tabelle == $name ? 'selected' : '' ?>>

                <?= htmlspecialchars($name) ?>

            </option>

        <?php } ?>

    </select>

    <button type="submit">Anzeigen</button>

</form>

<h2><?= htmlspecialchars($tabelle) ?></h2>

<!-- Daten anzeigen -->
<table border="1" cellpadding="8">

    <?php if (count($rows) > 0) { ?>

        <tr>

            <?php foreach (array_keys($rows[0]) as $spalte) { ?>

                <th><?= htmlspecialchars($spalte) ?></th>

            <?php } ?>

        </tr>

        <?php foreach ($rows as $row) { ?>

            <tr>
                <?php foreach ($row as $wert) { ?>
                                               
                    <td>
                        <?= htmlspecialchars((string)($wert ?? '')) ?>
                    </td>

                <?php } ?>

            </tr>

        <?php } ?>

    <?php } else { ?>

        <tr>
            <td>Keine Datensätze vorhanden.</td>
        </tr>

    <?php } ?>

</table>

</body>
</html>
