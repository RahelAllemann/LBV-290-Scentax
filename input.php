
<?php
session_start();
require_once 'db.php';

// Alle erlaubten Tabellen
$tabellen = [
    'adresse',
    'bestellposition',
    'bestellung',
    'kunden',
    'kunden_adresse',
    'produkt',
    'produktart',
    'spaday',
    'warenkorb',
    'warenkorb_produkt'
];

// Sicherheitstoken erstellen
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrf = $_SESSION['csrf_token'];

$tabelle = $_GET['tabelle'] ?? 'kunden_adresse';

if (!in_array($tabelle, $tabellen, true)) {
    exit('Ungültige Tabelle!');
}

$meldung = '';
$fehler = '';

// Spalten und Primärschlüssel ermitteln
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM `$tabelle`");
    $spaltenInfo = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $spalten = array_column($spaltenInfo, 'Field');

    $primaerSchluessel = [];

    foreach ($spaltenInfo as $info) {
        if ($info['Key'] === 'PRI') {
            $primaerSchluessel[] = $info['Field'];
        }
    }

    if (empty($primaerSchluessel)) {
        exit('Diese Tabelle besitzt keinen Primärschlüssel.');
    }

    // POST-Aktionen: Bearbeiten oder Löschen
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {

        if (!hash_equals($csrf, $_POST['csrf_token'] ?? '')) {
            throw new Exception('Ungültige Sicherheitsanfrage.');
        }

        $aktion = $_POST['aktion'] ?? '';

        // Primärschlüsselwerte übernehmen
        $pk = $_POST['pk'] ?? [];

        if (!is_array($pk)) {
            throw new Exception('Ungültige Datensatz-ID.');
        }

        foreach ($primaerSchluessel as $key) {
            if (!array_key_exists($key, $pk)) {
                throw new Exception('Primärschlüssel fehlt.');
            }
        }

        // WHERE-Bedingung erstellen
        $bedingungen = [];
        $parameter = [];

        foreach ($primaerSchluessel as $i => $key) {
            $platzhalter = ':pk' . $i;
            $bedingungen[] = "`$key` = $platzhalter";
            $parameter[$platzhalter] = $pk[$key];
        }

        $where = implode(' AND ', $bedingungen);

        // DATENSATZ LÖSCHEN
        if ($aktion === 'loeschen') {

            $sql = "DELETE FROM `$tabelle` WHERE $where";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($parameter);

            $_SESSION['meldung'] = 'Datensatz wurde erfolgreich gelöscht.';

            header('Location: input.php?tabelle=' . urlencode($tabelle));
            exit;
        }

        // DATENSATZ BEARBEITEN
        if ($aktion === 'bearbeiten') {

            $werte = $_POST['werte'] ?? [];

            if (!is_array($werte)) {
                throw new Exception('Ungültige Eingabedaten.');
            }

            $aenderungen = [];
            $updateParameter = [];

            foreach ($spaltenInfo as $info) {

                $spalte = $info['Field'];

                // Primärschlüssel bleiben unverändert
                if (in_array($spalte, $primaerSchluessel, true)) {
                    continue;
                }

                if (!array_key_exists($spalte, $werte)) {
                    throw new Exception('Ein Feld fehlt: ' . $spalte);
                }

                $platzhalter = ':wert_' . count($aenderungen);

                $aenderungen[] = "`$spalte` = $platzhalter";

                $wert = $werte[$spalte];

                // Leere Felder bei erlaubtem NULL als NULL speichern
                if ($wert === '' && $info['Null'] === 'YES') {
                    $wert = null;
                }

                $updateParameter[$platzhalter] = $wert;
            }

            if (!empty($aenderungen)) {

                $sql = "UPDATE `$tabelle`
                        SET " . implode(', ', $aenderungen) . "
                        WHERE $where";

                $stmt = $pdo->prepare($sql);

                $stmt->execute(
                    array_merge($updateParameter, $parameter)
                );
            }

            $_SESSION['meldung'] = 'Datensatz wurde erfolgreich gespeichert.';

            header('Location: input.php?tabelle=' . urlencode($tabelle));
            exit;
        }

        throw new Exception('Unbekannte Aktion.');
    }

    // Meldung nach Weiterleitung anzeigen
    if (isset($_SESSION['meldung'])) {
        $meldung = $_SESSION['meldung'];
        unset($_SESSION['meldung']);
    }

    // Datensatz zum Bearbeiten laden
    $bearbeiten = null;

    if (isset($_GET['bearbeiten'], $_GET['pk'])) {

        $pk = $_GET['pk'];

        if (!is_array($pk)) {
            throw new Exception('Ungültiger Datensatz.');
        }

        $bedingungen = [];
        $parameter = [];

        foreach ($primaerSchluessel as $i => $key) {

            if (!isset($pk[$key])) {
                throw new Exception('Primärschlüssel fehlt.');
            }

            $platzhalter = ':edit' . $i;

            $bedingungen[] = "`$key` = $platzhalter";
            $parameter[$platzhalter] = $pk[$key];
        }

        $sql = "SELECT * FROM `$tabelle`
                WHERE " . implode(' AND ', $bedingungen);

        $stmt = $pdo->prepare($sql);
        $stmt->execute($parameter);

        $bearbeiten = $stmt->fetch();

        if (!$bearbeiten) {
            throw new Exception('Datensatz wurde nicht gefunden.');
        }
    }

    // Alle Datensätze laden
    $stmt = $pdo->query("SELECT * FROM `$tabelle`");
    $rows = $stmt->fetchAll();

    echo($row.count);   

    // Suchfunktion
    $suche = trim($_GET['suche'] ?? '');

    if ($suche !== '') {
        $rows = array_filter($rows, function ($row) use ($suche) {
            foreach ($row as $wert) {
                if (stripos((string)($wert ?? ''), $suche) !== false) {
                    return true;
                }
            }
            return false;
        });
    }

} catch (Throwable $e) {

    error_log($e->getMessage());
    $fehler = $e->getMessage();

    $rows = $rows ?? [];
    $spalten = $spalten ?? [];
    $bearbeiten = $bearbeiten ?? null;
    $suche = $suche ?? '';
}

