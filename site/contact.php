<?php
header('Content-Type: application/json');

// Pfade und Grenzen stehen gleich lautend in app/inhalte/anfrage.ts.
const MAX_DATEIEN = 5;
const MAX_BYTES   = 10 * 1024 * 1024;
const DATEITYPEN  = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
const ARTEN       = ['beratung', 'vermittlung', 'ansicht', 'grundriss', 'rundgang', 'aufnahme', 'paket'];

function abbruch($status, $fehler, $felder = []) {
    http_response_code($status);
    echo json_encode(['error' => $fehler] + ($felder ? ['fields' => $felder] : []));
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') abbruch(405, 'Method not allowed');

// Überschreitet die Anfrage post_max_size, sind $_POST und $_FILES leer.
if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > MAX_BYTES) abbruch(413, 'Dateien zu groß', ['dateien']);

$data = json_decode($_POST['daten'] ?? file_get_contents('php://input'), true);
if (!is_array($data)) abbruch(400, 'Invalid data');

// Honeypot: Menschen sehen das Feld nicht. Ist es gefüllt, war es ein Bot —
// wir antworten wie bei Erfolg, damit der Bot nichts lernt, senden aber nichts.
if (!empty($data['website'])) {
    echo json_encode(['ok' => true]);
    exit;
}

function roh($data, $key, $max = 200) {
    $wert = $data[$key] ?? '';
    return is_scalar($wert) ? mb_substr(trim((string)$wert), 0, $max) : '';
}
function html($wert) {
    return htmlspecialchars($wert, ENT_QUOTES, 'UTF-8');
}
function feld($data, $key, $max = 200) {
    return html(roh($data, $key, $max));
}

$artId    = roh($data, 'artId', 20);
$artRoh   = roh($data, 'art');
$auswahl  = html(implode(', ', array_slice(array_filter((array)($data['auswahl'] ?? []), 'is_string'), 0, 30)));
$objekt   = feld($data, 'objekt');
$zeit     = feld($data, 'zeit');
$plz      = feld($data, 'plz', 10);
$ort      = feld($data, 'ort');
$rolle    = feld($data, 'rolle');
$budget   = feld($data, 'budget');
$beschr   = nl2br(feld($data, 'beschr', 4000));
$name     = feld($data, 'name');
$firma    = feld($data, 'firma');
$telefon  = feld($data, 'telefon', 40);
$email    = roh($data, 'email');
$einwWeitergabe = !empty($data['einwWeitergabe']);
$einwTelefon    = !empty($data['einwTelefon']);

$fehler = [];
if (!in_array($artId, ARTEN, true) || $artRoh === '') $fehler[] = 'art';
if ($plz !== '' && !preg_match('/^\d{4,5}$/D', $plz)) $fehler[] = 'plz';
if (mb_strlen($ort) < 2)                              $fehler[] = 'ort';
if (mb_strlen($name) < 2)                             $fehler[] = 'name';
if (!filter_var($email, FILTER_VALIDATE_EMAIL))       $fehler[] = 'email';
// Nur bei einer Vermittlung gehen die Angaben an einen Fachbetrieb.
if ($artId === 'vermittlung' && !$einwWeitergabe)     $fehler[] = 'einwWeitergabe';

