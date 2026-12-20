<?php
/**
 * Registro dei consensi cookie: riceve la scelta dal modulo (POST JSON) e la salva.
 * Risponde 204 senza corpo. Non salva IP né user-agent. Riscrive il cookie tecnico della scelta
 * («consenso», stesso valore scritto dal modulo): Safari tronca a 7 giorni i cookie scritti da
 * JavaScript, non quelli del server, e il Garante chiede di non ripetere la domanda prima di 6 mesi.
 *
 * Configurazione (vedi consenso.config.example.php) cercata in quest'ordine:
 * variabile CONSENSO_CONFIG, questa cartella, cartella superiore; nomi consenso.config.php
 * o config-consenso.php. La cartella superiore può essere fuori da open_basedir: si prova
 * per ultima e in silenzio.
 *
 * Sicurezza: solo origini dichiarate (Origin obbligatorio: i browser lo inviano sempre
 * con fetch POST), validazione stretta di ogni campo, limite di richieste per ora con
 * un contatore che usa l'hash salato dell'indirizzo e si cancella da solo.
 * Conservazione: le righe oltre `conservazione_mesi` si cancellano da sole alla prima
 * richiesta di ogni giorno, così non serve un cron; pulizia.php resta per chi lo ha.
 */
declare(strict_types=1);

// Mai avvisi nella risposta: rivelerebbero percorsi del server e anticiperebbero gli header.
ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

// Senza tipo di ritorno «never» (PHP 8.1): l'endpoint gira anche su PHP 8.0.
function consenso_fine(int $codice)
{
    http_response_code($codice);
    exit;
}

function consenso_config(): ?array
{
    $cartelle = [__DIR__, dirname(__DIR__)];
    $percorsi = [];
    if (getenv('CONSENSO_CONFIG')) {
        $percorsi[] = getenv('CONSENSO_CONFIG');
    }
    foreach ($cartelle as $c) {
        $percorsi[] = $c . '/consenso.config.php';
        $percorsi[] = $c . '/config-consenso.php';
    }
    foreach ($percorsi as $p) {
        if (@is_file($p)) {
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
// La cartella sta accanto all'endpoint (non in /tmp, condivisa sugli hosting) e si protegge da sola.
$limite = (int) ($conf['limite_ora'] ?? 300);
$cartella = rtrim((string) ($conf['cartella_limiti'] ?? __DIR__), '/') . '/consenso_limiti';
$pronta = @is_dir($cartella) || @mkdir($cartella, 0700, true);
if ($pronta && !@is_file($cartella . '/.htaccess')) {
    @file_put_contents($cartella . '/.htaccess', "Require all denied\n");
}
// Dietro un proxy che non passa l'indirizzo reale in REMOTE_ADDR: nome dell'header da usare
// (es. 'HTTP_X_FORWARDED_FOR'). Si usa l'ULTIMO indirizzo, quello aggiunto dal proxy: i
// precedenti li sceglie il client e permetterebbero di aggirare il limite.
$indirizzo = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
if (!empty($conf['intestazione_ip']) && !empty($_SERVER[$conf['intestazione_ip']])) {
    $voci = explode(',', (string) $_SERVER[$conf['intestazione_ip']]);
    $indirizzo = trim((string) end($voci));
}
// IPv6: chi ha una rete /64 ha 2^64 indirizzi; si conta la rete, non il singolo indirizzo.
$bin = @inet_pton($indirizzo);
if (is_string($bin) && strlen($bin) === 16) {
    $indirizzo = bin2hex(substr($bin, 0, 8)) . '::/64';
}

/** Incrementa il contatore in modo atomico; vero se il limite è già raggiunto. */
function consenso_oltre(string $file, int $limite): bool
{
    $h = @fopen($file, 'c+');
    if ($h === false || !flock($h, LOCK_EX)) {
        return false;
    }
    $n = (int) stream_get_contents($h);
    $oltre = $n >= $limite;
    if (!$oltre) {
        ftruncate($h, 0);
        rewind($h);
        fwrite($h, (string) ($n + 1));
    }
    flock($h, LOCK_UN);
    fclose($h);
    return $oltre;
}

if ($pronta) {
    $ora = gmdate('YmdH');
    $chiave = hash_hmac('sha256', $indirizzo, (string) ($conf['sale'] ?? __FILE__));
    // Tetto per indirizzo e tetto complessivo: anche chi ruota gli indirizzi non riempie registro e disco.
    if (consenso_oltre($cartella . '/' . $ora . '_' . $chiave, $limite)
        || consenso_oltre($cartella . '/' . $ora . '_tutti', (int) ($conf['limite_globale_ora'] ?? 5000))) {
        consenso_fine(429);
    }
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

// Cookie della scelta dal server: solo se coerente con i campi appena validati.
$ck = $d['cookie'] ?? null;
if (is_array($ck) && is_string($ck['valore'] ?? null) && is_string($ck['nome'] ?? null)
    && preg_match('/^[A-Za-z0-9_-]{1,40}$/', $ck['nome'])
    && preg_match('/^2\.([0-9a-f]{32})\.([A-Za-z0-9_-]{1,40})\.([0-9a-z]{1,10})\.s([01])m([01])$/', $ck['valore'], $m)
    && $m[1] === $d['id'] && $m[2] === $d['versione']
    && $m[4] === (string) (int) $d['statistiche'] && $m[5] === (string) (int) $d['marketing']) {
    $istante = (int) base_convert($m[3], 36, 10);
    $residuo = 182 * 86400 - (time() - $istante);
    // Istante plausibile (fino a un giorno di scarto d'orologio) e scelta non scaduta.
    if ($istante <= time() + 86400 && $residuo > 0) {
        $dominio = (string) ($ck['dominio'] ?? '');
        $opzioni = [
            'expires' => time() + min($residuo, 182 * 86400),
            'path' => '/',
            'secure' => strncmp($origine, 'https://', 8) === 0,
            'httponly' => false, // il modulo lo legge
            'samesite' => 'Lax',
        ];
        if (preg_match('/^\.?[a-z0-9-]+(\.[a-z0-9-]+)+$/i', $dominio)) {
            $opzioni['domain'] = $dominio;
        }
        setcookie($ck['nome'], $ck['valore'], $opzioni);
    }
}

try {
    $pdo = new PDO($conf['dsn'], $conf['utente'] ?? null, $conf['password'] ?? null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 3,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $st = $pdo->prepare('INSERT INTO consensi_cookie (id_casuale, ts, sito, versione_config, versione_informativa, statistiche, marketing, azione)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $st->execute([$d['id'], gmdate('Y-m-d H:i:s'), $d['sito'], $d['versione'], $d['informativa'], (int) $d['statistiche'], (int) $d['marketing'], $d['azione']]);
    // Pulizia una volta al giorno (segnaposto nella cartella del limite); senza cartella, a caso.
    $segno = $cartella . '/.pulizia';
    $tocca = $pronta ? (int) @filemtime($segno) < time() - 86400 : random_int(1, 200) === 1;
    if ($tocca) {
        if ($pronta) {
            @touch($segno);
        }
        $mesi = max(1, (int) ($conf['conservazione_mesi'] ?? 24));
        $pdo->prepare('DELETE FROM consensi_cookie WHERE ts < ?')->execute([gmdate('Y-m-d H:i:s', strtotime("-$mesi months"))]);
    }
} catch (Throwable $e) {
    error_log('[consenso] ' . $e->getMessage());
    consenso_fine(500);
}
consenso_fine(204);