$anzahl = count($rows ?? []);


// Primärschlüssel eines Datensatzes als Link aufbauen
function bearbeitenLink($tabelle, $row, $primaerSchluessel) {

    $pk = [];

    foreach ($primaerSchluessel as $key) {
        $pk[$key] = $row[$key];
    }

    return 'input.php?' . http_build_query([
        'tabelle' => $tabelle,
        'bearbeiten' => 1,
        'pk' => $pk
    ]);
}


// Eingabetyp anhand des Datenbanktyps bestimmen
function feldTyp($type) {

    $type = strtolower($type);

    if (str_contains($type, 'date') && !str_contains($type, 'datetime')) {
        return 'date';
    }

    if (str_contains($type, 'time')) {
        return 'time';
    }

    if (preg_match('/int|decimal|float|double/', $type)) {
        return 'number';
    }

    return 'text';
}
?>

<!DOCTYPE html>
<html lang="de">

<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>SpaDay | Datenbankverwaltung</title>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@500;600;700&display=swap" rel="stylesheet">

<style>

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: 'DM Sans', sans-serif;
    background: #f6f4ef;
    color: #363c34;
}

/* Seitenleiste */

.sidebar {
    position: fixed;
    left: 0;
    top: 0;
    width: 255px;
    height: 100vh;
    background: #65715f;
    padding: 35px 22px;
    color: white;
    overflow-y: auto;
}

.logo {
    font-family: 'Playfair Display', serif;
    font-size: 35px;
}

.logo-subtitle {
    font-size: 10px;
    letter-spacing: 3px;
    color: #d9dfd3;
    margin-top: 5px;
    margin-bottom: 45px;
}

.nav-title {
    font-size: 10px;
    letter-spacing: 2px;
    color: #d0d8ca;
    margin-bottom: 15px;
}

.nav-link {
    display: block;
    text-decoration: none;
    color: #edf0e9;
    padding: 12px 14px;
    border-radius: 9px;
    margin-bottom: 6px;
    font-size: 13px;
    transition: 0.2s;
}

.nav-link:hover,
.nav-link.active {
    background: #84917c;
    color: white;
}

.sidebar-footer {
    margin-top: 35px;
    font-size: 11px;
    color: #d0d8ca;
}

/* Hauptbereich */

.main {
    margin-left: 255px;
    padding: 45px 55px;
}

.topbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 45px;
}

.topbar-label {
    font-size: 11px;
    letter-spacing: 2px;
    color: #84917c;
    text-transform: uppercase;
}

