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

// Erlaubte Jahreszeiten für neue Produkte.
$saisonOptionen = ['Frühling', 'Sommer', 'Herbst', 'Winter', 'Weihnachten'];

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

function bearbeitenLink(string $tabelle, array $row, array $primaerSchluessel): string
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

function feldTyp(string $type): string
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
    if ($_FILES[$feld]['size'] > 5 * 1024 * 1024) {
        throw new Exception('Das Bild darf höchstens 5 MB gross sein.');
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
    $name = uniqid('produkt_', true) . '.' . $erlaubt[$mime];
    if (!move_uploaded_file($_FILES[$feld]['tmp_name'], $ordner . '/' . $name)) {
        throw new Exception('Bild konnte nicht gespeichert werden.');
    }
    return 'uploads/' . $name;
}

// Variablen vor dem try-Block initialisieren, damit sie auch bei einem Fehler definiert sind.
$spaltenInfo = [];
$primaerSchluessel = [];
$dropdownOptionen = [];
$bearbeiten = null;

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

    // Fremdschlüssel ermitteln: In Formularen werden dafür Dropdowns angezeigt.
    $fkStmt = $pdo->prepare("
        SELECT COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
        FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tabelle
          AND REFERENCED_TABLE_NAME IS NOT NULL
    ");
    $fkStmt->execute([':tabelle' => $tabelle]);
    $fremdschluessel = $fkStmt->fetchAll(PDO::FETCH_ASSOC);
    $dropdownOptionen = [];
    foreach ($fremdschluessel as $fk) {
        $ziel = $fk['REFERENCED_TABLE_NAME'];
        $zielSpalte = $fk['REFERENCED_COLUMN_NAME'];
        $zielInfo = $pdo->query("SHOW COLUMNS FROM `$ziel`")->fetchAll(PDO::FETCH_ASSOC);
        $zielSpalten = array_column($zielInfo, 'Field');
        $anzeigeAusdruck = '`' . ($zielSpalten[1] ?? $zielSpalte) . '`';
        if ($ziel === 'kunden' && in_array('vorname', $zielSpalten, true) && in_array('nachname', $zielSpalten, true)) {
            $anzeigeAusdruck = "CONCAT(vorname, ' ', nachname)";
        } else {
            foreach (['produktname', 'bezeichnung', 'nachname', 'datum', 'strasse'] as $bevorzugt) {
                if (in_array($bevorzugt, $zielSpalten, true)) {
                    $anzeigeAusdruck = '`' . $bevorzugt . '`';
                    break;
                }
            }
        }
        $optionStmt = $pdo->query("SELECT `$zielSpalte` AS id, $anzeigeAusdruck AS text FROM `$ziel` ORDER BY `$zielSpalte`");
        $dropdownOptionen[$fk['COLUMN_NAME']] = $optionStmt->fetchAll(PDO::FETCH_ASSOC);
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
            if ($tabelle === 'produkt' && !in_array($werte['saison'] ?? '', $saisonOptionen, true)) {
                throw new Exception('Bitte wähle eine gültige Jahreszeit aus.');
            }

            $hochgeladen = ($tabelle === 'produkt') ? bildUploadSpeichern() : null;
            $insertSpalten = [];
            $platzhalter = [];
            $params = [];

            foreach ($spaltenInfo as $info) {
                $spalte = $info['Field'];
                if (str_contains(strtolower((string)$info['Extra']), 'auto_increment')) {
                    continue;
                }
                $wert = $werte[$spalte] ?? null;
                // Bei Produkten kommt der Bildpfad ausschliesslich aus dem Upload-Feld.
                if ($tabelle === 'produkt' && $spalte === 'bild') {
                    $wert = $hochgeladen;
                } elseif ($hochgeladen && istBildSpalte($spalte, (string)$wert)) {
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
            if ($tabelle === 'produkt' && !in_array($werte['saison'] ?? '', $saisonOptionen, true)) {
                throw new Exception('Bitte wähle eine gültige Jahreszeit aus.');
            }

            $hochgeladen = ($tabelle === 'produkt') ? bildUploadSpeichern() : null;
            $aenderungen = [];
            $updateParameter = [];

            foreach ($spaltenInfo as $info) {
                $spalte = $info['Field'];
                if (in_array($spalte, $primaerSchluessel, true)) {
                    continue;
                }
                // Das Produktbild wird nicht manuell bearbeitet. Ohne neuen Upload bleibt es unverändert.
                if ($tabelle === 'produkt' && $spalte === 'bild') {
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

            if ($tabelle === 'produkt' && $hochgeladen !== null) {
                $aenderungen[] = "`bild` = :neues_bild";
                $updateParameter[':neues_bild'] = $hochgeladen;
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
        $editSpalten = implode(', ', array_map(fn($feld) => "`$feld`", $spalten));
        $stmt = $pdo->prepare("SELECT $editSpalten FROM `$tabelle` WHERE $where");
        $stmt->execute($editParams);
        $bearbeiten = $stmt->fetch();
        if (!$bearbeiten) {
            throw new Exception('Datensatz wurde nicht gefunden.');
        }
    }

    // Nur die wichtigsten Spalten anzeigen. Die Datenbankstruktur bleibt unverändert.
    $anzeigen = [
        'kunden' => [
            't.kunden_id' => 'Kunden-ID',
            't.nachname' => 'Nachname',
            't.vorname' => 'Vorname',
            't.email' => 'E-Mail',
            't.telefonnummer' => 'Telefonnummer'
        ],
        'adresse' => [
            't.adresse_id' => 'Adress-ID',
            't.strasse' => 'Strasse',
            't.hausnummer' => 'Hausnummer',
            't.PLZ' => 'PLZ',
            't.ort' => 'Ort',
            "GROUP_CONCAT(DISTINCT CONCAT(ku.vorname, ' ', ku.nachname) SEPARATOR ', ')" => 'Kunde(n)'
        ],
        'bestellung' => [
            't.bestellung_id' => 'Bestellungs-ID',
            't.datum' => 'Datum',
            't.gesamtbetrag' => 'Gesamtbetrag',
            't.Zahlung' => 'Zahlungsart',
            'ku.nachname' => 'Kundenname',
            'ku.vorname' => 'Kundenvorname',
            'sp.datum' => 'Spaday-Datum',
            'sp.Preis' => 'Spaday-Preis'
        ],
        'bestellposition' => [
            't.bestell_id' => 'Bestellungs-ID',
            'pr.produktname' => 'Produktname',
            't.menge' => 'Menge',
            't.einzelpreis' => 'Einzelpreis'
        ],
        'produkt' => [
            't.produkt_id' => 'Produkt-ID',
            't.produktname' => 'Produktname',
            't.preis' => 'Preis',
            't.saison' => 'Saison',
            'pa.bezeichnung' => 'Produktart',
            't.bild' => 'Bild'
        ],
        'produktart' => [
            't.produktart_id' => 'Produktart-ID',
            't.bezeichnung' => 'Bezeichnung',
            't.beschreibung' => 'Beschreibung'
        ],
        'spaday' => ['t.spaday_id' => 'Spaday-ID', 't.datum' => 'Datum', 't.Preis' => 'Preis'],
        'warenkorb' => [
            't.warenkorb_id' => 'Warenkorb-ID',
            't.datum' => 'Datum',
            't.uhrzeit' => 'Uhrzeit',
            'ku.nachname' => 'Kundenname',
            'ku.vorname' => 'Vorname'
        ],
        'warenkorb_produkt' => [
            't.warenkorb_id' => 'Warenkorb-ID',
            'pr.produktname' => 'Produktname',
            't.menge' => 'Menge'
        ],
        'kunden_adresse' => [
            't.kunden_id' => 'Kunden-ID',
            'ku.vorname' => 'Vorname',
            'ku.nachname' => 'Nachname',
            't.adresse_id' => 'Adress-ID',
            'ad.strasse' => 'Strasse',
            'ad.ort' => 'Ort'
        ]
    ];

    $joins = [
        'kunden' => '',
        'adresse' => 'LEFT JOIN kunden_adresse ka ON t.adresse_id = ka.adresse_id LEFT JOIN kunden ku ON ka.kunden_id = ku.kunden_id',
        'bestellung' => 'LEFT JOIN kunden ku ON t.kunden_id = ku.kunden_id LEFT JOIN spaday sp ON ku.spaday_id = sp.spaday_id',
        'bestellposition' => 'LEFT JOIN produkt pr ON t.produkt_id = pr.produkt_id',
        'produkt' => 'LEFT JOIN produktart pa ON t.produktart_id = pa.produktart_id',
        'warenkorb' => 'LEFT JOIN kunden ku ON t.kunden_id = ku.kunden_id',
        'warenkorb_produkt' => 'LEFT JOIN produkt pr ON t.produkt_id = pr.produkt_id',
        'kunden_adresse' => 'LEFT JOIN kunden ku ON t.kunden_id = ku.kunden_id LEFT JOIN adresse ad ON t.adresse_id = ad.adresse_id'
    ];

    $auswahl = $anzeigen[$tabelle] ?? [];
    // Bei selbst angelegten Tabellen werden deren vorhandene Spalten einzeln aufgelistet.
    if (!$auswahl) {
        foreach ($spaltenInfo as $info) {
            $feld = $info['Field'];
            $auswahl["t.`$feld`"] = $feld;
        }
    }
    $selectTeile = [];
    $spaltenAnzeige = [];
    $index = 0;
    foreach ($auswahl as $ausdruck => $titel) {
        $alias = 'anzeige_' . $index++;
        $selectTeile[] = "$ausdruck AS `$alias`";
        $spaltenAnzeige[$alias] = $titel;
    }
    foreach ($primaerSchluessel as $pkIndex => $key) {
        $selectTeile[] = "t.`$key` AS `__pk_$pkIndex`";
    }
    $group = $tabelle === 'adresse' ? ' GROUP BY t.adresse_id' : '';
    $sql = 'SELECT ' . implode(', ', $selectTeile) . " FROM `$tabelle` t " . ($joins[$tabelle] ?? '') . $group;
    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $spalten = array_keys($spaltenAnzeige);
    foreach ($rows as &$row) {
        foreach ($primaerSchluessel as $pkIndex => $key) {
            $row[$key] = $row['__pk_' . $pkIndex] ?? null;
            unset($row['__pk_' . $pkIndex]);
        }
    }
    unset($row);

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
    // SQLSTATE 23000: Verletzung einer Bedingung (Fremdschlüssel, UNIQUE, NOT NULL)
    if ($e instanceof PDOException && $e->getCode() === '23000') {
        $fehler = ($_POST['aktion'] ?? '') === 'loeschen'
            ? 'Dieser Datensatz kann nicht gelöscht werden, weil andere Datensätze darauf verweisen.'
            : 'Speichern nicht möglich: Ein Wert ist doppelt, fehlt oder verweist auf keinen Datensatz.';
    } else {
        $fehler = $e->getMessage();
    }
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
    <title>Scentax | Datenbankverwaltung</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="style.css">
</head>

<body>

    <!-- SEITENLEISTE -->
    <aside class="sidebar">
        <div class="logo">Scentax</div>
        <div class="logo-subtitle">WELLNESS & BEAUTY</div>
        <div class="nav-title">DATENBANKVERWALTUNG</div>
        <?php foreach ($tabellen as $name): ?>
            <a class="nav-link <?= $tabelle === $name ? 'active' : '' ?>" href="?tabelle=<?= urlencode($name) ?>">
                <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $name))) ?>
            </a>
        <?php endforeach; ?>
        <div class="sidebar-footer">© 2026 Scentax<br>Database Management</div>
    </aside>

    <!-- HAUPTBEREICH -->
    <main class="main">
        <div class="topbar">
            <div class="topbar-label">Scentax / Administration</div>
            <div class="admin">● Administrator</div>
        </div>

        <h1>Datenbankverwaltung</h1>
        <p class="intro">Verwalte deine Scentax-Daten an einem Ort. Du kannst Tabellen anlegen, Datensätze abrufen, erstellen, bearbeiten und löschen.</p>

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
                        <label for="neue_tabelle">Tabellenname</label>
                        <input type="text" id="neue_tabelle" name="neue_tabelle" placeholder="z.B. gutscheine" required>
                    </div>
                    <div class="field">
                        <label for="neue_spalten">Weitere Spalten (Name Typ, kommagetrennt)</label>
                        <input type="text" id="neue_spalten" name="neue_spalten" placeholder="titel VARCHAR(100), preis DECIMAL(8,2), bild VARCHAR(255)">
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
                    // Den Bildpfad bei Produkten nicht als Texteingabe anzeigen.
                    if ($tabelle === 'produkt' && $name === 'bild') continue;
                    $istAuto = str_contains(strtolower((string)$info['Extra']), 'auto_increment');
                    $istPrimaer = in_array($name, $primaerSchluessel, true);
                    if (!$bearbeiten && $istAuto) continue;
                    $wert = $bearbeiten[$name] ?? '';
                ?>
                    <div class="field">
                        <label for="feld_<?= htmlspecialchars($name) ?>"><?= htmlspecialchars($name) ?><?= $istPrimaer ? ' (Primärschlüssel)' : '' ?></label>
                        <?php if ($bearbeiten && $istPrimaer): ?>
                            <input type="text" id="feld_<?= htmlspecialchars($name) ?>" class="readonly" value="<?= htmlspecialchars((string)$wert) ?>" disabled>
                        <?php elseif ($tabelle === 'produkt' && $name === 'saison'): ?>
                            <select id="feld_saison" name="werte[saison]" required>
                                <?php if ($bearbeiten && !in_array((string)$wert, $saisonOptionen, true)): ?>
                                    <option value="<?= htmlspecialchars((string)$wert) ?>" selected><?= htmlspecialchars((string)$wert) ?> (bisheriger Wert)</option>
                                <?php endif; ?>
                                <?php foreach ($saisonOptionen as $saison): ?>
                                    <option value="<?= htmlspecialchars($saison) ?>" <?= (string)$wert === $saison ? 'selected' : '' ?>><?= htmlspecialchars($saison) ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php elseif (isset($dropdownOptionen[$name])): ?>
                            <select id="feld_<?= htmlspecialchars($name) ?>" name="werte[<?= htmlspecialchars($name) ?>]" <?= $info['Null'] === 'NO' ? 'required' : '' ?>>
                                <?php if ($info['Null'] === 'YES'): ?><option value="">– Keine Auswahl –</option><?php endif; ?>
                                <?php foreach ($dropdownOptionen[$name] as $option): ?>
                                    <option value="<?= htmlspecialchars((string)$option['id']) ?>" <?= (string)$wert === (string)$option['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars((string)$option['text']) ?> (ID <?= htmlspecialchars((string)$option['id']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        <?php elseif (preg_match('/text/', strtolower((string)$info['Type']))): ?>
                            <textarea id="feld_<?= htmlspecialchars($name) ?>" name="werte[<?= htmlspecialchars($name) ?>]"><?= htmlspecialchars((string)$wert) ?></textarea>
                        <?php else: ?>
                            <input
                                id="feld_<?= htmlspecialchars($name) ?>"
                                type="<?= feldTyp($info['Type']) ?>"
                                name="werte[<?= htmlspecialchars($name) ?>]"
                                value="<?= htmlspecialchars((string)$wert) ?>"
                                <?= (!$istAuto && $info['Null'] === 'NO') ? 'required' : '' ?>
                                <?= feldTyp($info['Type']) === 'number' ? 'step="any"' : '' ?>>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>

                <?php if ($tabelle === 'produkt'): ?>
                    <div class="field">
                        <label for="bild_upload">Neues Produktbild hochladen (optional)</label>
                        <input type="file" id="bild_upload" name="bild_upload" accept="image/jpeg,image/png,image/gif,image/webp">
                        <?php if ($bearbeiten && !empty($bearbeiten['bild'])): ?>
                            <img class="bild-vorschau" src="<?= htmlspecialchars(bildPfad((string)$bearbeiten['bild'])) ?>" alt="Aktuelles Produktbild">
                        <?php endif; ?>
                        <small>JPG, PNG, GIF oder WEBP bis 5 MB. Beim Bearbeiten bleibt das bisherige Bild erhalten, wenn kein neues ausgewählt wird.</small>
                    </div>
                <?php endif; ?>

                <div class="edit-buttons">
                    <button type="submit"><?= $bearbeiten ? 'Änderungen speichern' : 'Datensatz erstellen' ?></button>
                    <?php if ($bearbeiten): ?>
                        <a class="btn btn-cancel" href="input.php?tabelle=<?= urlencode($tabelle) ?>">Abbrechen</a>
                    <?php endif; ?>
                </div>
            </form>
        </section>

        <!-- DATEN ANZEIGEN (GET, SUCHE & LEFT JOIN) -->
        <section class="content-card">
            <div class="card-heading">
                <h2><?= htmlspecialchars(ucfirst(str_replace('_', ' ', $tabelle))) ?> · Automatische Verbindungen</h2>
                <div class="count"><?= $anzahl ?> Datensätze</div>
            </div>

            <form method="GET" class="filter-form">
                <select name="tabelle" aria-label="Tabelle auswählen">
                    <?php foreach ($tabellen as $name): ?>
                        <option value="<?= htmlspecialchars($name) ?>" <?= $tabelle === $name ? 'selected' : '' ?>>
                            <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $name))) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <input type="text" name="suche" aria-label="Datensatz suchen" placeholder="Datensatz suchen ..." value="<?= htmlspecialchars($suche) ?>">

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
                                                <?= htmlspecialchars($zellText !== '' ? $zellText : '–') ?>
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
                                <td colspan="<?= count($spalten) + 1 ?>" class="empty">
                                    Keine Datensätze gefunden.
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <div class="footer">Scentax · Leonie Ringwald, Anja Wolf, Talitha Lötscher, Rahel Allemann</div>
    </main>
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
</body>

</html>