<?php
session_start();
require_once 'db.php';

// Alle erlaubten Tabellen (Basis + dynamisch erstellte)
$basisTabellen = [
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

$alleDbTabellen = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
$tabellen = array_values(array_unique(array_merge($basisTabellen, $alleDbTabellen)));

// Sicherheitstoken erstellen
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

$tabelle = $_GET['tabelle'] ?? 'kunden_adresse';
if (!in_array($tabelle, $tabellen, true)) {
    exit('Ungültige Tabelle!');
}

$meldung = $_SESSION['meldung'] ?? '';
unset($_SESSION['meldung']);
$fehler = '';
$joinAktiv = true;

// Automatische Verbindungen für alle SpaDay-Tabellen.
// Aufbau: [Tabelle, Alias, linkes Alias, linke Spalte, rechte Spalte]
$joinPlaene = [

    'kunden' => [
        ['spaday', 'sp', 't', 'spaday_id', 'spaday_id'],
        ['kunden_adresse', 'ka', 't', 'kunden_id', 'kunden_id'],
        ['adresse', 'ad', 'ka', 'adresse_id', 'adresse_id'],
    ],

    'adresse' => [
        ['kunden_adresse', 'ka', 't', 'adresse_id', 'adresse_id'],
        ['kunden', 'ku', 'ka', 'kunden_id', 'kunden_id'],
        ['spaday', 'sp', 'ku', 'spaday_id', 'spaday_id'],
    ],

    'bestellung' => [
        ['kunden', 'ku', 't', 'kunden_id', 'kunden_id'],
        ['spaday', 'sp', 'ku', 'spaday_id', 'spaday_id'],
    ],

    'bestellposition' => [
        ['bestellung', 'be', 't', 'bestell_id', 'bestellung_id'],
        ['produkt', 'pr', 't', 'produkt_id', 'produkt_id'],
        ['kunden', 'ku', 'be', 'kunden_id', 'kunden_id'],
        ['spaday', 'sp', 'pr', 'spaday_id', 'spaday_id'],
        ['produktart', 'pa', 'pr', 'produktart_id', 'produktart_id'],
    ],

    'produkt' => [
        ['produktart', 'pa', 't', 'produktart_id', 'produktart_id'],
        ['spaday', 'sp', 't', 'spaday_id', 'spaday_id'],
    ],

    'produktart' => [
        ['produkt', 'pr', 't', 'produktart_id', 'produktart_id'],
        ['spaday', 'sp', 'pr', 'spaday_id', 'spaday_id'],
    ],

    'spaday' => [
        ['kunden', 'ku', 't', 'spaday_id', 'spaday_id'],
        ['produkt', 'pr', 't', 'spaday_id', 'spaday_id'],
        ['produktart', 'pa', 'pr', 'produktart_id', 'produktart_id'],
    ],

    'warenkorb' => [
        ['kunden', 'ku', 't', 'kunden_id', 'kunden_id'],
        ['spaday', 'sp', 'ku', 'spaday_id', 'spaday_id'],
    ],

    'warenkorb_produkt' => [
        ['warenkorb', 'wa', 't', 'warenkorb_id', 'warenkorb_id'],
        ['produkt', 'pr', 't', 'produkt_id', 'produkt_id'],
        ['kunden', 'ku', 'wa', 'kunden_id', 'kunden_id'],
        ['spaday', 'sp', 'pr', 'spaday_id', 'spaday_id'],
        ['produktart', 'pa', 'pr', 'produktart_id', 'produktart_id'],
    ],

    'kunden_adresse' => [
        ['kunden', 'ku', 't', 'kunden_id', 'kunden_id'],
        ['adresse', 'ad', 't', 'adresse_id', 'adresse_id'],
        ['spaday', 'sp', 'ku', 'spaday_id', 'spaday_id'],
    ],
];

// Hilfsfunktionen
function whereBedingung(array $pk, array $primaerSchluessel, string $prefix = 'pk'): array
{
    $bedingungen = [];
    $parameter = [];
    foreach ($primaerSchluessel as $i => $key) {
        if (!array_key_exists($key, $pk)) {
            throw new Exception('Primärschlüssel fehlt.');
        }
        $platzhalter = ':' . $prefix . $i;
        $bedingungen[] = "`$key` = $platzhalter";
        $parameter[$platzhalter] = $pk[$key];
    }
    return [implode(' AND ', $bedingungen), $parameter];
}

function bearbeitenLink($tabelle, $row, $primaerSchluessel)
{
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

function feldTyp($type)
{
    $type = strtolower((string)$type);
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

function istBildSpalte(string $spalte, string $wert): bool
{
    if (preg_match('/bild|image|foto|img|avatar/i', $spalte)) {
        return true;
    }
    return (bool)preg_match('/\.(jpe?g|png|gif|webp|svg)(\?.*)?$/i', trim($wert));
}

function bildPfad(string $wert): string
{
    $w = trim($wert);
    if (preg_match('#^https?://#i', $w)) {
        return $w;
    }
    if (is_file(__DIR__ . '/uploads/' . ltrim($w, '/'))) {
        return 'uploads/' . ltrim($w, '/');
    }
    return ltrim($w, '/');
}

function bildUploadSpeichern(string $feld = 'bild_upload'): ?string
{
    if (empty($_FILES[$feld]['name']) || $_FILES[$feld]['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($_FILES[$feld]['error'] !== UPLOAD_ERR_OK) {
        throw new Exception('Fehler beim Bildupload.');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($_FILES[$feld]['tmp_name']);
    $erlaubt = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/gif'  => 'gif',
        'image/webp' => 'webp'
    ];
    if (!isset($erlaubt[$mime])) {
        throw new Exception('Nur JPG, PNG, GIF oder WEBP sind erlaubt.');
    }
    $ordner = __DIR__ . '/uploads';
    if (!is_dir($ordner) && !mkdir($ordner, 0755, true)) {
        throw new Exception('Ordner uploads konnte nicht angelegt werden.');
    }
    $name = uniqid('spaday_', true) . '.' . $erlaubt[$mime];
    if (!move_uploaded_file($_FILES[$feld]['tmp_name'], $ordner . '/' . $name)) {
        throw new Exception('Bild konnte nicht gespeichert werden.');
    }
    return 'uploads/' . $name;
}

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

    // POST-Aktionen: Tabelle erstellen, Datensatz erstellen, Bearbeiten oder Löschen
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($csrf, $_POST['csrf_token'] ?? '')) {
            throw new Exception('Ungültige Sicherheitsanfrage.');
        }

        $aktion = $_POST['aktion'] ?? '';

        // TABELLE ERSTELLEN
        if ($aktion === 'tabelle_erstellen') {
            $neuerName = strtolower(trim($_POST['neue_tabelle'] ?? ''));
            $spaltenEingabe = trim($_POST['neue_spalten'] ?? '');

            if (!preg_match('/^[a-z][a-z0-9_]{1,40}$/', $neuerName)) {
                throw new Exception('Ungültiger Tabellenname (nur a-z, 0-9, _).');
            }

            $defs = ["`id` INT AUTO_INCREMENT PRIMARY KEY"];
            foreach (array_filter(array_map('trim', explode(',', $spaltenEingabe))) as $sp) {
                if (!preg_match('/^([a-z][a-z0-9_]{0,30})\s+(VARCHAR\(\d+\)|INT|DECIMAL\(\d+,\d+\)|TEXT|DATE)$/i', $sp, $m)) {
                    throw new Exception('Ungültige Spaltendefinition: ' . $sp);
                }
                $defs[] = "`{$m[1]}` " . strtoupper($m[2]);
            }

            $pdo->exec("CREATE TABLE IF NOT EXISTS `$neuerName` (" . implode(', ', $defs) . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $_SESSION['meldung'] = "Tabelle '$neuerName' wurde erstellt.";
            header('Location: input.php?tabelle=' . urlencode($neuerName));
            exit;
        }

        // DATENSATZ ERSTELLEN
        if ($aktion === 'erstellen') {
            $werte = $_POST['werte'] ?? [];
            if (!is_array($werte)) {
                throw new Exception('Ungültige Eingabedaten.');
            }

            $hochgeladen = bildUploadSpeichern();
            $insertSpalten = [];
            $platzhalter = [];
            $params = [];

            foreach ($spaltenInfo as $info) {
                $spalte = $info['Field'];
                if (str_contains(strtolower((string)$info['Extra']), 'auto_increment')) {
                    continue;
                }
                $wert = $werte[$spalte] ?? null;
                if ($hochgeladen && istBildSpalte($spalte, (string)$wert)) {
                    $wert = $hochgeladen;
                }
                if ($wert === '' && $info['Null'] === 'YES') {
                    $wert = null;
                }
                $ph = ':ins_' . $spalte;
                $insertSpalten[] = "`$spalte`";
                $platzhalter[] = $ph;
                $params[$ph] = $wert;
            }

            $sql = "INSERT INTO `$tabelle` (" . implode(', ', $insertSpalten) . ") VALUES (" . implode(', ', $platzhalter) . ")";
            $pdo->prepare($sql)->execute($params);

            $_SESSION['meldung'] = 'Neuer Datensatz wurde erfolgreich erstellt.';
            header('Location: input.php?tabelle=' . urlencode($tabelle));
            exit;
        }

        // Primärschlüsselwerte übernehmen für Bearbeiten / Löschen
        $pk = $_POST['pk'] ?? [];
        if (!is_array($pk)) {
            throw new Exception('Ungültige Datensatz-ID.');
        }
        [$where, $parameter] = whereBedingung($pk, $primaerSchluessel, 'pk');


        // DATENSATZ LÖSCHEN
        if ($aktion === 'loeschen') {

            try {
                $pdo->beginTransaction();

                // Fremdschlüssel suchen, die auf die aktuelle Tabelle zeigen
                $fkStmt = $pdo->prepare("
            SELECT
                TABLE_NAME,
                COLUMN_NAME
            FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
            WHERE REFERENCED_TABLE_SCHEMA = DATABASE()
              AND REFERENCED_TABLE_NAME = :tabelle
        ");

                $fkStmt->execute([':tabelle' => $tabelle]);
                $referenzen = $fkStmt->fetchAll(PDO::FETCH_ASSOC);

                // Abhängige reine Verknüpfungstabellen entfernen
                foreach ($referenzen as $ref) {

                    $kindTabelle = $ref['TABLE_NAME'];
                    $kindSpalte = $ref['COLUMN_NAME'];

                    // Spaltennamen sicherstellen
                    if (
                        !preg_match('/^[a-zA-Z0-9_]+$/', $kindTabelle) ||
                        !preg_match('/^[a-zA-Z0-9_]+$/', $kindSpalte)
                    ) {
                        continue;
                    }

                    // Alle Spalten der Kindtabelle ermitteln
                    $infoStmt = $pdo->query(
                        "SHOW COLUMNS FROM `$kindTabelle`"
                    );

                    $kindSpalten = $infoStmt->fetchAll(PDO::FETCH_ASSOC);

                    // Primärschlüssel ermitteln
                    $pkKind = [];

                    foreach ($kindSpalten as $spalteInfo) {
                        if ($spalteInfo['Key'] === 'PRI') {
                            $pkKind[] = $spalteInfo['Field'];
                        }
                    }

                    // Fremdschlüssel der Kindtabelle ermitteln
                    $kindFkStmt = $pdo->prepare("
                SELECT COLUMN_NAME
                FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = :kindTabelle
                  AND REFERENCED_TABLE_NAME IS NOT NULL
            ");

                    $kindFkStmt->execute([
                        ':kindTabelle' => $kindTabelle
                    ]);

                    $kindFks = $kindFkStmt->fetchAll(PDO::FETCH_COLUMN);

                    // Nur reine Verknüpfungstabellen automatisch löschen.
                    // Beispiel: kunden_adresse
                    $istVerknuepfung =
                        count($kindSpalten) > 0 &&
                        count($pkKind) === count($kindSpalten) &&
                        count($kindFks) === count($kindSpalten);

                    if ($istVerknuepfung) {

                        $deleteLink = $pdo->prepare(
                            "DELETE FROM `$kindTabelle`
                 WHERE `$kindSpalte` = :wert"

                        );

                        $deleteLink->execute([

                            ':wert' => $pk[$kindSpalte]

                        ]);
                    }
                }

                // Gewünschten Datensatz löschen
                $sql = "DELETE FROM `$tabelle` WHERE $where";

                $stmt = $pdo->prepare($sql);
                $stmt->execute($parameter);

                $pdo->commit();

                $_SESSION['meldung'] =
                    'Datensatz wurde erfolgreich gelöscht.';
            } catch (Throwable $e) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                throw $e;
            }

            header('Location: input.php?tabelle=' . urlencode($tabelle));
            exit;
        }


        // DATENSATZ BEARBEITEN
        if ($aktion === 'bearbeiten') {
            $werte = $_POST['werte'] ?? [];
            if (!is_array($werte)) {
                throw new Exception('Ungültige Eingabedaten.');
            }

            $hochgeladen = bildUploadSpeichern();
            $aenderungen = [];
            $updateParameter = [];

            foreach ($spaltenInfo as $info) {
                $spalte = $info['Field'];
                if (in_array($spalte, $primaerSchluessel, true)) {
                    continue;
                }
                if (!array_key_exists($spalte, $werte)) {
                    throw new Exception('Ein Feld fehlt: ' . $spalte);
                }

                $wert = $werte[$spalte];
                if ($hochgeladen && istBildSpalte($spalte, (string)$wert)) {
                    $wert = $hochgeladen;
                }
                if ($wert === '' && $info['Null'] === 'YES') {
                    $wert = null;
                }

                $platzhalter = ':wert_' . count($aenderungen);
                $aenderungen[] = "`$spalte` = $platzhalter";
                $updateParameter[$platzhalter] = $wert;
            }

            if (!empty($aenderungen)) {
                $sql = "UPDATE `$tabelle`
                        SET " . implode(', ', $aenderungen) . "
                        WHERE $where";
                $stmt = $pdo->prepare($sql);
                $stmt->execute(array_merge($updateParameter, $parameter));
            }

            $_SESSION['meldung'] = 'Datensatz wurde erfolgreich gespeichert.';
            header('Location: input.php?tabelle=' . urlencode($tabelle));
            exit;
        }

        throw new Exception('Unbekannte Aktion.');
    }

    // Datensatz zum Bearbeiten laden
    $bearbeiten = null;
    if (isset($_GET['bearbeiten'], $_GET['pk'])) {
        $pk = $_GET['pk'];
        if (!is_array($pk)) {
            throw new Exception('Ungültiger Datensatz.');
        }
        [$where, $editParams] = whereBedingung($pk, $primaerSchluessel, 'edit');
        $stmt = $pdo->prepare("SELECT * FROM `$tabelle` WHERE $where");
        $stmt->execute($editParams);
        $bearbeiten = $stmt->fetch();
        if (!$bearbeiten) {
            throw new Exception('Datensatz wurde nicht gefunden.');
        }
    }

    // Datensätze laden (Standard oder INNER JOIN)
    // Datensätze mit automatischen Tabellenverbindungen laden

    $joinSql = '';
    $selectSql = ["`t`.*"];
    $spaltenAnzeige = [];

    foreach ($joinPlaene[$tabelle] ?? [] as $join) {

        [$joinTabelle, $alias, $linksAlias, $linksSpalte, $rechtsSpalte] = $join;

        $joinSql .= "
        LEFT JOIN `$joinTabelle` AS `$alias`
        ON `$linksAlias`.`$linksSpalte` = `$alias`.`$rechtsSpalte`
    ";

        // Spalten der verbundenen Tabelle ermitteln
        $joinInfo = $pdo->query(
            "SHOW COLUMNS FROM `$joinTabelle`"
        )->fetchAll(PDO::FETCH_ASSOC);

        foreach ($joinInfo as $info) {

            $spalte = $info['Field'];
            $neuerName = $alias . '__' . $spalte;

            $selectSql[] =
                "`$alias`.`$spalte` AS `$neuerName`";

            $spaltenAnzeige[$neuerName] =
                $joinTabelle . '.' . $spalte;
        }
    }

    // Basisdatensätze und verbundene Daten gemeinsam abrufen
    $sql = "
    SELECT " . implode(', ', $selectSql) . "
    FROM `$tabelle` AS `t`
    $joinSql
";

    $stmt = $pdo->query($sql);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Spaltenüberschriften vorbereiten
    $spalten = !empty($rows)
        ? array_keys($rows[0])
        : $spalten;

    foreach ($spalten as $spalte) {
        if (!isset($spaltenAnzeige[$spalte])) {
            $spaltenAnzeige[$spalte] = $spalte;
        }
    }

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
?>
<!DOCTYPE html>
<html lang="de">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SpaDay | Datenbankverwaltung</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@500;600;700&display=swap%22 rel=" stylesheet">
    <link rel="stylesheet" href="style.css">
</head>

<body>

    <!-- SEITENLEISTE -->
    <aside class="sidebar">
        <div class="logo">SpaDay</div>
        <div class="logo-subtitle">WELLNESS & BEAUTY</div>
        <div class="nav-title">DATENBANKVERWALTUNG</div>
        <?php foreach ($tabellen as $name): ?>
            <a class="nav-link <?= $tabelle === $name ? 'active' : '' ?>" href="?tabelle=<?= urlencode($name) ?>">
                <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $name))) ?>
            </a>
        <?php endforeach; ?>
        <div class="sidebar-footer">© 2026 SpaDay<br>Database Management</div>
    </aside>

    <!-- HAUPTBEREICH -->
    <main class="main">
        <div class="topbar">
            <div class="topbar-label">SpaDay / Administration</div>
            <div class="admin">● Administrator</div>
        </div>

        <h1>Datenbankverwaltung</h1>
        <p class="intro">Verwalte deine SpaDay-Daten an einem Ort. Du kannst Tabellen anlegen, Datensätze abrufen, erstellen, bearbeiten und löschen.</p>

        <?php if ($meldung): ?><div class="message"><?= htmlspecialchars($meldung) ?></div><?php endif; ?>
        <?php if ($fehler): ?><div class="error"><?= htmlspecialchars($fehler) ?></div><?php endif; ?>

        <!-- STATISTIK -->
        <section class="stats">
            <div class="stat-card">
                <div class="stat-label">Datenbanktabellen</div>
                <div class="stat-number"><?= count($tabellen) ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Ausgewählte Tabelle</div>
                <div class="stat-number" style="font-size:21px"><?= htmlspecialchars(ucfirst(str_replace('_', ' ', $tabelle))) ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Angezeigte Datensätze</div>
                <div class="stat-number"><?= $anzahl ?></div>
            </div>
        </section>

        <!-- NEUE TABELLE ERSTELLEN -->
        <section class="content-card">
            <details>
                <summary>+ Neue Tabelle erstellen</summary>
                <form method="POST" class="edit-form" style="margin-top:18px">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                    <input type="hidden" name="aktion" value="tabelle_erstellen">
                    <div class="field">
                        <label>Tabellenname</label>
                        <input type="text" name="neue_tabelle" placeholder="z.B. gutscheine" required>
                    </div>
                    <div class="field">
                        <label>Weitere Spalten (Name Typ, kommagetrennt)</label>
                        <input type="text" name="neue_spalten" placeholder="titel VARCHAR(100), preis DECIMAL(8,2), bild VARCHAR(255)">
                    </div>
                    <div class="edit-buttons">
                        <button type="submit">Tabelle erstellen</button>
                    </div>
                </form>
            </details>
        </section>

        <!-- DATENSATZ ERSTELLEN ODER BEARBEITEN -->
        <section class="content-card">
            <div class="card-heading">
                <h2><?= $bearbeiten ? 'Datensatz bearbeiten' : 'Neuen Datensatz erstellen' ?></h2>
                <div class="count"><?= htmlspecialchars($tabelle) ?></div>
            </div>

            <form method="POST" enctype="multipart/form-data" class="edit-form">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                <input type="hidden" name="aktion" value="<?= $bearbeiten ? 'bearbeiten' : 'erstellen' ?>">

                <?php if ($bearbeiten): ?>
                    <?php foreach ($primaerSchluessel as $key): ?>
                        <input type="hidden" name="pk[<?= htmlspecialchars($key) ?>]" value="<?= htmlspecialchars((string)$bearbeiten[$key]) ?>">
                    <?php endforeach; ?>
                <?php endif; ?>

                <?php foreach ($spaltenInfo as $info):
                    $name = $info['Field'];
                    $istAuto = str_contains(strtolower((string)$info['Extra']), 'auto_increment');
                    $istPrimaer = in_array($name, $primaerSchluessel, true);
                    if (!$bearbeiten && $istAuto) continue;
                    $wert = $bearbeiten[$name] ?? '';
                ?>
                    <div class="field">
                        <label><?= htmlspecialchars($name) ?><?= $istPrimaer ? ' (Primärschlüssel)' : '' ?></label>
                        <?php if ($bearbeiten && $istPrimaer): ?>
                            <input type="text" class="readonly" value="<?= htmlspecialchars((string)$wert) ?>" disabled>
                        <?php elseif (preg_match('/text/', strtolower((string)$info['Type']))): ?>
                            <textarea name="werte[<?= htmlspecialchars($name) ?>]"><?= htmlspecialchars((string)$wert) ?></textarea>
                        <?php else: ?>
                            <input
                                type="<?= feldTyp($info['Type']) ?>"
                                name="werte[<?= htmlspecialchars($name) ?>]"
                                value="<?= htmlspecialchars((string)$wert) ?>"
                                <?= (!$istAuto && $info['Null'] === 'NO') ? 'required' : '' ?>
                                <?= feldTyp($info['Type']) === 'number' ? 'step="any"' : '' ?>>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>

                <div class="field">
                    <label>Bild hochladen (optional → uploads/)</label>
                    <input type="file" name="bild_upload" accept="image/jpeg,image/png,image/gif,image/webp">
                </div>

                <div class="edit-buttons">
                    <button type="submit"><?= $bearbeiten ? 'Änderungen speichern' : 'Datensatz erstellen' ?></button>
                    <?php if ($bearbeiten): ?>
                        <a class="btn btn-cancel" href="input.php?tabelle=<?= urlencode($tabelle) ?>">Abbrechen</a>
                    <?php endif; ?>
                </div>
            </form>
        </section>

        <!-- DATEN ANZEIGEN (GET, SUCHE & INNER JOIN) -->
        <section class="content-card">
            <div class="card-heading">
                <h2><?= htmlspecialchars(ucfirst(str_replace('_', ' ', $tabelle))) ?><?= $joinAktiv ? ' · Inner Join' : '' ?></h2>
                <div class="count"><?= $anzahl ?> Datensätze</div>
            </div>

            <form method="GET" class="filter-form">
                <select name="tabelle">
                    <?php foreach ($tabellen as $name): ?>
                        <option value="<?= htmlspecialchars($name) ?>" <?= $tabelle === $name ? 'selected' : '' ?>>
                            <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $name))) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <input type="text" name="suche" placeholder="Datensatz suchen ..." value="<?= htmlspecialchars($suche) ?>">

                <h2>
                    <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $tabelle))) ?>
                    · Automatische Verbindungen
                </h2>

                <button type="submit">Suchen</button>
                <a class="btn btn-cancel" href="?tabelle=<?= urlencode($tabelle) ?>">Zurücksetzen</a>
            </form>

            <div class="table-wrapper">
                <table>
                    <thead>
                        <tr>
                            <?php foreach ($spalten as $spalte): ?>
                                <th><?= htmlspecialchars($spaltenAnzeige[$spalte] ?? $spalte) ?></th>
                            <?php endforeach; ?>
                            <th>Aktionen</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($anzahl > 0): ?>
                            <?php foreach ($rows as $row): ?>
                                <tr>
                                    <?php foreach ($spalten as $spalte):
                                        $zellText = (string)($row[$spalte] ?? '');
                                    ?>
                                        <td>
                                            <?php if ($zellText !== '' && istBildSpalte($spalte, $zellText)): ?>
                                                <img class="bild-vorschau" src="<?= htmlspecialchars(bildPfad($zellText)) ?>" alt="<?= htmlspecialchars($spalte) ?>">
                                            <?php else: ?>
                                                <?= htmlspecialchars($zellText !== '' ? $zellText : 'NULL') ?>
                                            <?php endif; ?>
                                        </td>
                                    <?php endforeach; ?>


                                    <td>
                                        <div class="actions">
                                            <a class="btn btn-edit" href="<?= htmlspecialchars(bearbeitenLink($tabelle, $row, $primaerSchluessel)) ?>">Bearbeiten</a>
                                            <form method="POST" onsubmit="return confirm('Möchtest du diesen Datensatz wirklich löschen?');">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                                                <input type="hidden" name="aktion" value="loeschen">
                                                <?php foreach ($primaerSchluessel as $key): ?>
                                                    <input type="hidden" name="pk[<?= htmlspecialchars($key) ?>]" value="<?= htmlspecialchars((string)$row[$key]) ?>">
                                                <?php endforeach; ?>
                                                <button type="submit" class="btn-delete">Löschen</button>
                                            </form>
                                        </div>
                                    </td>

                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="<?= count($spalten) + ($joinAktiv ? 0 : 1) ?>" class="empty">
                                    Keine Datensätze gefunden.
                                </td>
                            </tr>
                        <?php endif; ?>
                        <script>
                            // Scrollposition beim Neuladen speichern
                            window.addEventListener('beforeunload', function() {
                                sessionStorage.setItem(
                                    'spaday_scroll',
                                    window.scrollY
                                );
                            });

                            // Scrollposition nach dem Laden wiederherstellen
                            window.addEventListener('load', function() {
                                const position = sessionStorage.getItem('spaday_scroll');

                                if (position !== null) {
                                    window.scrollTo(0, Number(position));
                                    sessionStorage.removeItem('spaday_scroll');
                                }
                            });
                        </script>
                    </tbody>
                </table>
            </div>
        </section>

        <div class="footer">SpaDay · Leonie Ringwald, Anja Wolf, Talitha Lötscher, Rahel Allemann</div>
    </main>
</body>

</html>