.admin {
    background: white;
    padding: 10px 17px;
    border-radius: 30px;
    font-size: 12px;
    color: #65715f;
}

h1 {
    font-family: 'Playfair Display', serif;
    font-size: 38px;
    font-weight: 500;
    margin-bottom: 10px;
}

.intro {
    color: #85877e;
    font-size: 14px;
    margin-bottom: 35px;
}

/* Statistik */

.stats {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 18px;
    margin-bottom: 35px;
}

.stat-card {
    background: white;
    padding: 23px;
    border-radius: 13px;
    border: 1px solid #eeece5;
}

.stat-label {
    font-size: 12px;
    color: #85877e;
    margin-bottom: 12px;
}

.stat-number {
    font-family: 'Playfair Display', serif;
    font-size: 30px;
    color: #65715f;
}

/* Karten */

.content-card {
    background: white;
    border-radius: 15px;
    padding: 30px;
    border: 1px solid #eeece5;
    margin-bottom: 25px;
}

.card-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 15px;
    margin-bottom: 25px;
}

h2 {
    font-family: 'Playfair Display', serif;
    font-size: 25px;
    font-weight: 500;
}

.count {
    background: #edf0e9;
    color: #65715f;
    padding: 7px 13px;
    border-radius: 30px;
    font-size: 11px;
}

/* Formulare */

.filter-form {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    margin-bottom: 25px;
}

select,
input,
textarea {
    border: 1px solid #e6e4dc;
    border-radius: 8px;
    padding: 11px 13px;
    background: #faf9f6;
    font-family: inherit;
    font-size: 13px;
    color: #363c34;
}

select {
    min-width: 210px;
}

.filter-form input {
    flex: 1;
    min-width: 160px;
}

button,
.btn {
    border: none;
    border-radius: 8px;
    padding: 11px 17px;
    background: #65715f;
    color: white;
    font-family: inherit;
    font-size: 12px;
    cursor: pointer;
    text-decoration: none;
    display: inline-block;
    transition: 0.2s;
}

button:hover,
.btn:hover {
    background: #4e5a49;
}

.btn-delete {
    background: #a65e55;
}

.btn-delete:hover {
    background: #88473f;
}

.btn-edit {
    background: #84917c;
}

.btn-edit:hover {
    background: #65715f;
}

.btn-cancel {
    background: #e9e7df;
    color: #55594f;
}

.btn-cancel:hover {
    background: #d9d6cc;
}

/* Tabelle */

.table-wrapper {
    overflow-x: auto;
    width: 100%;
}

table {
    width: 100%;
    border-collapse: collapse;
    font-size: 12px;
    white-space: nowrap;
}

th {
    text-align: left;
    background: #f4f3ed;
    color: #65715f;
    padding: 15px 13px;
    font-size: 10px;
    letter-spacing: 1px;
    text-transform: uppercase;
}

td {
    padding: 13px;
    border-bottom: 1px solid #f0eee8;
    color: #55594f;
}

tr:hover td {
    background: #faf9f6;
}

.actions {
    display: flex;
    gap: 7px;
    align-items: center;
}

.actions form {
    display: inline;
}

.actions button,
.actions .btn {
    padding: 8px 11px;
    font-size: 11px;
}

.empty {
    text-align: center;
    padding: 40px;
    color: #92948b;
}

/* Bearbeiten */

.edit-form {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 18px;
}

.field {
    display: flex;
    flex-direction: column;
    gap: 7px;
}

.field label {
    font-size: 12px;
    color: #65715f;
    font-weight: 600;
}

.field input,
.field textarea {
    width: 100%;
}

.field textarea {
    min-height: 90px;
    resize: vertical;
}

.readonly {
    background: #efeee8;
    color: #888a80;
}

.edit-buttons {
    grid-column: 1 / -1;
    display: flex;
    gap: 10px;
    margin-top: 10px;
}

.message {
    padding: 15px 18px;
    border-radius: 9px;
    background: #e8efe5;
    color: #52684d;
    margin-bottom: 25px;
    font-size: 13px;
}

.error {
    padding: 15px 18px;
    border-radius: 9px;
    background: #f6e8e5;
    color: #994e45;
    margin-bottom: 25px;
    font-size: 13px;
}

