<?php
// Hardened simple stats tracker (no database).
// Provides minimal protections: rate limiting, file size cap, atomic writes, validation.
// NOTE: Scores can still be forged by anyone; for stronger integrity you'd need
// server-side authoritative game logic or signed sessions.

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

// --- Configuration -------------------------------------------------------
const MAX_SCORE          = 100000;      // Ceiling for any submitted score
const RATE_LIMIT_MS      = 1500;        // Minimum milliseconds between POSTs per IP
const MAX_FILE_BYTES     = 120000;      // Guard against uncontrolled file growth
const INCREMENT_PER_GAME = 1;           // Always increment by 1 per accepted POST
// Move stats file one level up if possible (less public); fallback to current dir.
$candidate = realpath(__DIR__ . '/../games');
$statsFile = ($candidate && is_writable($candidate))
    ? $candidate . DIRECTORY_SEPARATOR . 'stats.json'
    : __DIR__ . DIRECTORY_SEPARATOR . 'stats.json';

// --- Utility --------------------------------------------------------------
function base_stats(): array {
    return [ 'totalGames' => 0, 'highScore' => 0, 'highScoreAt' => null ];
}

function load_stats($file): array {
    if (!file_exists($file)) return base_stats();
    $raw = @file_get_contents($file);
    if ($raw === false || $raw === '') return base_stats();
    $data = json_decode($raw, true);
    if (!is_array($data)) return base_stats();
    // Normalize & prune unexpected fields
    $out = base_stats();
    foreach ($out as $k => $_) {
        if (isset($data[$k])) $out[$k] = $data[$k];
    }
    $out['totalGames'] = (int)$out['totalGames'];
    $out['highScore']  = (int)$out['highScore'];
    return $out;
}

function atomic_save_stats($file, array $stats): bool {
    $json = json_encode($stats, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) return false;
    if (strlen($json) > MAX_FILE_BYTES) return false; // refuse oversize
    $tmp = $file . '.tmp';
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) return false;
    return @rename($tmp, $file);
}

function rate_limited(): bool {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $safe = preg_replace('/[^0-9a-fA-F:.]/', '_', $ip);
    $marker = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ballz_rl_' . $safe;
    $nowMs = (int) floor(microtime(true) * 1000);
    $last = @file_get_contents($marker);
    if ($last !== false) {
        $delta = $nowMs - (int)$last;
        if ($delta < RATE_LIMIT_MS) {
            return true;
        }
    }
    @file_put_contents($marker, (string)$nowMs, LOCK_EX);
    return false;
}

function respond($code, $payload) {
    http_response_code($code);
    echo json_encode($payload);
    exit;
}

// Ensure initial stats file exists
if (!file_exists($statsFile)) {
    @atomic_save_stats($statsFile, base_stats());
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    $stats = load_stats($statsFile);
    respond(200, $stats);
}

if ($method === 'POST') {
    if (rate_limited()) {
        respond(429, ['error' => 'Rate limited']);
    }
    // Only accept JSON to simplify validation
    $ct = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
    if (strpos($ct, 'application/json') === false) {
        respond(415, ['error' => 'Content-Type must be application/json']);
    }
    $raw = file_get_contents('php://input');
    if ($raw === false || strlen($raw) > 1024) { // basic size cap
        respond(400, ['error' => 'Invalid payload']);
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        respond(400, ['error' => 'Bad JSON']);
    }
    if (!isset($data['score']) || !is_numeric($data['score'])) {
        respond(400, ['error' => 'Score missing or not numeric']);
    }
    $score = (int)$data['score'];
    if ($score < 0 || $score > MAX_SCORE) {
        respond(422, ['error' => 'Score out of range']);
    }
    $stats = load_stats($statsFile);
    $stats['totalGames'] += INCREMENT_PER_GAME;
    $newHigh = false;
    if ($score > $stats['highScore']) {
        $stats['highScore'] = $score;
        $stats['highScoreAt'] = gmdate('c');
        $newHigh = true;
    }
    if (!atomic_save_stats($statsFile, $stats)) {
        respond(500, ['error' => 'Persist failed']);
    }
    respond(200, $stats + ['newHigh' => $newHigh]);
}

header('Allow: GET, POST');
respond(405, ['error' => 'Method not allowed']);