// Unterlagen: Anzahl, Gesamtgröße, Endung und tatsächlicher Inhalt müssen passen.
$anhaenge = [];
$summe = 0;
$namen = $_FILES['dateien']['name'] ?? [];
foreach (is_array($namen) ? $namen : [] as $i => $dateiname) {
    $status = $_FILES['dateien']['error'][$i];
    if ($status === UPLOAD_ERR_NO_FILE) continue;
    $pfad   = $_FILES['dateien']['tmp_name'][$i];
    $endung = strtolower(pathinfo($dateiname, PATHINFO_EXTENSION));
    $typ    = DATEITYPEN[$endung] ?? '';
    if ($status !== UPLOAD_ERR_OK || $typ === '' || !is_uploaded_file($pfad) || (new finfo(FILEINFO_MIME_TYPE))->file($pfad) !== $typ) {
        $fehler[] = 'dateien';
        break;
    }
    $summe += filesize($pfad);
    // Nur unbedenkliche Zeichen: der Name steht in einer Kopfzeile der E-Mail.
    $stamm = strtr(pathinfo($dateiname, PATHINFO_FILENAME), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss']);
    $stamm = trim(substr(preg_replace('/[^A-Za-z0-9_-]+/', '-', $stamm), 0, 60), '-');
    $anhaenge[] = ['name' => ($stamm === '' ? 'datei-' . ($i + 1) : $stamm) . ".$endung", 'typ' => $typ, 'pfad' => $pfad];
}
if (count($anhaenge) > MAX_DATEIEN || $summe > MAX_BYTES) $fehler[] = 'dateien';

if ($fehler) abbruch(400, 'Invalid fields', array_values(array_unique($fehler)));

$art   = html($artRoh);
$email = html($email);

date_default_timezone_set('Europe/Berlin');
$zeitpunkt = date('d.m.Y H:i:s');
$ip        = $_SERVER['REMOTE_ADDR'] ?? '';
// Nachweis der Einwilligung: Zeitpunkt und IP gehören zur Anfrage.
$einwWeitergabeText = $einwWeitergabe ? "Ja ($zeitpunkt)" : 'Nein';
$einwTelefonText    = $einwTelefon ? "Ja ($zeitpunkt)" : 'Nein';

function zeile($label, $wert, $letzte = false) {
    $rand = $letzte ? '' : 'border-bottom:1px solid #e5e5e5;';
    $wert = $wert === '' ? '–' : $wert;
    return "<tr><td style='padding:8px 0;{$rand}width:40%;color:#666;font-size:14px'>$label</td><td style='padding:8px 0;{$rand}font-size:14px'>$wert</td></tr>";
}

$emailLink = "<a href='mailto:$email' style='color:#14365C'>$email</a>";
$telLink   = $telefon !== '' ? "<a href='tel:" . preg_replace('/[^\d+]/', '', $telefon) . "' style='color:#14365C'>$telefon</a>" : '';

$tabelle = zeile('Anfrage', $art)
    . zeile('Auswahl', $auswahl)
    . zeile('Objektart', $objekt)
    . zeile('Zeitrahmen', $zeit)
    . zeile('Projektort', trim("$plz $ort"))
    . zeile('Rolle', $rolle)
    . zeile('Budget', $budget)
    . zeile('Name', $name)
    . zeile('Firma', $firma)
    . zeile('Telefon', $telLink)
    . zeile('E-Mail', $emailLink)
    . zeile('Unterlagen', html(implode(', ', array_column($anhaenge, 'name'))))
    . zeile('Einwilligung Weitergabe', $einwWeitergabeText)
    . zeile('Einwilligung Telefon', $einwTelefonText)
    . zeile('IP-Adresse', htmlspecialchars($ip, ENT_QUOTES, 'UTF-8'), true);

$beschrBlock = $beschr === '' ? '' : "
    <div style='margin-top:24px;padding:16px;background:#fff;border-radius:6px;border:1px solid #e5e5e5'>
      <div style='font-size:12px;color:#666;margin-bottom:8px'>Projektbeschreibung</div>
      <div style='font-size:14px;line-height:1.6'>$beschr</div>
    </div>";

$to      = 'info@bodensee-baupartner.de';
$subject = '=?UTF-8?B?' . base64_encode("Neue Projektanfrage: $artRoh – " . roh($data, 'ort', 60)) . '?=';

$body = "
<!DOCTYPE html>
<html>
<body style='font-family:sans-serif;max-width:600px;margin:0 auto;color:#1a1a1a'>
  <div style='background:#14365C;padding:24px 32px;border-radius:8px 8px 0 0'>
    <span style='color:#fff;font-size:18px;font-weight:700'>Bodensee BauPartner</span>
  </div>
  <div style='padding:32px;background:#f9f9f9;border:1px solid #e5e5e5;border-top:none;border-radius:0 0 8px 8px'>
    <h2 style='margin:0 0 24px;color:#14365C'>Neue Projektanfrage</h2>
    <table style='width:100%;border-collapse:collapse'>$tabelle</table>$beschrBlock
    <div style='margin-top:24px;font-size:12px;color:#999'>
      Eingegangen am $zeitpunkt über das Anfrageformular auf bodensee-baupartner.de.
    </div>
  </div>
</body>
</html>
";

// Versand per SMTP über das Postfach info@: PHP mail() meldet auf Hostinger Erfolg,
// die Mails kommen aber nie an. Die Zugangsdaten liegen nicht im Repo, sondern in
// bbp-smtp.php auf dem Server, am besten einen Ordner über dem Web-Root:
//   <?php return ['host' => 'smtp.hostinger.com', 'port' => 465,
//                 'user' => 'info@bodensee-baupartner.de', 'pass' => '…'];
$smtp = null;
foreach ([dirname(__DIR__) . '/bbp-smtp.php', __DIR__ . '/bbp-smtp.php'] as $datei) {
    if (is_file($datei)) { $smtp = require $datei; break; }
}
if (!is_array($smtp)) {
    error_log('contact.php: bbp-smtp.php fehlt');
    http_response_code(500);
    echo json_encode(['error' => 'Mail konnte nicht gesendet werden.', 'grund' => 'config']);
    exit;
}

$grenze = 'bbp-' . bin2hex(random_bytes(12));
$nachricht = "Date: " . date('r') . "\r\n"
    . "Message-ID: <" . bin2hex(random_bytes(12)) . "@bodensee-baupartner.de>\r\n"
    . "From: Bodensee BauPartner <{$smtp['user']}>\r\n"
    . "To: <$to>\r\n"
    . "Reply-To: <" . roh($data, 'email') . ">\r\n"
    . "Subject: $subject\r\n"
    . "MIME-Version: 1.0\r\n"
    . "Content-Type: multipart/mixed; boundary=\"$grenze\"\r\n"
    . "\r\n"
    . "--$grenze\r\n"
    . "Content-Type: text/html; charset=UTF-8\r\n"
    . "Content-Transfer-Encoding: base64\r\n"
    . "\r\n"
    . chunk_split(base64_encode($body));
foreach ($anhaenge as $d) {
    $nachricht .= "--$grenze\r\n"
        . "Content-Type: {$d['typ']}; name=\"{$d['name']}\"\r\n"
        . "Content-Disposition: attachment; filename=\"{$d['name']}\"\r\n"
        . "Content-Transfer-Encoding: base64\r\n"
        . "\r\n"
        . chunk_split(base64_encode(file_get_contents($d['pfad'])));
}
$nachricht .= "--$grenze--";

// Gibt null bei Erfolg zurück, sonst die Antwort des Servers.
function smtp_senden($smtp, $an, $nachricht) {
    $fp = @stream_socket_client("ssl://{$smtp['host']}:{$smtp['port']}", $errno, $errstr, 15);
    if (!$fp) return "Verbindung: $errstr";
    stream_set_timeout($fp, 15);
    $schritt = function ($befehl, $erwartet) use ($fp) {
        if ($befehl !== null) {
            $rest = $befehl . "\r\n";
            // Große Anhänge nimmt der Socket nicht immer in einem Stück an.
            while ($rest !== '') {
                $n = fwrite($fp, $rest);
                if (!$n) throw new Exception('Schreibfehler');
                $rest = (string)substr($rest, $n);
            }
        }
        $antwort = '';
        while (($zeile = fgets($fp, 515)) !== false) {
            $antwort .= $zeile;
            if (!isset($zeile[3]) || $zeile[3] === ' ') break;
        }
        if ((int)substr($antwort, 0, 3) !== $erwartet) throw new Exception(trim($antwort));
    };
    try {
        $schritt(null, 220);
        $schritt('EHLO bodensee-baupartner.de', 250);
        $schritt('AUTH LOGIN', 334);
        $schritt(base64_encode($smtp['user']), 334);
        $schritt(base64_encode($smtp['pass']), 235);
        $schritt("MAIL FROM:<{$smtp['user']}>", 250);
        $schritt("RCPT TO:<$an>", 250);
        $schritt('DATA', 354);
        $schritt($nachricht . "\r\n.", 250);
        $schritt('QUIT', 221);
    } catch (Exception $e) {
        fclose($fp);
        return $e->getMessage();
    }
    fclose($fp);
    return null;
}

$smtpFehler = smtp_senden($smtp, $to, $nachricht);
if ($smtpFehler === null) {
    echo json_encode(['ok' => true]);
} else {
    error_log("contact.php SMTP: $smtpFehler");
    http_response_code(500);
    // Nur der Statuscode des Mailservers, damit sich Fehler von außen eingrenzen lassen.
    echo json_encode(['error' => 'Mail konnte nicht gesendet werden.', 'grund' => 'smtp ' . substr($smtpFehler, 0, 3)]);
}
