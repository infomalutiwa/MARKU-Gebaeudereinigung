<?php
// Kontaktformular: nimmt die Anfrage per POST entgegen und verschickt sie als E-Mail.
// Läuft auf dem ALL-INKL-Webspace (PHP mail()). Antwort als JSON (fetch aus main.js),
// ohne JavaScript als Weiterleitung zurück zur Seite (#gesendet bzw. #fehler).

const EMPFAENGER = 'marku.services@gmail.com';
// Absender auf der eigenen Domain (wichtig gegen Spam-Einstufung). Ein Postfach dafür
// ist nicht nötig – Antworten gehen per Reply-To direkt an den Kunden.
const ABSENDER   = 'noreply@marku-gebaeudeservice.de';
const MIN_SEKUNDEN = 3; // schneller ausgefüllte Formulare stammen fast immer von Bots
const MAX_PRO_STUNDE = 5; // Anfragen je IP-Adresse
const SPERR_ORDNER = __DIR__ . '/_ratelimit'; // per .htaccess gesperrt, vom Deploy nicht angefasst

date_default_timezone_set('Europe/Berlin');
mb_internal_encoding('UTF-8');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$json = stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false;

function antwort(int $status, bool $ok, string $text): void {
    global $json;
    if (!$json) { // normales Formular ohne JavaScript
        header('Location: /' . ($ok ? '#gesendet' : '#fehler'), true, 303);
        exit;
    }
    http_response_code($status);
    echo json_encode(['ok' => $ok, 'message' => $text], JSON_UNESCAPED_UNICODE);
    exit;
}

function feld(string $name, int $max): string {
    $v = isset($_POST[$name]) && is_string($_POST[$name]) ? trim($_POST[$name]) : '';
    return mb_substr($v, 0, $max);
}

// Für Kopfzeilen: Zeilenumbrüche entfernen (verhindert Header-Injection)
function einzeilig(string $v): string {
    return trim(preg_replace('/[\r\n\t]+/', ' ', $v));
}

// Pro IP höchstens MAX_PRO_STUNDE Anfragen. Gespeichert wird nur ein Hash der IP,
// Einträge älter als eine Stunde werden gelöscht. Ist der Ordner nicht beschreibbar, wird nicht gebremst.
function zu_oft(): bool {
    if (!is_dir(SPERR_ORDNER) && !@mkdir(SPERR_ORDNER, 0700)) return false;
    $jetzt = time();
    foreach (glob(SPERR_ORDNER . '/*.txt') ?: [] as $f) {
        if (@filemtime($f) < $jetzt - 3600) @unlink($f);
    }
    $datei = SPERR_ORDNER . '/' . hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . __FILE__) . '.txt';
    $zeiten = is_file($datei) ? array_filter(explode("\n", (string) @file_get_contents($datei)), fn($t) => (int) $t > $jetzt - 3600) : [];
    if (count($zeiten) >= MAX_PRO_STUNDE) return true;
    $zeiten[] = $jetzt;
    @file_put_contents($datei, implode("\n", $zeiten), LOCK_EX);
    return false;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    antwort(405, false, 'Nur POST erlaubt.');
}

// Fremde Websites dürfen das Formular nicht abschicken (fehlender Origin ist erlaubt).
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && preg_replace('#^https?://#', '', $origin) !== ($_SERVER['HTTP_HOST'] ?? '')) {
    antwort(403, false, 'Anfrage nicht erlaubt.');
}

// Spam-Schutz: verstecktes Feld muss leer bleiben, Formular darf nicht zu schnell abgeschickt werden.
// "elapsed" misst main.js im Browser (Millisekunden seit dem Laden); fehlt es, gilt die Anfrage als Spam.
// Bots bekommen eine Erfolgsmeldung, damit sie es nicht weiter versuchen. Ohne JavaScript gibt es
// kein "elapsed" – diese Besucher sehen #fehler mit Telefon/WhatsApp statt einer falschen Erfolgsmeldung.
$dauer = feld('elapsed', 20);
if (feld('website', 200) !== '' || !ctype_digit($dauer) || (int) $dauer < MIN_SEKUNDEN * 1000) {
    antwort(200, $json, 'Vielen Dank!');
}

$name    = einzeilig(feld('name', 100));
$telefon = einzeilig(feld('phone', 50));
$email   = einzeilig(feld('email', 150));
$ort     = einzeilig(feld('place', 150));
$leistung = einzeilig(feld('service', 100));
$nachricht = str_replace("\r\n", "\n", feld('message', 5000));
$zustimmung = feld('consent', 10);

if ($name === '' || $nachricht === '') {
    antwort(422, false, 'Bitte geben Sie Ihren Namen und eine Nachricht ein.');
}
if ($zustimmung === '') {
    antwort(422, false, 'Bitte stimmen Sie der Verarbeitung Ihrer Angaben zu.');
}
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    antwort(422, false, 'Bitte prüfen Sie Ihre E-Mail-Adresse.');
}
if ($email === '' && $telefon === '') {
    antwort(422, false, 'Bitte geben Sie eine Telefonnummer oder E-Mail-Adresse an, damit wir Sie erreichen können.');
}

$zeilen = ['Neue Anfrage über die Website marku-gebaeudeservice.de', '', 'Name: ' . $name];
if ($telefon !== '')  $zeilen[] = 'Telefon: ' . $telefon;
if ($email !== '')    $zeilen[] = 'E-Mail: ' . $email;
if ($ort !== '')      $zeilen[] = 'Ort/Objekt: ' . $ort;
if ($leistung !== '') $zeilen[] = 'Leistung: ' . $leistung;
$zeilen[] = '';
$zeilen[] = 'Nachricht:';
$zeilen[] = $nachricht;
$zeilen[] = '';
$zeilen[] = '—';
$zeilen[] = 'Gesendet am ' . date('d.m.Y \u\m H:i') . ' Uhr';
if ($email !== '') $zeilen[] = 'Auf diese E-Mail antworten, um direkt dem Kunden zu schreiben.';
// Zeilen unter 998 Byte halten (SMTP-Grenze), umbrochen wird nur an Leerzeichen
$text = wordwrap(implode("\n", $zeilen), 900, "\n");

$betreff = 'Anfrage' . ($leistung !== '' ? ': ' . $leistung : '') . ' – ' . $name;

$kopf = [
    'From: ' . mb_encode_mimeheader('MARKU Website', 'UTF-8') . ' <' . ABSENDER . '>',
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: 8bit',
];
if ($email !== '') {
    $kopf[] = 'Reply-To: ' . $email; // nur die Adresse: ein Komma im Namen würde sie sonst zerlegen
}

if (zu_oft()) {
    antwort(429, false, 'Zu viele Anfragen. Bitte rufen Sie uns direkt an: +49 1525 5682011.');
}

$gesendet = mail(
    EMPFAENGER,
    mb_encode_mimeheader($betreff, 'UTF-8'),
    $text,
    implode("\r\n", $kopf),
    '-f' . ABSENDER
);

if (!$gesendet) {
    antwort(500, false, 'Die Nachricht konnte gerade nicht gesendet werden.');
}
antwort(200, true, 'Vielen Dank! Ihre Anfrage ist bei uns angekommen. Wir melden uns schnellstmöglich bei Ihnen.');
