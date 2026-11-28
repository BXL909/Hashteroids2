<?php

const DATA_DIR                   = __DIR__ . '/hashteroids-data'; // ideally outside your public web folder, if your host allows it
const MAX_ENTRIES                = 10;                            // size of the leaderboard
const MAX_SCORE                  = 2100000000000000;              // 21 million BTC in satoshis: nothing above this is believable
const MIN_SECONDS_BETWEEN_SUBMITS = 8;                            // per visitor (IP address)
const MAX_SUBMITS_PER_HOUR       = 12;                            // per visitor (IP address)

/* ---------- helpers ---------- */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function out($code, $arr) {
    http_response_code($code);
    echo json_encode($arr, JSON_UNESCAPED_UNICODE);
    exit;
}

function default_scores() {
    $a = [];
    for ($i = 0; $i < MAX_ENTRIES; $i++) {
        $a[] = ['name' => $i === 0 ? 'SATOSHI' : 'PILOT', 'score' => 0, 't' => 0];
    }
    return $a;
}

function ensure_dir() {
    if (!is_dir(DATA_DIR)) { @mkdir(DATA_DIR, 0755, true); }
    if (!is_dir(DATA_DIR) || !is_writable(DATA_DIR)) {
        out(500, ['ok' => false, 'error' => 'data folder is missing or not writable']);
    }
    // belt and braces: the data files are also PHP-wrapped, so they can never be read over the web
    $ht = DATA_DIR . '/.htaccess';
    if (!file_exists($ht)) {
        @file_put_contents($ht, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
    }
    $ix = DATA_DIR . '/index.html';
    if (!file_exists($ix)) { @file_put_contents($ix, ''); }
}

/** Read a data file (no locking needed for a quick read of a tiny file; uses a shared lock anyway). */
function store_read($name, $default) {
    $path = DATA_DIR . '/' . $name . '.php';
    if (!is_file($path)) { return $default; }
    $fh = @fopen($path, 'r');
    if (!$fh) { return $default; }
    flock($fh, LOCK_SH);
    $raw = stream_get_contents($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    return decode_store($raw, $default);
}

function decode_store($raw, $default) {
    if ($raw === false || $raw === '') { return $default; }
    $pos = strpos($raw, "\n");
    $json = $pos === false ? '' : substr($raw, $pos + 1);   // the first line is a PHP "exit" guard, not data
    $d = json_decode($json, true);
    return is_array($d) ? $d : $default;
}

/** Read-modify-write a data file while holding an exclusive lock, so simultaneous visitors can't clobber each other. */
function store_update($name, $default, $fn) {
    $path = DATA_DIR . '/' . $name . '.php';
    $fh = @fopen($path, 'c+');
    if (!$fh) { out(500, ['ok' => false, 'error' => 'cannot open ' . $name]); }
    flock($fh, LOCK_EX);
    $data = decode_store(stream_get_contents($fh), $default);
    $result = $fn($data);                                    // $fn changes $data by reference
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, "<?php exit; ?>\n" . json_encode($data, JSON_UNESCAPED_UNICODE));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    return $result;
}

function input() {
    $raw = file_get_contents('php://input', false, null, 0, 4096);
    $d = json_decode((string)$raw, true);
    return is_array($d) ? $d : $_POST;
}

function public_scores($list) {
    $o = [];
    foreach (array_slice($list, 0, MAX_ENTRIES) as $e) {
        $o[] = ['name' => (string)$e['name'], 'score' => (int)$e['score']];
    }
    return $o;
}

/* ---------- routing ---------- */
$action = isset($_GET['a']) ? (string)$_GET['a'] : '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
ensure_dir();

if ($action === 'scores' && $method === 'GET') {
    $list = store_read('scores', default_scores());
    out(200, ['ok' => true, 'scores' => public_scores($list)]);
}

if ($action === 'visit' && $method === 'POST') {
    $in  = input();
    $pid = isset($in['pid']) ? (int)$in['pid'] : 0;
    $res = store_update('counters', ['visitors' => 0, 'views' => 0], function (&$d) use ($pid) {
        $d['views'] = (int)($d['views'] ?? 0) + 1;                 // every page load counts as a view
        $v = (int)($d['visitors'] ?? 0);
        if ($pid < 1 || $pid > $v) { $v++; $d['visitors'] = $v; $pid = $v; }  // brand-new visitor gets the next number
        return ['pid' => $pid, 'visitors' => $v, 'views' => $d['views']];
    });
    out(200, ['ok' => true] + $res);
}

if ($action === 'submit' && $method === 'POST') {
    $in = input();

    $name = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', (string)($in['name'] ?? '')));
    $name = substr($name, 0, 8);
    if ($name === '') { $name = 'PILOT'; }

    $raw = $in['score'] ?? null;
    if (!is_numeric($raw)) { out(400, ['ok' => false, 'error' => 'bad score']); }
    $score = (int)floor((float)$raw);
    if ($score < 1 || $score > MAX_SCORE) { out(400, ['ok' => false, 'error' => 'score out of range']); }

    // simple per-visitor rate limit (the IP address is only stored as a salted hash)
    $ip   = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $now  = time();
    $verdict = store_update('ratelimit', ['salt' => '', 'hits' => []], function (&$d) use ($ip, $now) {
        if (empty($d['salt'])) { $d['salt'] = bin2hex(random_bytes(8)); }
        $key = substr(hash('sha256', $ip . '|' . $d['salt']), 0, 16);
        foreach ($d['hits'] as $k => $times) {                       // forget anything older than an hour
            $d['hits'][$k] = array_values(array_filter($times, function ($t) use ($now) { return $t > $now - 3600; }));
            if (!$d['hits'][$k]) { unset($d['hits'][$k]); }
        }
        $mine = $d['hits'][$key] ?? [];
        if ($mine && $now - end($mine) < MIN_SECONDS_BETWEEN_SUBMITS) { return 'too fast'; }
        if (count($mine) >= MAX_SUBMITS_PER_HOUR) { return 'too many'; }
        $mine[] = $now;
        $d['hits'][$key] = $mine;
        return 'ok';
    });
    if ($verdict !== 'ok') { out(429, ['ok' => false, 'error' => $verdict]); }

    $res = store_update('scores', default_scores(), function (&$list) use ($name, $score, $now) {
        $list[] = ['name' => $name, 'score' => $score, 't' => $now];
        usort($list, function ($a, $b) {
            if ($a['score'] !== $b['score']) { return $b['score'] <=> $a['score']; }   // higher first
            return ($a['t'] ?? 0) <=> ($b['t'] ?? 0);                                     // earlier wins a tie
        });
        $list = array_slice($list, 0, MAX_ENTRIES);
        $rank = null;
        foreach ($list as $i => $e) {
            if ($e['name'] === $name && $e['score'] === $score && ($e['t'] ?? 0) === $now) { $rank = $i + 1; break; }
        }
        return ['rank' => $rank, 'scores' => public_scores($list)];
    });
    out(200, ['ok' => true] + $res);
}

out(404, ['ok' => false, 'error' => 'unknown request']);