.footer {
    text-align: center;
    margin-top: 35px;
    color: #a3a398;
    font-size: 11px;
}

/* Responsive */

@media (max-width: 1000px) {

    .sidebar {
        width: 210px;
    }

    .main {
        margin-left: 210px;
        padding: 30px 25px;
    }

    .stats {
        grid-template-columns: 1fr;
    }
}

@media (max-width: 650px) {

    .sidebar {
        position: relative;
        width: 100%;
        height: auto;
    }

    .sidebar-footer {
        display: none;
    }

    .main {
        margin-left: 0;
        padding: 25px 15px;
    }

    h1 {
        font-size: 30px;
    }

    .content-card {
        padding: 18px;
    }

    .edit-form {
        grid-template-columns: 1fr;
    }

    .topbar {
        margin-bottom: 30px;
    }
}

</style>
</head>

<body>

<!-- SEITENLEISTE -->

<aside class="sidebar">

    <div class="logo">SpaDay</div>

    <div class="logo-subtitle">
        WELLNESS & BEAUTY
    </div>

    <div class="nav-title">
        DATENBANKVERWALTUNG
    </div>

    <?php foreach ($tabellen as $name): ?>

        <a
            class="nav-link <?= $tabelle === $name ? 'active' : '' ?>"
            href="?tabelle=<?= urlencode($name) ?>"
        >
            <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $name))) ?>
        </a>

    <?php endforeach; ?>

    <div class="sidebar-footer">
        © 2026 SpaDay<br>
        Database Management
    </div>

</aside>


<!-- HAUPTBEREICH -->

