<?php
/**
 * Registro dei consensi cookie: riceve la scelta dal modulo (POST JSON) e la salva.
 * Risponde 204 senza corpo e senza cookie. Non salva IP né user-agent.
 *
 * Configurazione (vedi consenso.config.example.php) cercata in quest'ordine:
 * variabile CONSENSO_CONFIG, cartella superiore, questa cartella; nomi consenso.config.php
 * o config-consenso.php.
 *
 * Sicurezza: solo origini dichiarate (Origin obbligatorio: i browser lo inviano sempre
 * con fetch POST), validazione stretta di ogni campo, limite di richieste per ora con
 * un contatore che usa l'hash salato dell'indirizzo e si cancella da solo.
 * Conservazione: le righe oltre `conservazione_mesi` si cancellano da sole (in media
 * una richiesta ogni 200), così non serve un cron; pulizia.php resta per chi lo ha.
 */
declare(strict_types=1);

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function consenso_fine(int $codice): never
{
    http_response_code($codice);
    exit;
}

function consenso_config(): ?array
{
    $cartelle = [dirname(__DIR__), __DIR__];
    $percorsi = [];
    if (getenv('CONSENSO_CONFIG')) {
        $percorsi[] = getenv('CONSENSO_CONFIG');
    }
    foreach ($cartelle as $c) {
        $percorsi[] = $c . '/consenso.config.php';
        $percorsi[] = $c . '/config-consenso.php';
    }
    foreach ($percorsi as $p) {
        if (is_file($p)) {
            $conf = require $p;
            return is_array($conf) ? $conf : null;
        }
    }
    return null;
}

$conf = consenso_config();
if ($conf === null) {
    error_log('[consenso] configurazione mancante');
    consenso_fine(500);
}

// Origine: obbligatoria e tra quelle ammesse (schema, host e porta).
$origine = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origine === '' || !in_array($origine, (array) ($conf['origini'] ?? []), true)) {
    consenso_fine(403);
}
header('Access-Control-Allow-Origin: ' . $origine);
header('Vary: Origin');

$metodo = $_SERVER['REQUEST_METHOD'] ?? '';
if ($metodo === 'OPTIONS') {
    header('Access-Control-Allow-Methods: POST');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Max-Age: 86400');
    consenso_fine(204);
}
if ($metodo !== 'POST') {
    header('Allow: POST, OPTIONS');
    consenso_fine(405);
}

$grezzo = file_get_contents('php://input', false, null, 0, 2048);
$d = json_decode((string) $grezzo, true);
if (!is_array($d)) {
    consenso_fine(400);
}
$azioni = ['accetta', 'rifiuta', 'chiudi', 'personalizza', 'revoca'];
$valido = is_string($d['id'] ?? null) && preg_match('/^[0-9a-f]{32}$/', $d['id'])
    && is_string($d['sito'] ?? null) && in_array($d['sito'], (array) ($conf['siti'] ?? []), true)
    && is_string($d['versione'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,40}$/', $d['versione'])
    && is_string($d['informativa'] ?? null) && preg_match('/^[A-Za-z0-9._-]{1,40}$/', $d['informativa'])
    && is_bool($d['statistiche'] ?? null) && is_bool($d['marketing'] ?? null)
    && in_array($d['azione'] ?? null, $azioni, true);
if (!$valido) {
    consenso_fine(400);
}

// Limite anti-abuso senza salvare l'IP: contatore orario con hash salato, file vecchi cancellati.
$limite = (int) ($conf['limite_ora'] ?? 300);
$cartella = rtrim((string) ($conf['cartella_limiti'] ?? sys_get_temp_dir()), '/') . '/consenso_limiti';
if (is_dir($cartella) || @mkdir($cartella, 0700, true)) {
    $ora = gmdate('YmdH');
    $file = $cartella . '/' . $ora . '_' . hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? ''), (string) ($conf['sale'] ?? __FILE__));
    $n = (int) @file_get_contents($file);
    if ($n >= $limite) {
        consenso_fine(429);
    }
    @file_put_contents($file, (string) ($n + 1), LOCK_EX);
    if (random_int(1, 50) === 1) {
        foreach ((array) glob($cartella . '/*') as $f) {
            if (is_string($f) && strncmp(basename($f), $ora, 10) !== 0) {
                @unlink($f);
            }
        }
    }
} else {
    error_log('[consenso] cartella del limite non scrivibile: ' . $cartella);
}

try {
    $pdo = new PDO($conf['dsn'], $conf['utente'] ?? null, $conf['password'] ?? null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $st = $pdo->prepare('INSERT INTO consensi_cookie (id_casuale, ts, sito, versione_config, versione_informativa, statistiche, marketing, azione)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $st->execute([$d['id'], gmdate('Y-m-d H:i:s'), $d['sito'], $d['versione'], $d['informativa'], (int) $d['statistiche'], (int) $d['marketing'], $d['azione']]);
    if (random_int(1, 200) === 1) {
        $mesi = max(1, (int) ($conf['conservazione_mesi'] ?? 24));
        $pdo->prepare('DELETE FROM consensi_cookie WHERE ts < ?')->execute([gmdate('Y-m-d H:i:s', strtotime("-$mesi months"))]);
    }
} catch (Throwable $e) {
    error_log('[consenso] ' . $e->getMessage());
    consenso_fine(500);
}
consenso_fine(204);