<main class="main">

    <div class="topbar">

        <div class="topbar-label">
            SpaDay / Administration
        </div>

        <div class="admin">
            ● Administrator
        </div>

    </div>


    <h1>Datenbankverwaltung</h1>

    <p class="intro">
        Verwalte deine SpaDay-Daten an einem Ort.
        Du kannst Datensätze anzeigen, bearbeiten und löschen.
    </p>


    <?php if ($meldung): ?>
        <div class="message">
            <?= htmlspecialchars($meldung) ?>
        </div>
    <?php endif; ?>

    <?php if ($fehler): ?>
        <div class="error">
            <?= htmlspecialchars($fehler) ?>
        </div>
    <?php endif; ?>


    <!-- STATISTIK -->

    <section class="stats">

        <div class="stat-card">

            <div class="stat-label">
                Datenbanktabellen
            </div>

            <div class="stat-number">
                <?= count($tabellen) ?>
            </div>

        </div>


        <div class="stat-card">

            <div class="stat-label">
                Ausgewählte Tabelle
            </div>

            <div class="stat-number" style="font-size:21px">

                <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $tabelle))) ?>

            </div>

        </div>


        <div class="stat-card">

            <div class="stat-label">
                Angezeigte Datensätze
            </div>

            <div class="stat-number">
                <?= $anzahl ?>
            </div>

        </div>

    </section>


    <!-- BEARBEITEN -->

    <?php if ($bearbeiten): ?>

        <section class="content-card">

            <div class="card-heading">

                <h2>Datensatz bearbeiten</h2>

                <div class="count">
                    <?= htmlspecialchars($tabelle) ?>
                </div>

            </div>


            <form method="POST" class="edit-form">

                <input type="hidden" name="csrf_token"
                       value="<?= htmlspecialchars($csrf) ?>">

                <input type="hidden" name="aktion" value="bearbeiten">


                <?php foreach ($primaerSchluessel as $key): ?>

                    <input
                        type="hidden"
                        name="pk[<?= htmlspecialchars($key) ?>]"
                        value="<?= htmlspecialchars((string)$bearbeiten[$key]) ?>"
                    >

                <?php endforeach; ?>


                <?php foreach ($spaltenInfo as $info):

                    $name = $info['Field'];
                    $wert = $bearbeiten[$name] ?? '';
                    $istPrimaer = in_array($name, $primaerSchluessel, true);

                ?>

                    <div class="field">

                        <label>
                            <?= htmlspecialchars($name) ?>

                            <?php if ($istPrimaer): ?>
                                (Primärschlüssel)
                            <?php endif; ?>

                        </label>


                        <?php if ($istPrimaer): ?>

                            <input
                                type="text"
                                class="readonly"
                                value="<?= htmlspecialchars((string)$wert) ?>"
                                disabled
                            >

                        <?php elseif (preg_match('/text/', strtolower($info['Type']))): ?>

                            <textarea
                                name="werte[<?= htmlspecialchars($name) ?>]"
                            ><?= htmlspecialchars((string)$wert) ?></textarea>

                        <?php else: ?>

                            <input
                                type="<?= feldTyp($info['Type']) ?>"
                                name="werte[<?= htmlspecialchars($name) ?>]"
                                value="<?= htmlspecialchars((string)$wert) ?>"
                                <?= $info['Null'] === 'NO' ? 'required' : '' ?>
                                <?= feldTyp($info['Type']) === 'number' ? 'step="any"' : '' ?>
                            >

                        <?php endif; ?>

                    </div>

                <?php endforeach; ?>


                <div class="edit-buttons">

                    <button type="submit">
                        Änderungen speichern
                    </button>

                    <a
                        class="btn btn-cancel"
                        href="input.php?tabelle=<?= urlencode($tabelle) ?>"
                    >
                        Abbrechen
                    </a>

                </div>

            </form>

        </section>

    <?php endif; ?>


    <!-- DATEN ANZEIGEN -->

    <section class="content-card">

        <div class="card-heading">

            <h2>
                <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $tabelle))) ?>
            </h2>

            <div class="count">
                <?= $anzahl ?> Datensätze
            </div>

        </div>


        <!-- TABELLENAUSWAHL UND SUCHE -->

        <form method="GET" class="filter-form">

            <select name="tabelle">

                <?php foreach ($tabellen as $name): ?>

                    <option
                        value="<?= htmlspecialchars($name) ?>"
                        <?= $tabelle === $name ? 'selected' : '' ?>
                    >

                        <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $name))) ?>

                    </option>

                <?php endforeach; ?>

            </select>


            <input
                type="text"
                name="suche"
                placeholder="Datensatz suchen ..."
                value="<?= htmlspecialchars($suche) ?>"
            >


            <button type="submit">
                Suchen
            </button>


            <a
                class="btn btn-cancel"
                href="?tabelle=<?= urlencode($tabelle) ?>"
            >
                Zurücksetzen
            </a>

        </form>


        <!-- DATENTABELLE -->

        <div class="table-wrapper">

            <table>

                <thead>

                    <tr>

                        <?php foreach ($spalten as $spalte): ?>

                            <th>
                                <?= htmlspecialchars($spalte) ?>
                            </th>

                        <?php endforeach; ?>

                        <th>Aktionen</th>

                    </tr>

                </thead>


                <tbody>

                    <?php if ($anzahl > 0): ?>

                        <?php foreach ($rows as $row): ?>

                            <tr>

                                <?php foreach ($spalten as $spalte): ?>

                                    <td>

                                        <?= htmlspecialchars((string)($row[$spalte] ?? 'NULL')) ?>

                                    </td>

                                <?php endforeach; ?>


                                <!-- BEARBEITEN UND LÖSCHEN -->

                                <td>

                                    <div class="actions">

                                        <a
                                            class="btn btn-edit"
                                            href="<?= htmlspecialchars(bearbeitenLink($tabelle, $row, $primaerSchluessel)) ?>"
                                        >
                                            Bearbeiten
                                        </a>


                                        <form
                                            method="POST"
                                            onsubmit="return confirm('Möchtest du diesen Datensatz wirklich löschen?');"
                                        >

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= htmlspecialchars($csrf) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="aktion"
                                                value="loeschen"
                                            >


                                            <?php foreach ($primaerSchluessel as $key): ?>

                                                <input
                                                    type="hidden"
                                                    name="pk[<?= htmlspecialchars($key) ?>]"
                                                    value="<?= htmlspecialchars((string)$row[$key]) ?>"
                                                >

                                            <?php endforeach; ?>


                                            <button type="submit" class="btn-delete">
                                                Löschen
                                            </button>

                                        </form>

                                    </div>

                                </td>

                            </tr>

                        <?php endforeach; ?>


                    <?php else: ?>

                        <tr>

                            <td
                                colspan="<?= count($spalten) + 1 ?>"
                                class="empty"
                            >
                                Keine Datensätze gefunden.
                            </td>

                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>


    <div class="footer">
        SpaDay · Mit Liebe zur Entspannung gestaltet
    </div>

</main>

</body>
</html>
