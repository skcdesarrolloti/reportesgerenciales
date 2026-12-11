<?php
declare(strict_types=1);

$macroLibOnly = defined('MACRO_CONTEXT_LIB_ONLY') && MACRO_CONTEXT_LIB_ONLY === true;
$macroDebug = !$macroLibOnly && (
    (isset($_GET['dbg']) && (string)$_GET['dbg'] === '1')
    || (isset($_GET['modo_tecnico']) && (string)$_GET['modo_tecnico'] === '1')
);
if (!$macroLibOnly) {
    if ($macroDebug) {
        ini_set('display_errors', '1');
        ini_set('display_startup_errors', '1');
        error_reporting(E_ALL);
    }
    set_exception_handler(static function (Throwable $e) use ($macroDebug): void {
        http_response_code(500);
        if ($macroDebug) {
            echo '<pre style="white-space:pre-wrap;font-family:Consolas,monospace">';
            echo 'MacroContexto Exception: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . "\n";
            echo 'Archivo: ' . htmlspecialchars($e->getFile(), ENT_QUOTES, 'UTF-8') . ':' . (int)$e->getLine() . "\n\n";
            echo htmlspecialchars($e->getTraceAsString(), ENT_QUOTES, 'UTF-8');
            echo '</pre>';
        } else {
            $msg = trim((string)$e->getMessage());
            echo 'Error interno del modulo macro.';
            if ($msg !== '') {
                echo ' Detalle: ' . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8');
            }
            echo ' (Tip: agrega &dbg=1 para traza completa).';
        }
        exit;
    });
    register_shutdown_function(static function () use ($macroDebug): void {
        $last = error_get_last();
        if (!is_array($last)) return;
        $type = (int)($last['type'] ?? 0);
        if (!in_array($type, [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) return;
        http_response_code(500);
        if ($macroDebug) {
            echo '<pre style="white-space:pre-wrap;font-family:Consolas,monospace">';
            echo 'MacroContexto Fatal: ' . htmlspecialchars((string)($last['message'] ?? ''), ENT_QUOTES, 'UTF-8') . "\n";
            echo 'Archivo: ' . htmlspecialchars((string)($last['file'] ?? ''), ENT_QUOTES, 'UTF-8') . ':' . (int)($last['line'] ?? 0);
            echo '</pre>';
        } else {
            echo 'Error fatal del modulo macro. Agrega &dbg=1 a la URL para ver diagnostico.';
        }
    });

    if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
    if (!headers_sent()) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');
    }
}
if ($macroLibOnly) {
    require_once __DIR__ . '/config.php';
} else {
    require __DIR__ . '/includes/db.php';
}

function h(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
}

function qv(string $k): string
{
    return trim((string)($_GET[$k] ?? ''));
}

function pv(string $k): string
{
    return trim((string)($_POST[$k] ?? ''));
}

function isEconomicAreaName(string $name): bool
{
    return preg_match('/econ/i', $name) === 1;
}

function resolveAreasSourceTables(): array
{
    $tables = [];
    $prefix = defined('DB_PREFIX') ? (string)DB_PREFIX : 'wp_';
    $tables[] = trim($prefix) . 'jet_cct_areas_presupuesto';
    if ($tables[0] !== 'wp_jet_cct_areas_presupuesto') {
        $tables[] = 'wp_jet_cct_areas_presupuesto';
    }
    $tables[] = 'areas';
    return array_values(array_unique($tables));
}

function fetchAreasCatalog(mysqli $db): array
{
    foreach (resolveAreasSourceTables() as $table) {
        if ($table === 'areas') {
            $sql = "SELECT id AS id, nombre AS nombre
                    FROM `areas`
                    WHERE COALESCE(TRIM(nombre), '') <> ''
                    ORDER BY nombre";
        } else {
            $safe = $db->real_escape_string($table);
            $sql = "SELECT _ID AS id, nombre_area AS nombre
                    FROM `{$safe}`
                    WHERE COALESCE(TRIM(nombre_area), '') <> ''
                    ORDER BY nombre_area";
        }
        try {
            $rs = $db->query($sql);
            if ($rs instanceof mysqli_result) {
                $rows = $rs->fetch_all(MYSQLI_ASSOC);
                $rs->close();
                if (count($rows) > 0) return $rows;
            }
        } catch (Throwable $e) {
            // Intenta siguiente fuente.
        }
    }
    return [];
}

$safeRawBoot = strtolower(trim((string)(pv('safe') !== '' ? pv('safe') : qv('safe'))));
$macroSafeExplicitOn = in_array($safeRawBoot, ['1', 'true', 'si'], true);
$macroSafeExplicitOff = in_array($safeRawBoot, ['0', 'false', 'no'], true);
$macroSafeMode = $macroSafeExplicitOn;

/**
 * Evita sincronizaciones concurrentes pesadas en hosting compartido (causan 503/timeout).
 * Retorna un handle bloqueado o null si ya hay otro proceso activo.
 */
function acquireRuntimeLock(string $name): mixed
{
    $safe = preg_replace('/[^a-z0-9_\-]+/i', '_', strtolower(trim($name))) ?? 'macro_lock';
    if ($safe === '') $safe = 'macro_lock';
    $tmpDir = (string)sys_get_temp_dir();
    if ($tmpDir === '') $tmpDir = __DIR__ . '/../tmp';
    if (!is_dir($tmpDir)) @mkdir($tmpDir, 0775, true);
    $file = rtrim($tmpDir, "\\/") . DIRECTORY_SEPARATOR . $safe . '.lock';
    $fh = @fopen($file, 'c+');
    if (!is_resource($fh)) return null;
    if (!@flock($fh, LOCK_EX | LOCK_NB)) {
        @fclose($fh);
        return null;
    }
    @ftruncate($fh, 0);
    @fwrite($fh, json_encode(['pid' => getmypid(), 'ts' => date('c')], JSON_UNESCAPED_UNICODE));
    @fflush($fh);
    return $fh;
}

function releaseRuntimeLock(mixed $lock): void
{
    if (!is_resource($lock)) return;
    @flock($lock, LOCK_UN);
    @fclose($lock);
}

function parseFloatLoose(string $value): ?float
{
    $value = trim($value);
    if ($value === '') return null;
    $value = str_replace(["\xc2\xa0", ' '], '', $value);

    $valueSci = preg_replace('/[^0-9,\.\-+eE]/', '', $value) ?? '';
    if ($valueSci !== '' && preg_match('/[eE]/', $valueSci) === 1) {
        $partsSci = preg_split('/[eE]/', $valueSci, 2);
        if (is_array($partsSci) && count($partsSci) === 2) {
            $mantissa = (string)$partsSci[0];
            $exponent = (string)$partsSci[1];

            $mantissaSign = '';
            if ($mantissa !== '' && ($mantissa[0] === '-' || $mantissa[0] === '+')) {
                $mantissaSign = $mantissa[0];
                $mantissa = substr($mantissa, 1);
            }
            $mantissa = str_replace(['+', '-'], '', $mantissa);
            $lastComma = strrpos($mantissa, ',');
            $lastDot = strrpos($mantissa, '.');
            if ($lastComma !== false && $lastDot !== false) {
                if ($lastComma > $lastDot) {
                    $mantissa = str_replace('.', '', $mantissa);
                    $mantissa = str_replace(',', '.', $mantissa);
                } else {
                    $mantissa = str_replace(',', '', $mantissa);
                }
            } elseif ($lastComma !== false) {
                $mantissa = str_replace('.', '', $mantissa);
                $mantissa = str_replace(',', '.', $mantissa);
            } else {
                $partsMantissa = explode('.', $mantissa);
                if (count($partsMantissa) > 2) {
                    $dec = array_pop($partsMantissa);
                    $mantissa = implode('', $partsMantissa) . '.' . $dec;
                }
            }
            $mantissa = $mantissaSign . $mantissa;
            $exponent = preg_replace('/[^0-9+\-]/', '', $exponent) ?? '';
            if (
                preg_match('/^[+\-]?\d+(?:\.\d+)?$/', $mantissa) === 1
                && preg_match('/^[+\-]?\d+$/', $exponent) === 1
            ) {
                $scientific = strtolower($mantissa . 'e' . $exponent);
                if (is_numeric($scientific)) return (float)$scientific;
            }
        }
    }

    $value = preg_replace('/[^0-9,\.\-]/', '', $value) ?? '';
    if ($value === '' || $value === '-' || $value === ',' || $value === '.') return null;
    $lastComma = strrpos($value, ',');
    $lastDot = strrpos($value, '.');
    if ($lastComma !== false && $lastDot !== false) {
        if ($lastComma > $lastDot) {
            $value = str_replace('.', '', $value);
            $value = str_replace(',', '.', $value);
        } else {
            $value = str_replace(',', '', $value);
        }
    } elseif ($lastComma !== false) {
        $value = str_replace('.', '', $value);
        $value = str_replace(',', '.', $value);
    } else {
        $parts = explode('.', $value);
        if (count($parts) > 2) {
            $dec = array_pop($parts);
            $value = implode('', $parts) . '.' . $dec;
        }
    }
    return is_numeric($value) ? (float)$value : null;
}

function jsonPathGet(mixed $data, string $path): mixed
{
    $path = trim($path);
    if ($path === '') return $data;
    $normalized = preg_replace('/\[(\d+)\]/', '.$1', $path) ?? $path;
    $tokens = array_values(array_filter(explode('.', $normalized), static fn(string $t): bool => $t !== ''));
    $cursor = $data;
    foreach ($tokens as $token) {
        if (is_array($cursor)) {
            if (array_key_exists($token, $cursor)) {
                $cursor = $cursor[$token];
                continue;
            }
            // Soporta rutas sin tildes/espacios exactos para claves externas (ej: "Numero" -> "NÃºmero").
            $tokenNorm = normalizeKey((string)$token);
            if ($tokenNorm !== '') {
                $tokenCompact = str_replace(' ', '', $tokenNorm);
                foreach ($cursor as $k => $v) {
                    if (!is_string($k)) continue;
                    $keyNorm = normalizeKey($k);
                    if ($keyNorm === $tokenNorm || str_replace(' ', '', $keyNorm) === $tokenCompact) {
                        $cursor = $v;
                        continue 2;
                    }
                }
            }
            if (ctype_digit($token)) {
                $idx = (int)$token;
                if (array_key_exists($idx, $cursor)) {
                    $cursor = $cursor[$idx];
                    continue;
                }
            }
        }
        return null;
    }
    return $cursor;
}

function remoteFetch(string $url): string
{
    $lastCode = 0;
    $lastErr = '';

    if (function_exists('curl_init')) {
        $curlOpts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_USERAGENT => 'SKC-MacroUpdater/1.0',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_ENCODING => '',
            CURLOPT_HTTPHEADER => [
                'Accept: text/csv,application/json,text/plain,*/*',
                'Connection: close',
            ],
        ];
        if (defined('CURLOPT_HTTP_VERSION') && defined('CURL_HTTP_VERSION_1_1')) {
            $curlOpts[CURLOPT_HTTP_VERSION] = CURL_HTTP_VERSION_1_1;
        }
        if (defined('CURLOPT_IPRESOLVE') && defined('CURL_IPRESOLVE_V4')) {
            $curlOpts[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
        }

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $ch = curl_init($url);
            if ($attempt > 1) {
                $curlOpts[CURLOPT_FRESH_CONNECT] = true;
                $curlOpts[CURLOPT_FORBID_REUSE] = true;
            }
            curl_setopt_array($ch, $curlOpts);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            if (is_string($body) && $code > 0 && $code < 400) {
                return $body;
            }
            $lastCode = $code;
            $lastErr = $err !== '' ? $err : ('HTTP ' . $code);
            if ($attempt < 2) usleep(180000);
        }
    }

    $httpHeader = "User-Agent: SKC-MacroUpdater/1.0\r\n"
        . "Accept: text/csv,application/json,text/plain,*/*\r\n"
        . "Connection: close\r\n";
    $ctx = stream_context_create([
        'http' => [
            'timeout' => 20,
            'header' => $httpHeader,
            'protocol_version' => 1.1,
            'ignore_errors' => true,
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);
    $body = @file_get_contents($url, false, $ctx);
    $streamCode = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', (string)$http_response_header[0], $m) === 1) {
        $streamCode = (int)$m[1];
    }
    if (is_string($body) && ($streamCode === 0 || $streamCode < 400)) {
        return $body;
    }
    if ($lastErr === '') {
        $lastErr = 'stream fallback fallo' . ($streamCode > 0 ? (' (HTTP ' . $streamCode . ')') : '');
        $lastCode = $streamCode;
    }
    throw new RuntimeException('No se pudo leer la URL (' . $lastCode . '): ' . $lastErr);
}

function remoteFetchLarge(string $url, int $timeout = 120): string
{
    $lastCode = 0;
    $lastErr = '';

    if (function_exists('curl_init')) {
        $curlOpts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 12,
            CURLOPT_TIMEOUT => max(20, $timeout),
            CURLOPT_USERAGENT => 'SKC-MacroUpdater/1.0',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_ENCODING => '',
            CURLOPT_HTTPHEADER => [
                'Accept: application/octet-stream,text/csv,application/json,text/plain,*/*',
                'Connection: close',
            ],
        ];
        if (defined('CURLOPT_HTTP_VERSION') && defined('CURL_HTTP_VERSION_1_1')) {
            $curlOpts[CURLOPT_HTTP_VERSION] = CURL_HTTP_VERSION_1_1;
        }
        if (defined('CURLOPT_IPRESOLVE') && defined('CURL_IPRESOLVE_V4')) {
            $curlOpts[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
        }

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $ch = curl_init($url);
            if ($attempt > 1) {
                $curlOpts[CURLOPT_FRESH_CONNECT] = true;
                $curlOpts[CURLOPT_FORBID_REUSE] = true;
            }
            curl_setopt_array($ch, $curlOpts);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            if (is_string($body) && $code > 0 && $code < 400) {
                return $body;
            }
            $lastCode = $code;
            $lastErr = $err !== '' ? $err : ('HTTP ' . $code);
            if ($attempt < 2) usleep(220000);
        }
    }

    $httpHeader = "User-Agent: SKC-MacroUpdater/1.0\r\n"
        . "Accept: application/octet-stream,text/csv,application/json,text/plain,*/*\r\n"
        . "Connection: close\r\n";
    $ctx = stream_context_create([
        'http' => [
            'timeout' => max(20, $timeout),
            'header' => $httpHeader,
            'protocol_version' => 1.1,
            'ignore_errors' => true,
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);
    $body = @file_get_contents($url, false, $ctx);
    $streamCode = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', (string)$http_response_header[0], $m) === 1) {
        $streamCode = (int)$m[1];
    }
    if (is_string($body) && ($streamCode === 0 || $streamCode < 400)) {
        return $body;
    }
    if ($lastErr === '') {
        $lastErr = 'stream fallback fallo' . ($streamCode > 0 ? (' (HTTP ' . $streamCode . ')') : '');
        $lastCode = $streamCode;
    }
    throw new RuntimeException('No se pudo descargar el archivo grande (' . $lastCode . '): ' . $lastErr);
}

function remoteFetchLargeCached(string $url, int $timeout = 120): string
{
    static $cache = [];
    $key = trim($url);
    if ($key === '') {
        throw new RuntimeException('URL vacia para descarga.');
    }
    if (array_key_exists($key, $cache) && is_string($cache[$key])) {
        return (string)$cache[$key];
    }
    $cache[$key] = remoteFetchLarge($key, $timeout);
    return (string)$cache[$key];
}

function remoteFetchQuick(string $url, int $connectTimeout = 4, int $timeout = 8): string
{
    $lastCode = 0;
    $lastErr = '';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => max(1, $connectTimeout),
            CURLOPT_TIMEOUT => max(2, $timeout),
            CURLOPT_USERAGENT => 'SKC-MacroUpdater/1.0',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_ENCODING => '',
            CURLOPT_HTTPHEADER => [
                'Accept: text/csv,application/json,text/plain,*/*',
                'Connection: close',
            ],
        ];
        if (defined('CURLOPT_HTTP_VERSION') && defined('CURL_HTTP_VERSION_1_1')) {
            $opts[CURLOPT_HTTP_VERSION] = CURL_HTTP_VERSION_1_1;
        }
        if (defined('CURLOPT_IPRESOLVE') && defined('CURL_IPRESOLVE_V4')) {
            $opts[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if (is_string($body) && $code > 0 && $code < 400) return $body;
        $lastCode = $code;
        $lastErr = $err !== '' ? $err : ('HTTP ' . $code);
    }

    $ctx = stream_context_create([
        'http' => [
            'timeout' => max(2, $timeout),
            'header' => "User-Agent: SKC-MacroUpdater/1.0\r\nAccept: text/csv,application/json,text/plain,*/*\r\nConnection: close\r\n",
            'protocol_version' => 1.1,
            'ignore_errors' => true,
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);
    $body = @file_get_contents($url, false, $ctx);
    $streamCode = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', (string)$http_response_header[0], $m) === 1) {
        $streamCode = (int)$m[1];
    }
    if (is_string($body) && ($streamCode === 0 || $streamCode < 400)) return $body;
    if ($lastErr === '') {
        $lastErr = 'stream timeout/fallo';
        $lastCode = $streamCode;
    }
    throw new RuntimeException('No se pudo leer la URL (' . $lastCode . '): ' . $lastErr);
}

function periodOrder(int $year, ?int $month, ?int $quarter, string $periodicity): int
{
    if ($periodicity === 'mensual') return ($year * 100) + max(1, min(12, (int)$month));
    if ($periodicity === 'trimestral') return ($year * 10) + max(1, min(4, (int)$quarter));
    return $year;
}

function periodLabel(int $year, ?int $month, ?int $quarter, string $periodicity): string
{
    if ($periodicity === 'mensual') return sprintf('%04d-%02d', $year, max(1, min(12, (int)$month)));
    if ($periodicity === 'trimestral') return sprintf('%04d T%d', $year, max(1, min(4, (int)$quarter)));
    return (string)$year;
}

function buildAnnualViewsFromQuarterlyRates(array $rowsAsc): array
{
    $quarterMap = [];
    foreach ($rowsAsc as $row) {
        $y = (int)($row['periodo_anio'] ?? 0);
        $q = (int)($row['periodo_trimestre'] ?? 0);
        if ($y < 1900 || $q < 1 || $q > 4) continue;
        $v = parseFloatLoose((string)($row['valor'] ?? ''));
        if ($v === null || !is_finite($v)) continue;
        if ($v <= -99.9 || $v >= 200.0) continue;
        $quarterMap[$y . '|' . $q] = [
            'periodo_anio' => $y,
            'periodo_trimestre' => $q,
            'valor' => (float)$v,
        ];
    }

    $quarters = array_values($quarterMap);
    usort($quarters, static function (array $a, array $b): int {
        $ao = ((int)$a['periodo_anio'] * 10) + (int)$a['periodo_trimestre'];
        $bo = ((int)$b['periodo_anio'] * 10) + (int)$b['periodo_trimestre'];
        return $ao <=> $bo;
    });

    $rolling = [];
    $n = count($quarters);
    for ($i = 3; $i < $n; $i++) {
        $window = array_slice($quarters, $i - 3, 4);
        $contiguous = true;
        for ($j = 1; $j < count($window); $j++) {
            $prevOrd = ((int)$window[$j - 1]['periodo_anio'] * 4) + (int)$window[$j - 1]['periodo_trimestre'];
            $currOrd = ((int)$window[$j]['periodo_anio'] * 4) + (int)$window[$j]['periodo_trimestre'];
            if ($currOrd !== ($prevOrd + 1)) {
                $contiguous = false;
                break;
            }
        }
        if (!$contiguous) continue;

        $factor = 1.0;
        foreach ($window as $w) {
            $rate = 1.0 + (((float)$w['valor']) / 100.0);
            if ($rate <= 0.0 || !is_finite($rate)) {
                $contiguous = false;
                break;
            }
            $factor *= $rate;
        }
        if (!$contiguous || !is_finite($factor)) continue;

        $last = $window[3];
        $rolling[] = [
            'periodo_anio' => (int)$last['periodo_anio'],
            'periodo_trimestre' => (int)$last['periodo_trimestre'],
            'periodo_label' => periodLabel((int)$last['periodo_anio'], null, (int)$last['periodo_trimestre'], 'trimestral'),
            'valor' => ($factor - 1.0) * 100.0,
        ];
    }

    $yearlyMap = [];
    foreach ($rolling as $r) {
        $y = (int)$r['periodo_anio'];
        $q = (int)$r['periodo_trimestre'];
        if (!isset($yearlyMap[$y]) || $q > (int)$yearlyMap[$y]['periodo_trimestre']) {
            $yearlyMap[$y] = $r;
        }
    }
    ksort($yearlyMap);
    $yearly = array_values($yearlyMap);
    foreach ($yearly as &$row) {
        $row['periodo_label'] = (string)$row['periodo_anio'];
    }
    unset($row);

    if (count($rolling) > 40) $rolling = array_slice($rolling, -40);
    if (count($yearly) > 10) $yearly = array_slice($yearly, -10);

    return ['rolling' => $rolling, 'yearly' => $yearly];
}

function buildAnnualViewsFromQuarterlyYoY(array $rowsAsc): array
{
    $quarterMap = [];
    foreach ($rowsAsc as $row) {
        $y = (int)($row['periodo_anio'] ?? 0);
        $q = (int)($row['periodo_trimestre'] ?? 0);
        if ($y < 1900 || $q < 1 || $q > 4) continue;
        $v = parseFloatLoose((string)($row['valor'] ?? ''));
        if ($v === null || !is_finite($v)) continue;
        if ($v <= -99.9 || $v >= 200.0) continue;
        $quarterMap[$y . '|' . $q] = [
            'periodo_anio' => $y,
            'periodo_trimestre' => $q,
            'valor' => (float)$v,
        ];
    }

    $quarters = array_values($quarterMap);
    usort($quarters, static function (array $a, array $b): int {
        $ao = ((int)$a['periodo_anio'] * 10) + (int)$a['periodo_trimestre'];
        $bo = ((int)$b['periodo_anio'] * 10) + (int)$b['periodo_trimestre'];
        return $ao <=> $bo;
    });

    $rolling = [];
    $n = count($quarters);
    for ($i = 3; $i < $n; $i++) {
        $window = array_slice($quarters, $i - 3, 4);
        $contiguous = true;
        for ($j = 1; $j < count($window); $j++) {
            $prevOrd = ((int)$window[$j - 1]['periodo_anio'] * 4) + (int)$window[$j - 1]['periodo_trimestre'];
            $currOrd = ((int)$window[$j]['periodo_anio'] * 4) + (int)$window[$j]['periodo_trimestre'];
            if ($currOrd !== ($prevOrd + 1)) {
                $contiguous = false;
                break;
            }
        }
        if (!$contiguous) continue;

        $sum = 0.0;
        foreach ($window as $w) $sum += (float)$w['valor'];
        $last = $window[3];
        $rolling[] = [
            'periodo_anio' => (int)$last['periodo_anio'],
            'periodo_trimestre' => (int)$last['periodo_trimestre'],
            'periodo_label' => periodLabel((int)$last['periodo_anio'], null, (int)$last['periodo_trimestre'], 'trimestral'),
            'valor' => $sum / 4.0,
        ];
    }

    $yearlyMap = [];
    foreach ($quarters as $qrow) {
        $y = (int)$qrow['periodo_anio'];
        $q = (int)$qrow['periodo_trimestre'];
        if (!isset($yearlyMap[$y]) || $q > (int)$yearlyMap[$y]['periodo_trimestre']) {
            $yearlyMap[$y] = [
                'periodo_anio' => $y,
                'periodo_trimestre' => $q,
                'periodo_label' => periodLabel($y, null, $q, 'trimestral'),
                'valor' => (float)$qrow['valor'],
            ];
        }
    }
    ksort($yearlyMap);
    $yearly = array_values($yearlyMap);
    foreach ($yearly as &$row) {
        $row['periodo_label'] = (string)$row['periodo_anio'];
    }
    unset($row);

    if (count($rolling) > 40) $rolling = array_slice($rolling, -40);
    if (count($yearly) > 10) $yearly = array_slice($yearly, -10);

    return ['rolling' => $rolling, 'yearly' => $yearly];
}

function buildAnnualViewsFromQuarterlyIndex(array $rowsAsc): array
{
    $levelMap = [];
    foreach ($rowsAsc as $row) {
        $y = (int)($row['periodo_anio'] ?? 0);
        $q = (int)($row['periodo_trimestre'] ?? 0);
        if ($y < 1900 || $q < 1 || $q > 4) continue;
        $v = parseFloatLoose((string)($row['valor'] ?? ''));
        if ($v === null || !is_finite($v) || abs((float)$v) < 0.000001) continue;
        $levelMap[$y . '|' . $q] = (float)$v;
    }
    if (count($levelMap) === 0) return ['rolling' => [], 'yearly' => []];

    $yoyRows = [];
    foreach ($levelMap as $k => $v) {
        $parts = explode('|', (string)$k, 2);
        if (count($parts) !== 2) continue;
        $y = (int)$parts[0];
        $q = (int)$parts[1];
        $prevKey = ($y - 1) . '|' . $q;
        if (!isset($levelMap[$prevKey])) continue;
        $prev = (float)$levelMap[$prevKey];
        if (abs($prev) < 0.000001) continue;
        $yoy = (($v / $prev) - 1.0) * 100.0;
        if (!is_finite($yoy)) continue;
        $yoyRows[] = [
            'periodo_anio' => $y,
            'periodo_trimestre' => $q,
            'valor' => $yoy,
        ];
    }
    return buildAnnualViewsFromQuarterlyYoY($yoyRows);
}

function buildQuarterlyYoYSeriesFromQuarterlyIndex(array $rowsAsc): array
{
    $levelMap = [];
    foreach ($rowsAsc as $row) {
        $y = (int)($row['periodo_anio'] ?? 0);
        $q = (int)($row['periodo_trimestre'] ?? 0);
        if ($y < 1900 || $q < 1 || $q > 4) continue;
        $v = parseFloatLoose((string)($row['valor'] ?? ''));
        if ($v === null || !is_finite($v) || abs((float)$v) < 0.000001) continue;
        $levelMap[$y . '|' . $q] = (float)$v;
    }
    if (count($levelMap) === 0) return [];

    $yoyRows = [];
    foreach ($levelMap as $k => $v) {
        $parts = explode('|', (string)$k, 2);
        if (count($parts) !== 2) continue;
        $y = (int)$parts[0];
        $q = (int)$parts[1];
        $prevKey = ($y - 1) . '|' . $q;
        if (!isset($levelMap[$prevKey])) continue;
        $prev = (float)$levelMap[$prevKey];
        if (abs($prev) < 0.000001) continue;
        $yoy = (($v / $prev) - 1.0) * 100.0;
        if (!is_finite($yoy)) continue;
        $yoyRows[] = [
            'periodo_anio' => $y,
            'periodo_trimestre' => $q,
            'periodo_label' => periodLabel($y, null, $q, 'trimestral'),
            'valor' => $yoy,
        ];
    }
    usort($yoyRows, static function (array $a, array $b): int {
        $ao = ((int)$a['periodo_anio'] * 10) + (int)$a['periodo_trimestre'];
        $bo = ((int)$b['periodo_anio'] * 10) + (int)$b['periodo_trimestre'];
        return $ao <=> $bo;
    });
    return $yoyRows;
}

function buildAnnualCloseFromQuarterlyRows(array $rowsAsc, int $maxYears = 10): array
{
    $maxYears = max(4, min(40, $maxYears));
    $yearlyMap = [];
    foreach ($rowsAsc as $row) {
        $y = (int)($row['periodo_anio'] ?? 0);
        $q = (int)($row['periodo_trimestre'] ?? 0);
        $v = parseFloatLoose((string)($row['valor'] ?? ''));
        if ($y < 1900 || $q < 1 || $q > 4 || $v === null || !is_finite($v)) continue;
        if (!isset($yearlyMap[$y]) || $q > (int)$yearlyMap[$y]['periodo_trimestre']) {
            $yearlyMap[$y] = [
                'periodo_anio' => $y,
                'periodo_trimestre' => $q,
                'periodo_label' => (string)$y,
                'valor' => (float)$v,
            ];
        }
    }
    ksort($yearlyMap);
    $yearly = array_values($yearlyMap);
    if (count($yearly) > $maxYears) {
        $yearly = array_slice($yearly, -$maxYears);
    }
    return $yearly;
}

function computeChartBounds(array $values, bool $isPercent = false, ?float $hardLow = null, ?float $hardHigh = null): array
{
    $clean = [];
    foreach ($values as $v) {
        if ($v === null) continue;
        if (!is_numeric((string)$v)) continue;
        $fv = (float)$v;
        if (!is_finite($fv)) continue;
        $clean[] = $fv;
    }
    if (count($clean) === 0) return [null, null];

    $minV = min($clean);
    $maxV = max($clean);
    if ($hardLow !== null) $minV = max($hardLow, $minV);
    if ($hardHigh !== null) $maxV = min($hardHigh, $maxV);
    if ($isPercent) {
        $minV = max(-100.0, $minV);
        $maxV = min(100.0, $maxV);
    }

    $spread = max(0.01, $maxV - $minV);
    $pad = $spread * 0.15;
    $yMin = $minV - $pad;
    $yMax = $maxV + $pad;

    if ($hardLow !== null) $yMin = max($hardLow, $yMin);
    if ($hardHigh !== null) $yMax = min($hardHigh, $yMax);
    if ($isPercent) {
        $yMin = min($yMin, 0.0);
        $yMax = max($yMax, 0.0);
    }
    if (($yMax - $yMin) < 1.0) {
        $center = ($yMax + $yMin) / 2.0;
        $yMin = $center - 0.5;
        $yMax = $center + 0.5;
    }
    return [$yMin, $yMax];
}

function expectedClosedPeriod(string $periodicity): array
{
    $y = (int)date('Y');
    $m = (int)date('n');
    if ($periodicity === 'anual') {
        $yy = $y - 1;
        return [
            'year' => $yy,
            'month' => null,
            'quarter' => null,
            'order' => periodOrder($yy, null, null, 'anual'),
            'label' => periodLabel($yy, null, null, 'anual'),
        ];
    }
    if ($periodicity === 'trimestral') {
        $q = (int)ceil($m / 3) - 1;
        $yy = $y;
        if ($q < 1) {
            $q = 4;
            $yy--;
        }
        return [
            'year' => $yy,
            'month' => null,
            'quarter' => $q,
            'order' => periodOrder($yy, null, $q, 'trimestral'),
            'label' => periodLabel($yy, null, $q, 'trimestral'),
        ];
    }
    $mm = $m - 1;
    $yy = $y;
    if ($mm < 1) {
        $mm = 12;
        $yy--;
    }
    return [
        'year' => $yy,
        'month' => $mm,
        'quarter' => null,
        'order' => periodOrder($yy, $mm, null, 'mensual'),
        'label' => periodLabel($yy, $mm, null, 'mensual'),
    ];
}

function parsePeriodGuess(string $periodicity, ?string $text, ?string $dateRef): array
{
    $year = 0;
    $month = null;
    $quarter = null;
    if ($dateRef !== null && trim($dateRef) !== '') {
        $ts = strtotime($dateRef);
        if ($ts !== false) {
            $year = (int)date('Y', $ts);
            $month = (int)date('n', $ts);
            $quarter = (int)ceil($month / 3);
        }
    }
    $text = trim((string)$text);
    if ($text !== '') {
        if (preg_match('/\b(20\d{2})\b/', $text, $mY)) {
            $year = (int)$mY[1];
        }
        if (preg_match('/(?:T|Q)\s*([1-4])/i', $text, $mQ)) {
            $quarter = (int)$mQ[1];
            if ($month === null) $month = ($quarter * 3);
        } elseif (preg_match('/(?:^|[\-\/\s])(0?[1-9]|1[0-2])(?:$|[\-\/\s])/', $text, $mM)) {
            $month = (int)$mM[1];
            if ($quarter === null) $quarter = (int)ceil($month / 3);
        }
    }
    if ($year <= 0) $year = (int)date('Y');
    if ($periodicity === 'mensual') {
        if ($month === null || $month < 1 || $month > 12) $month = (int)date('n');
        $quarter = null;
    } elseif ($periodicity === 'trimestral') {
        if ($quarter === null || $quarter < 1 || $quarter > 4) $quarter = (int)ceil((int)date('n') / 3);
        $month = null;
    } else {
        $month = null;
        $quarter = null;
    }
    return [$year, $month, $quarter];
}

function ensureMacroTables(mysqli $db): void
{
    $areasTable = (defined('DB_PREFIX') ? DB_PREFIX : 'wp_') . 'jet_cct_areas_presupuesto';

    $db->query(
        "CREATE TABLE IF NOT EXISTS macro_indicadores (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            area_id BIGINT UNSIGNED NOT NULL,
            codigo VARCHAR(64) NOT NULL,
            nombre VARCHAR(180) NOT NULL,
            categoria VARCHAR(90) NOT NULL DEFAULT 'Macroeconomia',
            periodicidad ENUM('mensual','trimestral','anual') NOT NULL DEFAULT 'mensual',
            unidad VARCHAR(40) NOT NULL DEFAULT '%',
            fuente_nombre VARCHAR(120) NULL,
            fuente_url VARCHAR(255) NULL,
            fuente_tipo ENUM('manual','json','regex','dane_pib_xlsx','dane_ipvn_xlsx','dane_elic_xlsx','dane_icoced_xlsx','dane_fivi_mun_xlsx','fred_csv','banrep_dataserie') NOT NULL DEFAULT 'manual',
            json_rows_path VARCHAR(255) NULL,
            json_value_path VARCHAR(255) NULL,
            json_date_path VARCHAR(255) NULL,
            regex_valor VARCHAR(255) NULL,
            regex_fecha VARCHAR(255) NULL,
            notas VARCHAR(255) NULL,
            orden_vis INT NOT NULL DEFAULT 100,
            activo TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_macro_indicator_area_code (area_id, codigo),
            KEY idx_macro_indicator_area (area_id, categoria, orden_vis)
        ) ENGINE=InnoDB"
    );

    $db->query(
        "CREATE TABLE IF NOT EXISTS macro_indicadores_valores (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            indicador_id BIGINT UNSIGNED NOT NULL,
            periodo_anio SMALLINT NOT NULL,
            periodo_mes TINYINT NOT NULL DEFAULT 0,
            periodo_trimestre TINYINT NOT NULL DEFAULT 0,
            periodo_orden INT NOT NULL,
            valor DECIMAL(20,6) NOT NULL,
            fecha_referencia DATE NULL,
            fuente_url VARCHAR(255) NULL,
            fuente_detalle VARCHAR(160) NULL,
            observado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            observaciones VARCHAR(255) NULL,
            UNIQUE KEY uq_macro_period (indicador_id, periodo_anio, periodo_mes, periodo_trimestre),
            KEY idx_macro_valor_order (indicador_id, periodo_orden),
            CONSTRAINT fk_macro_valor_indicador FOREIGN KEY (indicador_id) REFERENCES macro_indicadores(id) ON UPDATE CASCADE ON DELETE CASCADE
        ) ENGINE=InnoDB"
    );

    // Compatibilidad con instalaciones antiguas: CREATE TABLE IF NOT EXISTS no
    // agrega columnas nuevas a una tabla ya existente. Los sincronizadores
    // escriben estos campos, por lo que deben migrarse antes del primer upsert.
    $valueColumns = [
        'periodo_orden' => "ALTER TABLE macro_indicadores_valores ADD COLUMN periodo_orden INT NOT NULL DEFAULT 0",
        'fecha_referencia' => "ALTER TABLE macro_indicadores_valores ADD COLUMN fecha_referencia DATE NULL",
        'fuente_url' => "ALTER TABLE macro_indicadores_valores ADD COLUMN fuente_url VARCHAR(500) NULL",
        'fuente_detalle' => "ALTER TABLE macro_indicadores_valores ADD COLUMN fuente_detalle VARCHAR(200) NULL",
        'observado_en' => "ALTER TABLE macro_indicadores_valores ADD COLUMN observado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP",
        'observaciones' => "ALTER TABLE macro_indicadores_valores ADD COLUMN observaciones VARCHAR(300) NULL",
    ];
    foreach ($valueColumns as $column => $alterSql) {
        if (!columnExists($db, 'macro_indicadores_valores', $column)) {
            if (!$db->query($alterSql)) {
                // Otra peticion de sincronizacion pudo crear la columna entre
                // el SHOW COLUMNS y el ALTER TABLE. En ese caso la migracion
                // ya quedo aplicada y no debe convertirse en un error 500.
                if ((int)$db->errno === 1060 || columnExists($db, 'macro_indicadores_valores', $column)) {
                    continue;
                }
                throw new RuntimeException(
                    "No se pudo migrar macro_indicadores_valores.{$column}: " . $db->error
                );
            }
        }
    }

    try {
        $db->query("ALTER TABLE macro_indicadores_valores MODIFY COLUMN periodo_mes TINYINT NOT NULL DEFAULT 0");
        $db->query("ALTER TABLE macro_indicadores_valores MODIFY COLUMN periodo_trimestre TINYINT NOT NULL DEFAULT 0");
        $db->query("ALTER TABLE macro_indicadores MODIFY COLUMN fuente_tipo ENUM('manual','json','regex','dane_pib_xlsx','dane_ipvn_xlsx','dane_elic_xlsx','dane_icoced_xlsx','dane_fivi_mun_xlsx','fred_csv','banrep_dataserie') NOT NULL DEFAULT 'manual'");
    } catch (Throwable $e) {
        // Si el hosting no permite alter, la tabla base sigue funcionando.
    }

    try {
        $db->query(
            "CREATE TABLE IF NOT EXISTS macro_licencias_mensual (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                indicador_id BIGINT UNSIGNED NOT NULL,
                periodo_anio SMALLINT NOT NULL,
                periodo_mes TINYINT NOT NULL,
                scope_code VARCHAR(32) NOT NULL,
                scope_nombre VARCHAR(120) NOT NULL,
                m2_total DECIMAL(20,2) NOT NULL DEFAULT 0,
                lic_total DECIMAL(20,2) NOT NULL DEFAULT 0,
                m2_obj_nuevo DECIMAL(20,2) NOT NULL DEFAULT 0,
                m2_obj_modificacion DECIMAL(20,2) NOT NULL DEFAULT 0,
                lic_obj_nuevo DECIMAL(20,2) NOT NULL DEFAULT 0,
                lic_obj_modificacion DECIMAL(20,2) NOT NULL DEFAULT 0,
                m2_modal_nueva DECIMAL(20,2) NOT NULL DEFAULT 0,
                m2_modal_ampliacion DECIMAL(20,2) NOT NULL DEFAULT 0,
                lic_modal_nueva DECIMAL(20,2) NOT NULL DEFAULT 0,
                lic_modal_ampliacion DECIMAL(20,2) NOT NULL DEFAULT 0,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_macro_lic_scope_period (indicador_id, periodo_anio, periodo_mes, scope_code),
                KEY idx_macro_lic_scope (indicador_id, scope_code, periodo_anio, periodo_mes)
            ) ENGINE=InnoDB"
        );
    } catch (Throwable $e) {
        // En algunos hostings compartidos puede no haber permisos CREATE/ALTER durante runtime.
    }

    try {
        $db->query(
            "CREATE TABLE IF NOT EXISTS macro_construccion_ciclo_anual (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                indicador_id BIGINT UNSIGNED NOT NULL,
                periodo_anio SMALLINT NOT NULL,
                serie_code VARCHAR(32) NOT NULL,
                serie_nombre VARCHAR(140) NOT NULL,
                grupo_code VARCHAR(24) NOT NULL DEFAULT 'NACIONAL',
                valor DECIMAL(20,6) NOT NULL DEFAULT 0,
                calidad_tag VARCHAR(24) NULL,
                calidad_detalle VARCHAR(255) NULL,
                fuente_url VARCHAR(500) NULL,
                observaciones VARCHAR(255) NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_macro_cons_cycle (indicador_id, periodo_anio, serie_code),
                KEY idx_macro_cons_cycle (indicador_id, grupo_code, periodo_anio),
                CONSTRAINT fk_macro_cons_cycle_ind FOREIGN KEY (indicador_id) REFERENCES macro_indicadores(id) ON UPDATE CASCADE ON DELETE CASCADE
            ) ENGINE=InnoDB"
        );
    } catch (Throwable $e) {
        // En algunos hostings compartidos puede no haber permisos CREATE/ALTER durante runtime.
    }

    try {
        $db->query(
            "CREATE TABLE IF NOT EXISTS macro_accesibilidad_ciudad_anual (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                indicador_id BIGINT UNSIGNED NOT NULL,
                periodo_anio SMALLINT NOT NULL,
                scope_code VARCHAR(32) NOT NULL,
                scope_nombre VARCHAR(120) NOT NULL,
                valor DECIMAL(20,6) NOT NULL DEFAULT 0,
                observaciones VARCHAR(255) NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_macro_acc_scope_year (indicador_id, periodo_anio, scope_code),
                KEY idx_macro_acc_scope (indicador_id, scope_code, periodo_anio),
                CONSTRAINT fk_macro_acc_ciudad_ind FOREIGN KEY (indicador_id) REFERENCES macro_indicadores(id) ON UPDATE CASCADE ON DELETE CASCADE
            ) ENGINE=InnoDB"
        );
    } catch (Throwable $e) {
        // En algunos hostings compartidos puede no haber permisos CREATE/ALTER durante runtime.
    }

    try {
        $db->query(
            "CREATE TABLE IF NOT EXISTS macro_sync_log (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                area_id BIGINT UNSIGNED NOT NULL,
                indicador_id BIGINT UNSIGNED NOT NULL,
                indicador_codigo VARCHAR(64) NOT NULL,
                indicador_nombre VARCHAR(180) NOT NULL DEFAULT '',
                accion VARCHAR(32) NOT NULL DEFAULT 'sync',
                estado ENUM('ok','warning','error') NOT NULL DEFAULT 'ok',
                detalle VARCHAR(500) NULL,
                error_detalle VARCHAR(1000) NULL,
                source_url_config VARCHAR(500) NULL,
                source_url_directa VARCHAR(500) NULL,
                latest_periodo VARCHAR(40) NULL,
                inserted_count INT NOT NULL DEFAULT 0,
                updated_count INT NOT NULL DEFAULT 0,
                unchanged_count INT NOT NULL DEFAULT 0,
                checked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_macro_sync_area_time (area_id, checked_at),
                KEY idx_macro_sync_ind_time (indicador_id, checked_at),
                KEY idx_macro_sync_estado (estado, checked_at)
            ) ENGINE=InnoDB"
        );
    } catch (Throwable $e) {
        // En algunos hostings compartidos puede no haber permisos CREATE/ALTER durante runtime.
    }

    try {
        $db->query(
            "CREATE TABLE IF NOT EXISTS macro_estancias_cortas_plantilla (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                area_id BIGINT UNSIGNED NOT NULL,
                segmento_nombre VARCHAR(120) NOT NULL,
                barrio VARCHAR(120) NOT NULL DEFAULT '',
                estrato TINYINT UNSIGNED NOT NULL DEFAULT 0,
                tipo_inmueble VARCHAR(60) NOT NULL DEFAULT 'Apartamento',
                habitaciones TINYINT UNSIGNED NOT NULL DEFAULT 0,
                temporada ENUM('alta','media','baja') NOT NULL DEFAULT 'media',
                tarifa_neta_noche DECIMAL(14,2) NOT NULL DEFAULT 0,
                ocupacion_esperada_pct DECIMAL(6,2) NOT NULL DEFAULT 0,
                costo_fijo_mensual DECIMAL(14,2) NOT NULL DEFAULT 0,
                costo_variable_pct DECIMAL(6,2) NOT NULL DEFAULT 0,
                comision_plataforma_pct DECIMAL(6,2) NOT NULL DEFAULT 0,
                noches_mes_base TINYINT UNSIGNED NOT NULL DEFAULT 30,
                orden_vis INT NOT NULL DEFAULT 100,
                notas VARCHAR(255) NULL,
                activo TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                KEY idx_macro_stay_area (area_id, activo, orden_vis),
                CONSTRAINT fk_macro_stay_area FOREIGN KEY (area_id) REFERENCES `{$areasTable}`(`_ID`) ON UPDATE CASCADE ON DELETE CASCADE
            ) ENGINE=InnoDB"
        );
    } catch (Throwable $e) {
        // En algunos hostings compartidos puede no haber permisos CREATE/ALTER durante runtime.
    }

    try {
        $db->query(
            "CREATE TABLE IF NOT EXISTS macro_estancias_cortas_politica (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                area_id BIGINT UNSIGNED NOT NULL,
                margen_entrar_min_pct DECIMAL(6,2) NOT NULL DEFAULT 20.00,
                margen_piloto_min_pct DECIMAL(6,2) NOT NULL DEFAULT 8.00,
                equilibrio_entrar_max_pct DECIMAL(6,2) NOT NULL DEFAULT 60.00,
                equilibrio_piloto_max_pct DECIMAL(6,2) NOT NULL DEFAULT 75.00,
                buffer_entrar_min_pp DECIMAL(6,2) NOT NULL DEFAULT 8.00,
                buffer_piloto_min_pp DECIMAL(6,2) NOT NULL DEFAULT 3.00,
                stress_tarifa_drop_pct DECIMAL(6,2) NOT NULL DEFAULT 10.00,
                stress_ocupacion_drop_pp DECIMAL(6,2) NOT NULL DEFAULT 10.00,
                stress_margen_min_pct DECIMAL(6,2) NOT NULL DEFAULT 0.00,
                notas VARCHAR(255) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_macro_stay_policy_area (area_id),
                CONSTRAINT fk_macro_stay_policy_area FOREIGN KEY (area_id) REFERENCES `{$areasTable}`(`_ID`) ON UPDATE CASCADE ON DELETE CASCADE
            ) ENGINE=InnoDB"
        );
    } catch (Throwable $e) {
        // En algunos hostings compartidos puede no haber permisos CREATE/ALTER durante runtime.
    }
}

function columnExists(mysqli $db, string $table, string $column): bool
{
    $safeTable = trim($table);
    $safeColumn = trim($column);
    if ($safeTable === '' || $safeColumn === '') return false;
    $tableEsc = $db->real_escape_string($safeTable);
    $columnEsc = $db->real_escape_string($safeColumn);
    $rs = $db->query("SHOW COLUMNS FROM `{$tableEsc}` LIKE '{$columnEsc}'");
    return $rs instanceof mysqli_result && $rs->num_rows > 0;
}

function ensureMacroIdColumns(mysqli $db): void
{
    if (tableExists($db, 'macro_indicadores')) {
        try {
            $hasId = columnExists($db, 'macro_indicadores', 'id');
            $hasLegacyId = columnExists($db, 'macro_indicadores', '_ID');
            if (!$hasId && $hasLegacyId) {
                $db->query(
                    "ALTER TABLE `macro_indicadores`
                     CHANGE COLUMN `_ID` `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT"
                );
            }
        } catch (Throwable $e) {
            // No bloquear la vista si el usuario SQL no tiene permisos ALTER.
        }
    }

    if (tableExists($db, 'macro_indicadores_valores')) {
        try {
            $hasId = columnExists($db, 'macro_indicadores_valores', 'id');
            $hasLegacyId = columnExists($db, 'macro_indicadores_valores', '_ID');
            if (!$hasId && $hasLegacyId) {
                $db->query(
                    "ALTER TABLE `macro_indicadores_valores`
                     CHANGE COLUMN `_ID` `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT"
                );
            }
        } catch (Throwable $e) {
            // No bloquear la vista si el usuario SQL no tiene permisos ALTER.
        }
    }
}

function seedAreaTwoIndicators(mysqli $db, int $areaId): int
{
    $areaId = (int)$areaId;
    if ($areaId <= 0) return 0;

    $seedRows = [
        ['PIB_CONS_INMO', 'PIB sector construccion e inmobiliario (variacion anual combinada)', '1. Indicadores Economicos', 'trimestral', '% YoY', 'DANE - Cuentas nacionales trimestrales', 'https://www.dane.gov.co/index.php/estadisticas-por-tema/cuentas-nacionales/cuentas-nacionales-trimestrales', 'dane_pib_xlsx', '', '', '', '', '', 'Mide el pulso conjunto de construccion e inmobiliarias frente al mismo trimestre del ano anterior.', 10],
        ['PIB_TOTAL_REAL', 'PIB real variacion anual (complementario)', '1. Indicadores Economicos', 'anual', '%', 'Banco Mundial (complementario)', 'https://api.worldbank.org/v2/country/COL/indicator/NY.GDP.MKTP.KD.ZG?format=json&per_page=70', 'json', '1', 'value', 'date', '', '', 'Crecimiento anual del PIB real del pais, para contraste macro con el PIB sectorial.', 20],
        ['PIB_NOMINAL_USD_COL', 'PIB nominal Colombia (valor absoluto)', '1. Indicadores Economicos', 'anual', 'USD corrientes', 'Banco Mundial - PIB nominal (USD corrientes)', 'https://api.worldbank.org/v2/country/COL/indicator/NY.GDP.MKTP.CD?format=json&per_page=90', 'json', '1', 'value', 'date', '', '', 'Tamano absoluto anual del PIB de Colombia en USD corrientes; permite expresar magnitudes macro en millones o miles de millones para lectura ejecutiva.', 21],
        ['INFLACION_IPC_TRIM', 'IPC (variacion anual trimestral)', '1. Indicadores Economicos', 'trimestral', '% YoY', 'FRED/OECD - CPI Colombia (trimestral)', 'https://fred.stlouisfed.org/graph/fredgraph.csv?id=COLCPALTT01GYQ', 'fred_csv', '', '', '', '', '', 'Indicador unificado de IPC para lectura coyuntural de precios (variacion anual por trimestre).', 30],
        ['IPC_INDICE_TRIM', 'IPC nivel (indice trimestral)', '1. Indicadores Economicos', 'trimestral', 'Indice 2015=100', 'FRED/OECD - CPI Colombia (indice trimestral)', 'https://fred.stlouisfed.org/graph/fredgraph.csv?id=COLCPALTT01IXOBQ', 'fred_csv', '', '', '', '', '', 'Nivel del indice de precios al consumidor (no es tasa de inflacion).', 31],
        ['INFLACION_IPC', 'Inflacion anual (IPC) - complemento', '1. Indicadores Economicos', 'anual', '%', 'Banco Mundial (proxy configurable)', 'https://api.worldbank.org/v2/country/COL/indicator/FP.CPI.TOTL.ZG?format=json&per_page=70', 'json', '1', 'value', 'date', '', '', '', 32],
        ['TASA_BANREP', 'Tasa de politica monetaria (BanRep)', '1. Indicadores Economicos', 'mensual', '% EA', 'Banco de la Republica - DataSerie oficial', 'https://totoro.banrep.gov.co/estadisticas-economicas/', 'banrep_dataserie', 'maincontent:datacatalogopadre:34:datacatalogohijo:120:indicadorId', '59-1', 'change_points', '', '', 'Serie de decisiones de tasa de intervencion (se extrae DataSerie oficial y se conserva el cambio por mes).', 40],
        ['ICC_CONSUMIDOR', 'Indice de confianza del consumidor', '1. Indicadores Economicos', 'mensual', 'Indice', 'FRED/OECD - Consumer Confidence Index (Colombia)', 'https://fred.stlouisfed.org/graph/fredgraph.csv?id=COLCSCICP02STSAM', 'fred_csv', '', '', '', '', '', 'Percepcion de los hogares sobre situacion economica presente y futura. Serie mensual oficial OECD/FRED para Colombia.', 50],
        ['TASA_DESEMPLEO', 'Tasa de desempleo', '1. Indicadores Economicos', 'mensual', '%', 'FRED/OECD - Unemployment Rate (Colombia)', 'https://fred.stlouisfed.org/graph/fredgraph.csv?id=COLLRHUTTTTSTSAM', 'fred_csv', '', '', '', '', '', 'Porcentaje de la fuerza laboral desocupada (serie mensual OECD/FRED para Colombia).', 60],
        ['RIESGO_PAIS', 'Riesgo pais (spread COL-US 10Y, proxy)', '1. Indicadores Economicos', 'mensual', 'pb', 'FRED/OECD - Spread soberano Colombia vs USA 10Y (proxy)', 'https://fred.stlouisfed.org/graph/fredgraph.csv?id=COLIRLTLT01STM', 'fred_csv', 'COLIRLTLT01STM', 'IRLTLT01USM156N', 'spread_country_us_pb', '', '', 'Proxy tecnico de riesgo pais: spread mensual en pb entre tasa soberana 10Y de Colombia y USA.', 70],
        ['REMESAS_RECIBIDAS_COL', 'Remesas recibidas en Colombia (% PIB)', '1. Indicadores Economicos', 'anual', '% PIB', 'Banco Mundial - Remesas recibidas (% del PIB)', 'https://api.worldbank.org/v2/country/COL/indicator/BX.TRF.PWKR.DT.GD.ZS?format=json&per_page=90', 'json', '1', 'value', 'date', '', '', 'Peso de las remesas sobre el PIB nacional; referencia clave para leer liquidez de hogares y capacidad de compra en vivienda.', 80],
        ['REMESAS_VALOR_USD_COL', 'Remesas recibidas en Colombia (valor absoluto)', '1. Indicadores Economicos', 'anual', 'USD corrientes', 'Banco Mundial - Remesas recibidas (USD corrientes)', 'https://api.worldbank.org/v2/country/COL/indicator/BX.TRF.PWKR.CD.DT?format=json&per_page=90', 'json', '1', 'value', 'date', '', '', 'Valor absoluto anual de remesas recibidas en Colombia (USD corrientes), util para cuantificar tamano de flujo y no solo su proporcion sobre PIB.', 81],
        ['IED_NETA_COL', 'Inversion extranjera directa neta (Colombia)', '1. Indicadores Economicos', 'anual', '% PIB', 'Banco Mundial - IED neta (% del PIB)', 'https://api.worldbank.org/v2/country/COL/indicator/BX.KLT.DINV.WD.GD.ZS?format=json&per_page=90', 'json', '1', 'value', 'date', '', '', 'Flujo neto de inversion extranjera directa como porcentaje del PIB; ayuda a leer apetito de capital externo y ciclo de inversion.', 90],
        ['IPVN', 'Indice de precios de vivienda nueva (IPVN)', '2. Indicadores del Mercado Inmobiliario', 'trimestral', '% trimestral', 'DANE - IPVN (Anexos oficiales)', 'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-precios-de-vivienda-nueva-ipvn/indice-de-precios-de-vivienda-nueva', 'dane_ipvn_xlsx', '', '', '', '', '', 'Variacion trimestral total del IPVN para lectura de dinamica de precios de vivienda nueva.', 210],
        ['IPVU', 'Indice de precios de vivienda usada (IPVU)', '2. Indicadores del Mercado Inmobiliario', 'trimestral', '% trimestral', 'Banco de la Republica - IPVU (DataSerie oficial)', 'https://totoro.banrep.gov.co/estadisticas-economicas/', 'banrep_dataserie', 'maincontent:datacatalogopadre:14:datacatalogohijo:1:indicadorId', '56-12', 'quarterly_qoq_pct', '', '', 'Variacion trimestral del IPVU calculada desde el indice nominal trimestral oficial de BanRep.', 220],
        ['LICENCIAS', 'Licencias de construccion (ELIC nacional + Cartagena)', '3. Indicadores del Mercado de la Construccion', 'mensual', 'm2', 'DANE - ELIC (serie tipo base municipal)', 'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/licencias-de-construccion', 'manual', '', '', '', '', '', 'Serie mensual nacional ELIC como base, con comparativo anual de Cartagena y benchmark territorial.', 310],
        ['VACANCIA_TUR_CART', 'Tasa de vacancia turistica (Cartagena)', '4. Indicadores del Mercado de Estancias Cortas', 'mensual', '%', 'Observatorio Turismo Cartagena (Superset publico) - ocupacion comercial', 'https://d.cartagena.nadiaplatform.com/api/v1/chart/77/data/', 'json', 'result.0.data', 'Numero', 'fecha', '', '', 'Vacancia turistica estimada como 100 - ocupacion en alojamientos comerciales de Cartagena.', 410],
        ['COMP_VIV_TUR_CART', 'Comportamiento de vivienda turistica (indice base 100)', '4. Indicadores del Mercado de Estancias Cortas', 'mensual', 'Indice base 100', 'Observatorio Turismo Cartagena (Superset publico) - pernoctaciones', 'https://d.cartagena.nadiaplatform.com/api/v1/chart/58/data/', 'json', 'result.0.data', 'Numero', 'fecha', '', '', 'Indice de demanda turistica para lectura ejecutiva de vivienda turistica (proxy con pernoctaciones).', 420],
        ['VACANCIA', 'Tasa de vacancia', '2. Indicadores del Mercado Inmobiliario', 'trimestral', '%', 'Fuente interna / mercado', '', 'manual', '', '', '', '', '', '', 240],
        ['TIEMPO_PROM_ARRIENDO', 'Tiempo promedio de arriendo', '2. Indicadores del Mercado Inmobiliario', 'mensual', 'dias', 'Fuente interna + benchmark mercado', '', 'manual', '', '', '', '', '', 'Dias promedio desde publicacion activa hasta firma de contrato de arriendo.', 243],
        ['TIEMPO_PROM_VENTA', 'Tiempo promedio de venta', '2. Indicadores del Mercado Inmobiliario', 'mensual', 'dias', 'Fuente interna + benchmark mercado', '', 'manual', '', '', '', '', '', 'Dias promedio desde publicacion activa hasta cierre de venta (promesa/escritura).', 244],
        ['COSTO_MATERIALES', 'Costo de materiales de construccion (capa Cartagena)', '3. Indicadores del Mercado de la Construccion', 'mensual', '% YoY', 'DANE - ICOCED (anexos oficiales)', 'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-costos-de-la-construccion-de-edificaciones-icoced/historicos-indice-de-costos-de-la-construccion-de-edificaciones-icoced', 'manual', '', '', '', '', '', 'Capa de materiales para el indicador integral ICOCED (Cartagena).', 320],
        ['COSTO_TOTAL_EDIF_CART', 'Costo integral de edificacion (ICOCED nacional + capas Cartagena)', '3. Indicadores del Mercado de la Construccion', 'mensual', '% YoY', 'DANE - ICOCED (Anexo 1 + 7.2)', 'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-costos-de-la-construccion-de-edificaciones-icoced/historicos-indice-de-costos-de-la-construccion-de-edificaciones-icoced', 'manual', '', '', '', '', '', 'Indicador unificado: base nacional ICOCED, capa local Cartagena, comparativo anual de ciudades y capas de insumos/mano de obra.', 330],
        ['COSTO_TOTAL_EDIF_CART_LOCAL', 'Costo total de edificacion (Cartagena, capa local)', '3. Indicadores del Mercado de la Construccion', 'mensual', '% YoY', 'DANE - ICOCED (Anexo 1, Cartagena AU)', 'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-costos-de-la-construccion-de-edificaciones-icoced/historicos-indice-de-costos-de-la-construccion-de-edificaciones-icoced', 'manual', '', '', '', '', '', 'Serie local Cartagena para capa del indicador integral ICOCED.', 331],
        ['COSTO_CEMENTO_CART', 'Costo de cemento (Cartagena, variacion anual)', '3. Indicadores del Mercado de la Construccion', 'mensual', '% YoY', 'DANE - ICOCED (Anexo 7.2)', 'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-costos-de-la-construccion-de-edificaciones-icoced/historicos-indice-de-costos-de-la-construccion-de-edificaciones-icoced', 'manual', '', '', '', '', '', 'Variacion anual mensual del insumo cemento en Cartagena AU.', 340],
        ['COSTO_ACERO_CORR_CART', 'Costo de acero corrugado (Cartagena, variacion anual)', '3. Indicadores del Mercado de la Construccion', 'mensual', '% YoY', 'DANE - ICOCED (Anexo 7.2)', 'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-costos-de-la-construccion-de-edificaciones-icoced/historicos-indice-de-costos-de-la-construccion-de-edificaciones-icoced', 'manual', '', '', '', '', '', 'Variacion anual mensual del insumo acero corrugado en Cartagena AU.', 350],
        ['COSTO_CONCRETO_CART', 'Costo de concreto comun (Cartagena, variacion anual)', '3. Indicadores del Mercado de la Construccion', 'mensual', '% YoY', 'DANE - ICOCED (Anexo 7.2)', 'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-costos-de-la-construccion-de-edificaciones-icoced/historicos-indice-de-costos-de-la-construccion-de-edificaciones-icoced', 'manual', '', '', '', '', '', 'Variacion anual mensual del insumo concreto comun en Cartagena AU.', 360],
        ['COSTO_MANO_OBRA_CART', 'Costo de mano de obra (Cartagena, variacion anual)', '3. Indicadores del Mercado de la Construccion', 'mensual', '% YoY', 'DANE - ICOCED (Anexo 7.2)', 'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-costos-de-la-construccion-de-edificaciones-icoced/historicos-indice-de-costos-de-la-construccion-de-edificaciones-icoced', 'manual', '', '', '', '', '', 'Variacion anual mensual del grupo mano de obra en Cartagena AU.', 370],
        ['ACCESIBILIDAD_VIVIENDA', 'Indice de accesibilidad a la vivienda', '5. Indicadores Financieros y de Accesibilidad', 'trimestral', 'Indice', 'Banco de la Republica / DANE', 'https://www.banrep.gov.co/es/estadisticas', 'manual', '', '', '', '', '', 'Relacion entre ingreso de hogares y costo/precio de vivienda para medir capacidad real de compra.', 510],
        ['DESIGUALDAD_INGRESOS_CART', 'Desigualdad de ingresos (indicador Gini nacional)', '5. Indicadores Financieros y de Accesibilidad', 'anual', 'Indice (0-100)', 'Banco Mundial - Gini nacional (SI.POV.GINI)', 'https://api.worldbank.org/v2/country/COL/indicator/SI.POV.GINI?format=json&per_page=90', 'json', '1', 'value', 'date', '', '', 'Desigualdad de ingresos a nivel nacional (Gini) para lectura estructural de capacidad de pago y dispersion de demanda inmobiliaria.', 511],
        ['DEFICIT_HABITACIONAL_CART', 'Deficit habitacional (indicador nacional + benchmark territorial)', '5. Indicadores Financieros y de Accesibilidad', 'anual', '% hogares', 'DANE - ECV (Cuadro 10, deficit habitacional)', 'https://www.dane.gov.co/index.php/estadisticas-por-tema/pobreza-y-condiciones-de-vida/encuesta-nacional-de-calidad-de-vida-ecv', 'manual', '', '', '', '', '', 'Deficit habitacional nacional (% hogares), con comparativo territorial benchmark para lectura estructural de demanda potencial.', 512],
        ['SATISFACCION_VIVIENDA_CART', 'Satisfaccion con la vivienda (indicador nacional + benchmark territorial)', '5. Indicadores Financieros y de Accesibilidad', 'anual', '% hogares', 'DANE - ECV (Cuadro 34, proxy de satisfaccion residencial)', 'https://www.dane.gov.co/index.php/estadisticas-por-tema/pobreza-y-condiciones-de-vida/encuesta-nacional-de-calidad-de-vida-ecv', 'manual', '', '', '', '', '', 'Proxy de satisfaccion residencial con base en % de hogares que se sienten seguros (ECV Cuadro 34), con comparativo territorial benchmark.', 513],
        ['VENTAS_VIVIENDAS_CART', 'Ventas de viviendas (indicador nacional + benchmark territorial)', '5. Indicadores Financieros y de Accesibilidad', 'anual', 'Viviendas', 'DANE - FIVI serie tipo base municipal (proxy de ventas financiadas)', 'https://www.dane.gov.co/index.php/estadisticas-por-tema-2/construccion/financiacion-de-vivienda/financiacion-de-vivienda', 'manual', '', '', '', '', '', 'Proxy anual de ventas con numero de desembolsos hipotecarios FIVI (no reemplaza escrituracion total), con comparativo territorial benchmark.', 514],
        ['CREDITOS_HIPOTECARIOS', 'Comportamiento de creditos hipotecarios', '5. Indicadores Financieros y de Accesibilidad', 'trimestral', 'COP corrientes', 'DANE - FIVI serie tipo base municipal', 'https://www.dane.gov.co/index.php/estadisticas-por-tema-2/construccion/financiacion-de-vivienda/financiacion-de-vivienda', 'manual', '', '', '', '', '', 'Panel maestro de creditos hipotecarios: desembolsos, cartera, crecimiento, morosidad y tasas en una sola lectura ejecutiva.', 520],
        ['CARTERA_CREDITO_HIPOTECARIO', 'Cartera de credito hipotecario', '5. Indicadores Financieros y de Accesibilidad', 'mensual', 'COP corrientes', 'Superfinanciera / Banco de la Republica', 'https://www.superfinanciera.gov.co/', 'manual', '', '', '', '', '', 'Saldo total vigente de cartera hipotecaria; base para leer profundidad financiera del mercado de vivienda.', 521],
        ['CRECIMIENTO_CARTERA_HIPOTECARIA', 'Crecimiento de la cartera hipotecaria', '5. Indicadores Financieros y de Accesibilidad', 'mensual', '% YoY', 'Derivado de cartera hipotecaria', '', 'manual', '', '', '', '', '', 'Variacion anual de la cartera hipotecaria; mide aceleracion o enfriamiento del credito de vivienda.', 522],
        ['MOROSIDAD_HIPOTECARIA', 'Tasa de morosidad hipotecaria', '5. Indicadores Financieros y de Accesibilidad', 'mensual', '%', 'Superfinanciera', 'https://www.superfinanciera.gov.co/', 'manual', '', '', '', '', '', 'Porcentaje de cartera hipotecaria vencida sobre cartera total hipotecaria.', 523],
        ['INCREMENTO_MOROSIDAD_HIPOTECARIA', 'Incremento en la morosidad hipotecaria', '5. Indicadores Financieros y de Accesibilidad', 'mensual', 'pp', 'Derivado de tasa de morosidad', '', 'manual', '', '', '', '', '', 'Cambio mensual en puntos porcentuales de la morosidad hipotecaria.', 524],
        ['TASA_INTERES_HIPOTECARIA', 'Tasa de interes hipotecaria', '5. Indicadores Financieros y de Accesibilidad', 'mensual', '% EA', 'Banco de la Republica / Superfinanciera', 'https://www.banrep.gov.co/es/estadisticas', 'manual', '', '', '', '', '', 'Costo financiero promedio para credito de vivienda; referencia clave de accesibilidad.', 525],
        ['REDUCCION_TASAS_HIPOTECARIAS', 'Reduccion de tasas hipotecarias', '5. Indicadores Financieros y de Accesibilidad', 'mensual', 'pp', 'Derivado de tasa de interes hipotecaria', '', 'manual', '', '', '', '', '', 'Magnitud del recorte de tasas entre periodos (en puntos porcentuales).', 526],
        ['MEDIDAS_GUB_VIVIENDA', 'Medidas gubernamentales de impulso a vivienda', '5. Indicadores Financieros y de Accesibilidad', 'trimestral', 'Indice (0-100)', 'MinVivienda / CONPES / normativa', 'https://www.minvivienda.gov.co/', 'manual', '', '', '', '', '', 'Indice interno para cuantificar intensidad de subsidios, garantias o incentivos que afectan demanda y colocacion.', 527],
        ['HERRAMIENTAS_MACRO', 'Herramientas de decision (accion, riesgo y tareas)', '6. Herramientas', 'anual', 'Panel', 'Sistema SKC', '', 'manual', '', '', '', '', '', 'Centro operativo para traducir lectura macro en accion sugerida, riesgo y tareas semanales.', 610],
    ];

    $ins = $db->prepare(
        'INSERT IGNORE INTO macro_indicadores
         (area_id,codigo,nombre,categoria,periodicidad,unidad,fuente_nombre,fuente_url,fuente_tipo,json_rows_path,json_value_path,json_date_path,regex_valor,regex_fecha,notas,orden_vis,activo)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1)'
    );
    $count = 0;
    foreach ($seedRows as $r) {
        [$codigo, $nombre, $categoria, $periodicidad, $unidad, $fuenteNom, $fuenteUrl, $fuenteTipo, $jsonRows, $jsonValue, $jsonDate, $regexVal, $regexDate, $notas, $orden] = $r;
        $ins->bind_param('issssssssssssssi', $areaId, $codigo, $nombre, $categoria, $periodicidad, $unidad, $fuenteNom, $fuenteUrl, $fuenteTipo, $jsonRows, $jsonValue, $jsonDate, $regexVal, $regexDate, $notas, $orden);
        $ins->execute();
        if ($ins->affected_rows > 0) $count++;
    }
    $ins->close();

    // Garantiza que el indicador clave quede auto-sincronizable desde DANE.
    $db->query(
        "UPDATE macro_indicadores
         SET periodicidad='trimestral',
             unidad='% YoY',
             fuente_nombre='DANE - Cuentas nacionales trimestrales',
             fuente_url='https://www.dane.gov.co/index.php/estadisticas-por-tema/cuentas-nacionales/cuentas-nacionales-trimestrales',
             fuente_tipo='dane_pib_xlsx',
             notas='Mide el pulso conjunto de construccion e inmobiliarias frente al mismo trimestre del ano anterior.'
         WHERE area_id={$areaId} AND codigo='PIB_CONS_INMO'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET periodicidad='anual',
             unidad='%',
             fuente_nombre='Banco Mundial (complementario)',
             fuente_url='https://api.worldbank.org/v2/country/COL/indicator/NY.GDP.MKTP.KD.ZG?format=json&per_page=70',
             fuente_tipo='json',
              json_rows_path='1',
              json_value_path='value',
              json_date_path='date'
         WHERE area_id={$areaId} AND codigo='PIB_TOTAL_REAL'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET nombre='PIB nominal Colombia (valor absoluto)',
             periodicidad='anual',
             unidad='USD corrientes',
             fuente_nombre='Banco Mundial - PIB nominal (USD corrientes)',
             fuente_url='https://api.worldbank.org/v2/country/COL/indicator/NY.GDP.MKTP.CD?format=json&per_page=90',
             fuente_tipo='json',
             json_rows_path='1',
             json_value_path='value',
             json_date_path='date',
             notas='Tamano absoluto anual del PIB de Colombia en USD corrientes; permite expresar magnitudes macro en millones o miles de millones para lectura ejecutiva.',
             orden_vis=21
         WHERE area_id={$areaId} AND codigo='PIB_NOMINAL_USD_COL'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET nombre='IPC (variacion anual trimestral)',
             periodicidad='trimestral',
             unidad='% YoY',
             fuente_nombre='FRED/OECD - CPI Colombia (trimestral)',
             fuente_url='https://fred.stlouisfed.org/graph/fredgraph.csv?id=COLCPALTT01GYQ',
             fuente_tipo='fred_csv',
             notas='Indicador unificado de IPC para lectura coyuntural de precios (variacion anual por trimestre).'
         WHERE area_id={$areaId} AND codigo='INFLACION_IPC_TRIM'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET periodicidad='trimestral',
             unidad='Indice 2015=100',
             fuente_nombre='FRED/OECD - CPI Colombia (indice trimestral)',
             fuente_url='https://fred.stlouisfed.org/graph/fredgraph.csv?id=COLCPALTT01IXOBQ',
             fuente_tipo='fred_csv',
             notas='Nivel del indice de precios al consumidor (no es tasa de inflacion).'
         WHERE area_id={$areaId} AND codigo='IPC_INDICE_TRIM'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='1. Indicadores Economicos',
             periodicidad='mensual',
             unidad='% EA',
             fuente_nombre='Banco de la Republica - DataSerie oficial',
             fuente_url='https://totoro.banrep.gov.co/estadisticas-economicas/',
             fuente_tipo='banrep_dataserie',
             json_rows_path='maincontent:datacatalogopadre:34:datacatalogohijo:120:indicadorId',
             json_value_path='59-1',
             json_date_path='change_points',
             notas='Serie de decisiones de tasa de intervencion (se extrae DataSerie oficial y se conserva el cambio por mes).'
         WHERE area_id={$areaId} AND codigo='TASA_BANREP'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='1. Indicadores Economicos',
             nombre='Indice de confianza del consumidor',
             periodicidad='mensual',
             unidad='Indice',
             fuente_nombre='FRED/OECD - Consumer Confidence Index (Colombia)',
             fuente_url='https://fred.stlouisfed.org/graph/fredgraph.csv?id=COLCSCICP02STSAM',
             fuente_tipo='fred_csv',
             notas='Percepcion de los hogares sobre situacion economica presente y futura. Serie mensual oficial OECD/FRED para Colombia.',
             orden_vis=50
         WHERE area_id={$areaId} AND codigo='ICC_CONSUMIDOR'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='1. Indicadores Economicos',
             nombre='Tasa de desempleo',
             periodicidad='mensual',
             unidad='%',
             fuente_nombre='FRED/OECD - Unemployment Rate (Colombia)',
             fuente_url='https://fred.stlouisfed.org/graph/fredgraph.csv?id=COLLRHUTTTTSTSAM',
             fuente_tipo='fred_csv',
             notas='Porcentaje de la fuerza laboral desocupada (serie mensual OECD/FRED para Colombia).',
             orden_vis=60
         WHERE area_id={$areaId} AND codigo='TASA_DESEMPLEO'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='1. Indicadores Economicos',
             nombre='Riesgo pais (spread COL-US 10Y, proxy)',
             periodicidad='mensual',
             unidad='pb',
             fuente_nombre='FRED/OECD - Spread soberano Colombia vs USA 10Y (proxy)',
             fuente_url='https://fred.stlouisfed.org/graph/fredgraph.csv?id=COLIRLTLT01STM',
             fuente_tipo='fred_csv',
             json_rows_path='COLIRLTLT01STM',
             json_value_path='IRLTLT01USM156N',
             json_date_path='spread_country_us_pb',
             notas='Proxy tecnico de riesgo pais: spread mensual en pb entre tasa soberana 10Y de Colombia y USA.',
             orden_vis=70
         WHERE area_id={$areaId} AND codigo='RIESGO_PAIS'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='1. Indicadores Economicos',
             nombre='Remesas recibidas en Colombia (% PIB)',
             periodicidad='anual',
             unidad='% PIB',
             fuente_nombre='Banco Mundial - Remesas recibidas (% del PIB)',
             fuente_url='https://api.worldbank.org/v2/country/COL/indicator/BX.TRF.PWKR.DT.GD.ZS?format=json&per_page=90',
             fuente_tipo='json',
             json_rows_path='1',
             json_value_path='value',
             json_date_path='date',
             notas='Peso de las remesas sobre el PIB nacional; referencia clave para leer liquidez de hogares y capacidad de compra en vivienda.',
             orden_vis=80
         WHERE area_id={$areaId} AND codigo='REMESAS_RECIBIDAS_COL'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='1. Indicadores Economicos',
             nombre='Remesas recibidas en Colombia (valor absoluto)',
             periodicidad='anual',
             unidad='USD corrientes',
             fuente_nombre='Banco Mundial - Remesas recibidas (USD corrientes)',
             fuente_url='https://api.worldbank.org/v2/country/COL/indicator/BX.TRF.PWKR.CD.DT?format=json&per_page=90',
             fuente_tipo='json',
             json_rows_path='1',
             json_value_path='value',
             json_date_path='date',
             notas='Valor absoluto anual de remesas recibidas en Colombia (USD corrientes), util para cuantificar tamano de flujo y no solo su proporcion sobre PIB.',
             orden_vis=81
         WHERE area_id={$areaId} AND codigo='REMESAS_VALOR_USD_COL'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='1. Indicadores Economicos',
             nombre='Inversion extranjera directa neta (Colombia)',
             periodicidad='anual',
             unidad='% PIB',
             fuente_nombre='Banco Mundial - IED neta (% del PIB)',
             fuente_url='https://api.worldbank.org/v2/country/COL/indicator/BX.KLT.DINV.WD.GD.ZS?format=json&per_page=90',
             fuente_tipo='json',
             json_rows_path='1',
             json_value_path='value',
             json_date_path='date',
             notas='Flujo neto de inversion extranjera directa como porcentaje del PIB; ayuda a leer apetito de capital externo y ciclo de inversion.',
             orden_vis=90
         WHERE area_id={$areaId} AND codigo='IED_NETA_COL'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='2. Indicadores del Mercado Inmobiliario',
             periodicidad='trimestral',
             unidad='% trimestral',
             fuente_nombre='DANE - IPVN (Anexos oficiales)',
             fuente_url='https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-precios-de-vivienda-nueva-ipvn/indice-de-precios-de-vivienda-nueva',
             fuente_tipo='dane_ipvn_xlsx',
             notas='Variacion trimestral total del IPVN para lectura de dinamica de precios de vivienda nueva.',
             orden_vis=210
         WHERE area_id={$areaId} AND codigo='IPVN'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='2. Indicadores del Mercado Inmobiliario',
             periodicidad='trimestral',
             unidad='% trimestral',
             fuente_nombre='Banco de la Republica - IPVU (DataSerie oficial)',
             fuente_url='https://totoro.banrep.gov.co/estadisticas-economicas/',
             fuente_tipo='banrep_dataserie',
             json_rows_path='maincontent:datacatalogopadre:14:datacatalogohijo:1:indicadorId',
             json_value_path='56-12',
             json_date_path='quarterly_qoq_pct',
             notas='Variacion trimestral del IPVU calculada desde el indice nominal trimestral oficial de BanRep.',
             orden_vis=220
         WHERE area_id={$areaId} AND codigo='IPVU'"
    );
    $icocedOk = true;
    try {
        $icocedOk = $icocedOk && (bool)$db->query(
            "UPDATE macro_indicadores
             SET categoria='3. Indicadores del Mercado de la Construccion',
                 nombre='Licencias de construccion (ELIC nacional + Cartagena)',
                 periodicidad='mensual',
                 unidad='m2',
                 fuente_nombre='DANE - ELIC (serie tipo base municipal)',
                 fuente_url='https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/licencias-de-construccion',
                 fuente_tipo='dane_elic_xlsx',
                 notas='Serie mensual nacional ELIC como base, con comparativo anual de Cartagena y benchmark territorial.',
                 orden_vis=310
             WHERE area_id={$areaId} AND codigo='LICENCIAS'"
        );
    } catch (Throwable $e) {
        // Compatibilidad: si el ENUM no incluye dane_elic_xlsx, mantiene modo manual para no romper la vista.
        $icocedOk = $icocedOk && (bool)$db->query(
            "UPDATE macro_indicadores
             SET categoria='3. Indicadores del Mercado de la Construccion',
                 nombre='Licencias de construccion (ELIC nacional + Cartagena)',
                 periodicidad='mensual',
                 unidad='m2',
                 fuente_nombre='DANE - ELIC (serie tipo base municipal)',
                 fuente_url='https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/licencias-de-construccion',
                 fuente_tipo='manual',
                 notas='ELIC listo. Base nacional + comparativo Cartagena/benchmark. Si tu BD aun no soporta dane_elic_xlsx, actualiza ENUM y sincroniza.',
                 orden_vis=310
             WHERE area_id={$areaId} AND codigo='LICENCIAS'"
        );
    }
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='2. Indicadores del Mercado Inmobiliario',
             periodicidad='trimestral',
             unidad='%',
             fuente_nombre='Fuente interna (cartera propia arrendable)',
             fuente_tipo='manual',
             notas='Vacancia tradicional: porcentaje de inmuebles arrendables desocupados en la cartera propia.',
             orden_vis=240
         WHERE area_id={$areaId} AND codigo='VACANCIA'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='2. Indicadores del Mercado Inmobiliario',
             periodicidad='mensual',
             unidad='dias',
             fuente_nombre='Fuente interna + benchmark mercado',
             fuente_tipo='manual',
             notas='Dias desde publicacion activa hasta firma de arriendo, con segmentacion por tipo/estrato/zona.',
             orden_vis=243
         WHERE area_id={$areaId} AND codigo='TIEMPO_PROM_ARRIENDO'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='2. Indicadores del Mercado Inmobiliario',
             periodicidad='mensual',
             unidad='dias',
             fuente_nombre='Fuente interna + benchmark mercado',
             fuente_tipo='manual',
             notas='Dias desde publicacion activa hasta cierre de venta (promesa/escritura), segmentado por tipo/estrato/zona.',
             orden_vis=244
         WHERE area_id={$areaId} AND codigo='TIEMPO_PROM_VENTA'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='4. Indicadores del Mercado de Estancias Cortas',
             periodicidad='mensual',
             unidad='%',
             fuente_nombre='Observatorio Turismo Cartagena (Superset publico) - ocupacion comercial',
             fuente_url='https://d.cartagena.nadiaplatform.com/api/v1/chart/77/data/',
             fuente_tipo='json',
             json_rows_path='result.0.data',
             json_value_path='Numero',
             json_date_path='fecha',
             notas='Vacancia turistica estimada como 100 - ocupacion en alojamientos comerciales de Cartagena.',
             orden_vis=410
         WHERE area_id={$areaId} AND codigo='VACANCIA_TUR_CART'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='4. Indicadores del Mercado de Estancias Cortas',
             periodicidad='mensual',
             unidad='Indice base 100',
             fuente_nombre='Observatorio Turismo Cartagena (Superset publico) - pernoctaciones',
             fuente_url='https://d.cartagena.nadiaplatform.com/api/v1/chart/58/data/',
             fuente_tipo='json',
             json_rows_path='result.0.data',
             json_value_path='Numero',
             json_date_path='fecha',
             notas='Indice de demanda turistica para lectura ejecutiva de vivienda turistica (proxy con pernoctaciones).',
             orden_vis=420
         WHERE area_id={$areaId} AND codigo='COMP_VIV_TUR_CART'"
    );
    try {
        $icocedOk = $icocedOk && (bool)$db->query(
            "UPDATE macro_indicadores
             SET categoria='3. Indicadores del Mercado de la Construccion',
                 periodicidad='mensual',
                 unidad='% YoY',
                 fuente_nombre='DANE - ICOCED (anexos oficiales)',
                 fuente_url='https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-costos-de-la-construccion-de-edificaciones-icoced/historicos-indice-de-costos-de-la-construccion-de-edificaciones-icoced',
                 fuente_tipo='dane_icoced_xlsx',
                 notas='Capa de materiales para el indicador integral ICOCED (Cartagena).',
                 orden_vis=320
             WHERE area_id={$areaId} AND codigo='COSTO_MATERIALES'"
        );
        $icocedOk = $icocedOk && (bool)$db->query(
            "UPDATE macro_indicadores
             SET categoria='3. Indicadores del Mercado de la Construccion',
                 nombre='Costo integral de edificacion (ICOCED nacional + capas Cartagena)',
                 periodicidad='mensual',
                 unidad='% YoY',
                 fuente_nombre='DANE - ICOCED (Anexo 1 + 7.2)',
                 fuente_url='https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-costos-de-la-construccion-de-edificaciones-icoced/historicos-indice-de-costos-de-la-construccion-de-edificaciones-icoced',
                 fuente_tipo='dane_icoced_xlsx',
                 notas='Indicador unificado: base nacional ICOCED, capa local Cartagena, comparativo anual de ciudades y capas de insumos/mano de obra.',
                 orden_vis=330
             WHERE area_id={$areaId} AND codigo='COSTO_TOTAL_EDIF_CART'"
        );
        $db->query(
            "UPDATE macro_indicadores
             SET categoria='3. Indicadores del Mercado de la Construccion',
                 periodicidad='mensual',
                 unidad='% YoY',
                 fuente_nombre='DANE - ICOCED (Anexo 1, Cartagena AU)',
                 fuente_url='https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-costos-de-la-construccion-de-edificaciones-icoced/historicos-indice-de-costos-de-la-construccion-de-edificaciones-icoced',
                 fuente_tipo='dane_icoced_xlsx',
                 notas='Serie local Cartagena para capa del indicador integral ICOCED.',
                 orden_vis=331
             WHERE area_id={$areaId} AND codigo='COSTO_TOTAL_EDIF_CART_LOCAL'"
        );
        $icocedOk = $icocedOk && (bool)$db->query(
            "UPDATE macro_indicadores
             SET categoria='3. Indicadores del Mercado de la Construccion',
                 periodicidad='mensual',
                 unidad='% YoY',
                 fuente_nombre='DANE - ICOCED (Anexo 7.2)',
                 fuente_url='https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-costos-de-la-construccion-de-edificaciones-icoced/historicos-indice-de-costos-de-la-construccion-de-edificaciones-icoced',
                 fuente_tipo='dane_icoced_xlsx',
                 notas='Variacion anual mensual del insumo cemento en Cartagena AU.',
                 orden_vis=340
             WHERE area_id={$areaId} AND codigo='COSTO_CEMENTO_CART'"
        );
        $db->query(
            "UPDATE macro_indicadores
             SET categoria='3. Indicadores del Mercado de la Construccion',
                 periodicidad='mensual',
                 unidad='% YoY',
                 fuente_nombre='DANE - ICOCED (Anexo 7.2)',
                 fuente_url='https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-costos-de-la-construccion-de-edificaciones-icoced/historicos-indice-de-costos-de-la-construccion-de-edificaciones-icoced',
                 fuente_tipo='dane_icoced_xlsx',
                 notas='Variacion anual mensual del insumo acero corrugado en Cartagena AU.',
                 orden_vis=350
             WHERE area_id={$areaId} AND codigo='COSTO_ACERO_CORR_CART'"
        );
        $db->query(
            "UPDATE macro_indicadores
             SET categoria='3. Indicadores del Mercado de la Construccion',
                 periodicidad='mensual',
                 unidad='% YoY',
                 fuente_nombre='DANE - ICOCED (Anexo 7.2)',
                 fuente_url='https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-costos-de-la-construccion-de-edificaciones-icoced/historicos-indice-de-costos-de-la-construccion-de-edificaciones-icoced',
                 fuente_tipo='dane_icoced_xlsx',
                 notas='Variacion anual mensual del insumo concreto comun en Cartagena AU.',
                 orden_vis=360
             WHERE area_id={$areaId} AND codigo='COSTO_CONCRETO_CART'"
        );
        $db->query(
            "UPDATE macro_indicadores
             SET categoria='3. Indicadores del Mercado de la Construccion',
                 periodicidad='mensual',
                 unidad='% YoY',
                 fuente_nombre='DANE - ICOCED (Anexo 7.2)',
                 fuente_url='https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-costos-de-la-construccion-de-edificaciones-icoced/historicos-indice-de-costos-de-la-construccion-de-edificaciones-icoced',
                 fuente_tipo='dane_icoced_xlsx',
                 notas='Variacion anual mensual del grupo mano de obra en Cartagena AU.',
                 orden_vis=370
             WHERE area_id={$areaId} AND codigo='COSTO_MANO_OBRA_CART'"
        );
    } catch (Throwable $e) {
        $icocedOk = false;
    }
    if (!$icocedOk) {
        // Compatibilidad: si el ENUM no incluye dane_icoced_xlsx, mantiene manual para no bloquear la vista.
        $db->query(
            "UPDATE macro_indicadores
             SET fuente_tipo='manual',
                 notas='ICOCED listo. Si tu BD aun no soporta dane_icoced_xlsx en fuente_tipo, actualiza el ENUM y vuelve a sincronizar.'
             WHERE area_id={$areaId}
               AND codigo IN ('COSTO_MATERIALES','COSTO_TOTAL_EDIF_CART','COSTO_TOTAL_EDIF_CART_LOCAL','COSTO_CEMENTO_CART','COSTO_ACERO_CORR_CART','COSTO_CONCRETO_CART','COSTO_MANO_OBRA_CART')"
        );
    }
    // Mantiene activas las capas para sincronizacion automatica y grafico unificado.
    $db->query(
        "UPDATE macro_indicadores
         SET activo=1
         WHERE area_id={$areaId}
           AND codigo IN ('COSTO_TOTAL_EDIF_CART','COSTO_MATERIALES','COSTO_CEMENTO_CART','COSTO_ACERO_CORR_CART','COSTO_CONCRETO_CART','COSTO_MANO_OBRA_CART')"
    );
    $db->query(
        "DELETE mv
         FROM macro_indicadores_valores mv
         INNER JOIN macro_indicadores mi ON mi.id = mv.indicador_id
         WHERE mi.area_id={$areaId}
           AND mi.codigo='IPVU'
           AND (mv.periodo_trimestre=0 OR mv.periodo_trimestre IS NULL)"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='1. Indicadores Economicos',
             orden_vis=10
         WHERE area_id={$areaId} AND codigo='PIB_CONS_INMO'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='1. Indicadores Economicos',
             orden_vis=20
         WHERE area_id={$areaId} AND codigo='PIB_TOTAL_REAL'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='1. Indicadores Economicos',
             orden_vis=21
         WHERE area_id={$areaId} AND codigo='PIB_NOMINAL_USD_COL'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='1. Indicadores Economicos',
             orden_vis=30
         WHERE area_id={$areaId} AND codigo='INFLACION_IPC_TRIM'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='1. Indicadores Economicos',
             orden_vis=31
         WHERE area_id={$areaId} AND codigo='IPC_INDICE_TRIM'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='1. Indicadores Economicos',
             orden_vis=40
         WHERE area_id={$areaId} AND codigo='TASA_BANREP'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='1. Indicadores Economicos',
             orden_vis=80
         WHERE area_id={$areaId} AND codigo='REMESAS_RECIBIDAS_COL'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='1. Indicadores Economicos',
             orden_vis=81
         WHERE area_id={$areaId} AND codigo='REMESAS_VALOR_USD_COL'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='1. Indicadores Economicos',
             orden_vis=90
         WHERE area_id={$areaId} AND codigo='IED_NETA_COL'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='5. Indicadores Financieros y de Accesibilidad',
             periodicidad='trimestral',
             unidad='Indice',
             fuente_nombre='Banco de la Republica / DANE',
             fuente_url='https://www.banrep.gov.co/es/estadisticas',
             fuente_tipo='manual',
             notas='Relacion entre ingreso de hogares y costo/precio de vivienda para medir capacidad real de compra.',
             orden_vis=510
         WHERE area_id={$areaId} AND codigo='ACCESIBILIDAD_VIVIENDA'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='5. Indicadores Financieros y de Accesibilidad',
             nombre='Desigualdad de ingresos (indicador Gini nacional)',
             periodicidad='anual',
             unidad='Indice (0-100)',
             fuente_nombre='Banco Mundial - Gini nacional (SI.POV.GINI)',
             fuente_url='https://api.worldbank.org/v2/country/COL/indicator/SI.POV.GINI?format=json&per_page=90',
             fuente_tipo='json',
             json_rows_path='1',
             json_value_path='value',
             json_date_path='date',
             notas='Desigualdad de ingresos a nivel nacional (Gini) para lectura estructural de capacidad de pago y dispersion de demanda inmobiliaria.',
             orden_vis=511
         WHERE area_id={$areaId} AND codigo='DESIGUALDAD_INGRESOS_CART'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='5. Indicadores Financieros y de Accesibilidad',
             nombre='Deficit habitacional (indicador nacional + benchmark territorial)',
             periodicidad='anual',
             unidad='% hogares',
             fuente_nombre='DANE - ECV (Cuadro 10, deficit habitacional)',
             fuente_url='https://www.dane.gov.co/index.php/estadisticas-por-tema/pobreza-y-condiciones-de-vida/encuesta-nacional-de-calidad-de-vida-ecv',
             fuente_tipo='manual',
             notas='Deficit habitacional nacional (% hogares), con comparativo territorial benchmark para lectura estructural de demanda potencial.',
             orden_vis=512
         WHERE area_id={$areaId} AND codigo='DEFICIT_HABITACIONAL_CART'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='5. Indicadores Financieros y de Accesibilidad',
             nombre='Satisfaccion con la vivienda (indicador nacional + benchmark territorial)',
             periodicidad='anual',
             unidad='% hogares',
             fuente_nombre='DANE - ECV (Cuadro 34, proxy de satisfaccion residencial)',
             fuente_url='https://www.dane.gov.co/index.php/estadisticas-por-tema/pobreza-y-condiciones-de-vida/encuesta-nacional-de-calidad-de-vida-ecv',
             fuente_tipo='manual',
             notas='Proxy de satisfaccion residencial con base en % de hogares que se sienten seguros (ECV Cuadro 34), con comparativo territorial benchmark.',
             orden_vis=513
         WHERE area_id={$areaId} AND codigo='SATISFACCION_VIVIENDA_CART'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='5. Indicadores Financieros y de Accesibilidad',
             nombre='Ventas de viviendas (indicador nacional + benchmark territorial)',
             periodicidad='anual',
             unidad='Viviendas',
             fuente_nombre='DANE - FIVI serie tipo base municipal (proxy de ventas financiadas)',
             fuente_url='https://www.dane.gov.co/index.php/estadisticas-por-tema-2/construccion/financiacion-de-vivienda/financiacion-de-vivienda',
             fuente_tipo='manual',
             notas='Proxy anual de ventas con numero de desembolsos hipotecarios FIVI (no reemplaza escrituracion total), con comparativo territorial benchmark.',
             orden_vis=514
         WHERE area_id={$areaId} AND codigo='VENTAS_VIVIENDAS_CART'"
    );
    try {
        $db->query(
            "UPDATE macro_indicadores
             SET categoria='5. Indicadores Financieros y de Accesibilidad',
                 nombre='Comportamiento de creditos hipotecarios',
                 periodicidad='trimestral',
                 unidad='COP corrientes',
                 fuente_nombre='DANE - FIVI serie tipo base municipal',
                 fuente_url='https://www.dane.gov.co/index.php/estadisticas-por-tema-2/construccion/financiacion-de-vivienda/financiacion-de-vivienda',
                 fuente_tipo='dane_fivi_mun_xlsx',
                 notas='Panel maestro de creditos hipotecarios: desembolsos, cartera, crecimiento, morosidad y tasas en una sola lectura ejecutiva.',
                 orden_vis=520
             WHERE area_id={$areaId} AND codigo='CREDITOS_HIPOTECARIOS'"
        );
    } catch (Throwable $e) {
        // Compatibilidad: si el ENUM no incluye dane_fivi_mun_xlsx, conserva modo manual.
        $db->query(
            "UPDATE macro_indicadores
             SET categoria='5. Indicadores Financieros y de Accesibilidad',
                 nombre='Comportamiento de creditos hipotecarios',
                 periodicidad='trimestral',
                 unidad='COP corrientes',
                 fuente_nombre='DANE - FIVI serie tipo base municipal',
                 fuente_url='https://www.dane.gov.co/index.php/estadisticas-por-tema-2/construccion/financiacion-de-vivienda/financiacion-de-vivienda',
                 fuente_tipo='manual',
                 notas='Panel maestro de creditos hipotecarios. FIVI municipal listo; si tu BD aun no soporta dane_fivi_mun_xlsx en fuente_tipo, actualiza el ENUM y vuelve a sincronizar.',
                 orden_vis=520
             WHERE area_id={$areaId} AND codigo='CREDITOS_HIPOTECARIOS'"
        );
    }
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='5. Indicadores Financieros y de Accesibilidad',
             periodicidad='mensual',
             unidad='COP corrientes',
             fuente_nombre='Superfinanciera / Banco de la Republica',
             fuente_url='https://www.superfinanciera.gov.co/',
             fuente_tipo='manual',
             notas='Saldo total vigente de cartera hipotecaria; base para leer profundidad financiera del mercado de vivienda.',
             orden_vis=521
         WHERE area_id={$areaId} AND codigo='CARTERA_CREDITO_HIPOTECARIO'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='5. Indicadores Financieros y de Accesibilidad',
             periodicidad='mensual',
             unidad='% YoY',
             fuente_nombre='Derivado de cartera hipotecaria',
             fuente_url='',
             fuente_tipo='manual',
             notas='Variacion anual de la cartera hipotecaria; mide aceleracion o enfriamiento del credito de vivienda.',
             orden_vis=522
         WHERE area_id={$areaId} AND codigo='CRECIMIENTO_CARTERA_HIPOTECARIA'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='5. Indicadores Financieros y de Accesibilidad',
             periodicidad='mensual',
             unidad='%',
             fuente_nombre='Superfinanciera',
             fuente_url='https://www.superfinanciera.gov.co/',
             fuente_tipo='manual',
             notas='Porcentaje de cartera hipotecaria vencida sobre cartera total hipotecaria.',
             orden_vis=523
         WHERE area_id={$areaId} AND codigo='MOROSIDAD_HIPOTECARIA'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='5. Indicadores Financieros y de Accesibilidad',
             periodicidad='mensual',
             unidad='pp',
             fuente_nombre='Derivado de tasa de morosidad',
             fuente_url='',
             fuente_tipo='manual',
             notas='Cambio mensual en puntos porcentuales de la morosidad hipotecaria.',
             orden_vis=524
         WHERE area_id={$areaId} AND codigo='INCREMENTO_MOROSIDAD_HIPOTECARIA'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='5. Indicadores Financieros y de Accesibilidad',
             periodicidad='mensual',
             unidad='% EA',
             fuente_nombre='Banco de la Republica / Superfinanciera',
             fuente_url='https://www.banrep.gov.co/es/estadisticas',
             fuente_tipo='manual',
             notas='Costo financiero promedio para credito de vivienda; referencia clave de accesibilidad.',
             orden_vis=525
         WHERE area_id={$areaId} AND codigo='TASA_INTERES_HIPOTECARIA'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='5. Indicadores Financieros y de Accesibilidad',
             periodicidad='mensual',
             unidad='pp',
             fuente_nombre='Derivado de tasa de interes hipotecaria',
             fuente_url='',
             fuente_tipo='manual',
             notas='Magnitud del recorte de tasas entre periodos (en puntos porcentuales).',
             orden_vis=526
         WHERE area_id={$areaId} AND codigo='REDUCCION_TASAS_HIPOTECARIAS'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='5. Indicadores Financieros y de Accesibilidad',
             periodicidad='trimestral',
             unidad='Indice (0-100)',
             fuente_nombre='MinVivienda / CONPES / normativa',
             fuente_url='https://www.minvivienda.gov.co/',
             fuente_tipo='manual',
             notas='Indice interno para cuantificar intensidad de subsidios, garantias o incentivos que afectan demanda y colocacion.',
             orden_vis=527
         WHERE area_id={$areaId} AND codigo='MEDIDAS_GUB_VIVIENDA'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET categoria='6. Herramientas',
             periodicidad='anual',
             unidad='Panel',
             fuente_nombre='Sistema SKC',
             fuente_url='',
             fuente_tipo='manual',
             notas='Centro operativo para convertir lectura macro en accion sugerida, riesgo y tareas semanales.',
             orden_vis=610
         WHERE area_id={$areaId} AND codigo='HERRAMIENTAS_MACRO'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET activo=0
         WHERE area_id={$areaId}
          AND codigo IN ('TIEMPO_COMERCIALIZACION')"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET activo=1
         WHERE area_id={$areaId}
           AND codigo IN ('PIB_CONS_INMO','PIB_TOTAL_REAL','PIB_NOMINAL_USD_COL','INFLACION_IPC_TRIM','TASA_BANREP','ICC_CONSUMIDOR','TASA_DESEMPLEO','RIESGO_PAIS','REMESAS_RECIBIDAS_COL','REMESAS_VALOR_USD_COL','IED_NETA_COL','IPVN','IPVU','VACANCIA','TIEMPO_PROM_ARRIENDO','TIEMPO_PROM_VENTA','LICENCIAS','COSTO_TOTAL_EDIF_CART','COSTO_MATERIALES','COSTO_CEMENTO_CART','COSTO_ACERO_CORR_CART','COSTO_CONCRETO_CART','COSTO_MANO_OBRA_CART','VACANCIA_TUR_CART','COMP_VIV_TUR_CART','ACCESIBILIDAD_VIVIENDA','DESIGUALDAD_INGRESOS_CART','DEFICIT_HABITACIONAL_CART','SATISFACCION_VIVIENDA_CART','VENTAS_VIVIENDAS_CART','CREDITOS_HIPOTECARIOS','CARTERA_CREDITO_HIPOTECARIO','CRECIMIENTO_CARTERA_HIPOTECARIA','MOROSIDAD_HIPOTECARIA','INCREMENTO_MOROSIDAD_HIPOTECARIA','TASA_INTERES_HIPOTECARIA','REDUCCION_TASAS_HIPOTECARIAS','MEDIDAS_GUB_VIVIENDA','HERRAMIENTAS_MACRO')"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET activo=0
         WHERE area_id={$areaId}
           AND codigo='IPC_INDICE_TRIM'"
    );
    $db->query(
        "UPDATE macro_indicadores
         SET activo=0
         WHERE area_id={$areaId}
           AND codigo='INFLACION_IPC'"
    );
    return $count;
}

function extractAutoValue(array $indicator): array
{
    $fuenteTipo = trim((string)($indicator['fuente_tipo'] ?? 'manual'));
    $url = trim((string)($indicator['fuente_url'] ?? ''));
    if ($fuenteTipo === 'manual') {
        throw new RuntimeException('Este indicador esta en modo manual.');
    }
    if ($url === '') {
        throw new RuntimeException('No hay URL de fuente configurada.');
    }

    $body = remoteFetch($url);
    if ($fuenteTipo === 'json') {
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) throw new RuntimeException('La fuente JSON no devolvio un objeto/array valido.');
        $rowsPath = trim((string)($indicator['json_rows_path'] ?? ''));
        $valuePath = trim((string)($indicator['json_value_path'] ?? ''));
        $datePath = trim((string)($indicator['json_date_path'] ?? ''));
        if ($valuePath === '') throw new RuntimeException('Falta json_value_path para parsear este indicador.');
        $rows = jsonPathGet($decoded, $rowsPath);
        $items = is_array($rows) ? $rows : [$rows];
        $best = null;
        foreach ($items as $idx => $item) {
            $vRaw = jsonPathGet($item, $valuePath);
            $dateRaw = $datePath !== '' ? jsonPathGet($item, $datePath) : null;
            $value = parseFloatLoose((string)$vRaw);
            if ($value === null) continue;
            $ts = is_scalar($dateRaw) ? strtotime((string)$dateRaw) : false;
            $score = $ts !== false ? $ts : (int)$idx;
            if ($best === null || $score > $best['score']) {
                $best = [
                    'value' => $value,
                    'date' => is_scalar($dateRaw) ? (string)$dateRaw : null,
                    'period' => is_scalar($dateRaw) ? (string)$dateRaw : null,
                    'score' => $score,
                ];
            }
        }
        if ($best === null) throw new RuntimeException('No se encontro valor numerico con la ruta configurada.');
        return $best;
    }

    if ($fuenteTipo === 'regex') {
        $rxVal = trim((string)($indicator['regex_valor'] ?? ''));
        if ($rxVal === '') throw new RuntimeException('Falta regex_valor para parsear este indicador.');
        if (@preg_match($rxVal, '') === false) throw new RuntimeException('regex_valor invalido.');
        if (!preg_match($rxVal, $body, $mVal)) throw new RuntimeException('No hubo match con regex_valor en la pagina.');
        $value = parseFloatLoose((string)($mVal[1] ?? ''));
        if ($value === null) throw new RuntimeException('Se encontro el texto, pero no se pudo convertir a numero.');
        $rxDate = trim((string)($indicator['regex_fecha'] ?? ''));
        $dateRaw = null;
        if ($rxDate !== '' && @preg_match($rxDate, '') !== false && preg_match($rxDate, $body, $mDate)) {
            $dateRaw = (string)($mDate[1] ?? '');
        }
        return ['value' => $value, 'date' => $dateRaw, 'period' => $dateRaw, 'score' => 1];
    }

    throw new RuntimeException('Tipo de fuente no soportado.');
}

function jsonListRows(mixed $decoded, string $rowsPath): array
{
    $rows = $rowsPath !== '' ? jsonPathGet($decoded, $rowsPath) : $decoded;
    if (!is_array($rows)) return [];

    $isList = true;
    $i = 0;
    foreach (array_keys($rows) as $k) {
        if ($k !== $i) {
            $isList = false;
            break;
        }
        $i++;
    }
    if ($isList) return $rows;
    return [$rows];
}

function isListArray(array $value): bool
{
    if ($value === []) return true;
    $i = 0;
    foreach (array_keys($value) as $k) {
        if ($k !== $i) return false;
        $i++;
    }
    return true;
}

function flattenJsonRowsOneLevel(array $rows): array
{
    $flat = [];
    foreach ($rows as $row) {
        if (!is_array($row)) continue;
        if (isListArray($row) && isset($row[0]) && is_array($row[0])) {
            foreach ($row as $child) {
                if (is_array($child)) $flat[] = $child;
            }
            continue;
        }
        $flat[] = $row;
    }
    return $flat;
}

function jsonDateCandidate(array $row, string $datePath): ?string
{
    if ($datePath !== '') {
        $raw = jsonPathGet($row, $datePath);
        if (is_scalar($raw)) return trim((string)$raw);
    }
    foreach (['date', 'periodo', 'period', 'fecha', 'year', 'anio', 'time'] as $k) {
        if (array_key_exists($k, $row) && is_scalar($row[$k])) {
            $t = trim((string)$row[$k]);
            if ($t !== '') return $t;
        }
    }
    return null;
}

function parsePeriodFromJsonRaw(string $periodicity, ?string $raw): array
{
    $raw = trim((string)$raw);
    if ($raw === '') return [0, null, null];

    $year = 0;
    $month = null;
    $quarter = null;
    $fromEpoch = false;

    if (preg_match('/\b((?:19|20)\d{2})\b/', $raw, $my) === 1) {
        $year = (int)$my[1];
    }

    if ($periodicity === 'trimestral') {
        if (preg_match('/\b(?:T|Q)\s*([1-4])\b/i', $raw, $mq) === 1) {
            $quarter = (int)$mq[1];
        } elseif (preg_match('/\b((?:19|20)\d{2})\s*[-\/]?\s*([1-4])\b/', $raw, $mq2) === 1) {
            $year = (int)$mq2[1];
            $quarter = (int)$mq2[2];
        }
    }

    if ($periodicity === 'mensual') {
        if (preg_match('/\b((?:19|20)\d{2})[-\/\.](0?[1-9]|1[0-2])\b/', $raw, $mm) === 1) {
            $year = (int)$mm[1];
            $month = (int)$mm[2];
        }
    }

    $ts = false;
    if (preg_match('/^-?\d+(?:\.\d+)?$/', $raw) === 1) {
        // Evita confundir anos simples (ej: "2024") con epoch.
        $looksLikeYear = preg_match('/^(?:19|20)\d{2}$/', $raw) === 1;
        if (!$looksLikeYear) {
            // APIs como Superset publican fecha epoch (segundos o milisegundos).
            $num = (float)$raw;
            if (abs($num) > 20000000000) {
                $num = $num / 1000.0; // milisegundos -> segundos
            }
            // Rango epoch realista (>= 1973 aprox.) para no tomar codigos cortos como fecha.
            if ($num > 100000000 && $num < 4102444800) { // hasta 2100-01-01 aprox.
                $ts = (int)round($num);
                $fromEpoch = true;
            }
        }
    }
    if ($ts === false) {
        $ts = strtotime($raw);
    }
    if ($ts !== false) {
        if ($fromEpoch || $year <= 0) $year = (int)date('Y', $ts);
        $tsMonth = (int)date('n', $ts);
        if ($periodicity === 'mensual' && ($fromEpoch || $month === null || $month < 1 || $month > 12)) {
            $month = $tsMonth;
        }
        if ($periodicity === 'trimestral' && ($fromEpoch || $quarter === null || $quarter < 1 || $quarter > 4)) {
            $quarter = (int)ceil($tsMonth / 3);
        }
    }

    if ($periodicity === 'anual') {
        if ($year > 0) return [$year, 0, 0];
        return [0, null, null];
    }
    if ($periodicity === 'mensual') {
        if ($year > 0 && $month !== null && $month >= 1 && $month <= 12) return [$year, $month, 0];
        return [0, null, null];
    }
    if ($year > 0 && $quarter !== null && $quarter >= 1 && $quarter <= 4) return [$year, 0, $quarter];
    return [0, null, null];
}

function syncJsonIndicatorSeries(mysqli $db, array $indicator): array
{
    $url = trim((string)($indicator['fuente_url'] ?? ''));
    if ($url === '') throw new RuntimeException('No hay URL de fuente configurada.');
    $rowsPath = trim((string)($indicator['json_rows_path'] ?? ''));
    $valuePath = trim((string)($indicator['json_value_path'] ?? ''));
    $datePath = trim((string)($indicator['json_date_path'] ?? ''));
    if ($valuePath === '') throw new RuntimeException('Falta json_value_path para sincronizar serie JSON.');

    $body = remoteFetch($url);
    $decoded = json_decode($body, true);
    if (!is_array($decoded)) throw new RuntimeException('La fuente JSON no devolvio un objeto/array valido.');
    if ($rowsPath === '' && isset($decoded[1]) && is_array($decoded[1])) {
        // Banco Mundial y APIs similares retornan metadata en [0] y serie en [1].
        $rowsPath = '1';
    }
    $rows = flattenJsonRowsOneLevel(jsonListRows($decoded, $rowsPath));
    if (count($rows) === 0 && isset($decoded[1]) && is_array($decoded[1])) {
        // Fallback defensivo cuando la ruta configurada no coincide con el payload real.
        $rows = flattenJsonRowsOneLevel(jsonListRows($decoded, '1'));
    }
    if (count($rows) === 0) throw new RuntimeException('No se encontraron filas en la fuente JSON con la ruta configurada.');

    $periodicity = (string)($indicator['periodicidad'] ?? 'anual');
    $unit = (string)($indicator['unidad'] ?? '');
    $code = strtoupper(trim((string)($indicator['codigo'] ?? '')));
    $isVacTurCart = in_array($code, ['VACANCIA_TUR_CART', 'VACANCIA_TURISTICA'], true);
    $isViviendaTurComp = in_array($code, ['COMP_VIV_TUR_CART', 'VIV_TUR_DEMANDA_IDX'], true);
    $pointsMap = [];
    foreach ($rows as $idx => $row) {
        if (!is_array($row)) continue;
        $vRaw = jsonPathGet($row, $valuePath);
        $value = parseFloatLoose((string)$vRaw);
        if ($value === null) continue;
        if ($isVacTurCart) {
            // La fuente publica ocupacion (%); el indicador requerido es vacancia (%).
            $value = 100.0 - (float)$value;
        }
        if (str_contains($unit, '%') && abs((float)$value) > 120.0) continue;
        $dateRaw = jsonDateCandidate($row, $datePath);
        [$year, $month, $quarter] = parsePeriodFromJsonRaw($periodicity, $dateRaw);
        if ($year <= 0) continue;
        $month = $month ?? 0;
        $quarter = $quarter ?? 0;
        $order = periodOrder($year, $month, $quarter, $periodicity);
        $key = $year . '|' . $month . '|' . $quarter;
        $pointsMap[$key] = [
            'year' => $year,
            'month' => $month,
            'quarter' => $quarter,
            'order' => $order,
            'value' => (float)$value,
            'date_raw' => $dateRaw,
            'idx' => (int)$idx,
        ];
    }
    if (count($pointsMap) === 0) throw new RuntimeException('No se encontraron valores numericos con periodo valido en JSON.');

    $points = array_values($pointsMap);
    usort($points, static function (array $a, array $b): int {
        if ((int)$a['order'] !== (int)$b['order']) return ((int)$a['order']) <=> ((int)$b['order']);
        return ((int)$a['idx']) <=> ((int)$b['idx']);
    });
    $pointsAll = $points;
    $windowYears = 10;
    if (in_array($code, ['INFLACION_IPC_TRIM', 'IPC_INDICE_TRIM', 'DESIGUALDAD_INGRESOS_CART'], true)) {
        $windowYears = 20;
    }
    $cutYear = (int)date('Y') - $windowYears;
    $points = array_values(array_filter(
        $points,
        static fn(array $p): bool => (int)($p['year'] ?? 0) >= $cutYear
    ));
    if (count($points) === 0 && str_contains(strtolower($url), 'api.worldbank.org')) {
        // Respaldo especifico para World Bank: usa directamente columna `date` como ano.
        $wbMap = [];
        foreach ($rows as $idx => $row) {
            if (!is_array($row)) continue;
            $wbDateRaw = trim((string)($row['date'] ?? ''));
            if (preg_match('/\b((?:19|20)\d{2})\b/', $wbDateRaw, $mWb) !== 1) continue;
            $wbYear = (int)$mWb[1];
            if ($wbYear < 1900 || $wbYear > 2100) continue;
            $wbValue = parseFloatLoose((string)($row['value'] ?? ''));
            if ($wbValue === null || !is_finite($wbValue)) continue;
            $wbKey = $wbYear . '|0|0';
            $wbMap[$wbKey] = [
                'year' => $wbYear,
                'month' => 0,
                'quarter' => 0,
                'order' => $wbYear,
                'value' => (float)$wbValue,
                'date_raw' => (string)$wbYear,
                'idx' => (int)$idx,
            ];
        }
        if (count($wbMap) > 0) {
            $wbPoints = array_values($wbMap);
            usort($wbPoints, static function (array $a, array $b): int {
                if ((int)$a['order'] !== (int)$b['order']) return ((int)$a['order']) <=> ((int)$b['order']);
                return ((int)$a['idx']) <=> ((int)$b['idx']);
            });
            $points = array_values(array_filter(
                $wbPoints,
                static function (array $p) use ($windowYears): bool {
                    return (int)($p['year'] ?? 0) >= ((int)date('Y') - $windowYears);
                }
            ));
            if (count($points) === 0) {
                $points = array_slice($wbPoints, -$windowYears);
            }
        }
    }
    if (count($points) === 0) {
        $minYear = 0;
        $maxYear = 0;
        foreach ($pointsAll as $p) {
            $yy = (int)($p['year'] ?? 0);
            if ($yy <= 0) continue;
            $minYear = $minYear === 0 ? $yy : min($minYear, $yy);
            $maxYear = max($maxYear, $yy);
        }
        $diag = ($minYear > 0 && $maxYear > 0) ? ('Rango detectado: ' . $minYear . '-' . $maxYear . '.') : 'Sin rango anual detectable.';
        throw new RuntimeException('No hay puntos en la ventana historica configurada para este indicador (' . $windowYears . ' anos). ' . $diag);
    }
    if ($isViviendaTurComp) {
        $base = null;
        foreach ($points as $pt) {
            $v = (float)($pt['value'] ?? 0.0);
            if (is_finite($v) && $v > 0.0) {
                $base = $v;
                break;
            }
        }
        if ($base !== null && $base > 0.0) {
            foreach ($points as &$pt) {
                $v = (float)($pt['value'] ?? 0.0);
                $pt['value'] = ($v / $base) * 100.0;
            }
            unset($pt);
        }
    }

    $indicatorId = (int)($indicator['id'] ?? 0);
    $existingMaxOrder = 0;
    $existingRows = [];
    $st = $db->prepare('SELECT periodo_anio,periodo_mes,periodo_trimestre,valor,periodo_orden FROM macro_indicadores_valores WHERE indicador_id=?');
    $st->bind_param('i', $indicatorId);
    $st->execute();
    $existingRows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $existingMap = [];
    foreach ($existingRows as $er) {
        $y = (int)($er['periodo_anio'] ?? 0);
        $m = (int)($er['periodo_mes'] ?? 0);
        $q = (int)($er['periodo_trimestre'] ?? 0);
        $k = $y . '|' . $m . '|' . $q;
        $existingMap[$k] = (float)($er['valor'] ?? 0.0);
        $existingMaxOrder = max($existingMaxOrder, (int)($er['periodo_orden'] ?? 0));
    }

    $inserted = 0;
    $updated = 0;
    $unchanged = 0;
    $latestOrder = 0;
    $latestLabel = '';

    foreach ($points as $pt) {
        $year = (int)$pt['year'];
        $month = (int)$pt['month'];
        $quarter = (int)$pt['quarter'];
        $value = (float)$pt['value'];
        $order = (int)$pt['order'];
        if ($order > $latestOrder) {
            $latestOrder = $order;
            $latestLabel = periodLabel($year, $month, $quarter, $periodicity);
        }
        $key = $year . '|' . $month . '|' . $quarter;
        $hasPrev = array_key_exists($key, $existingMap);
        if ($hasPrev && abs((float)$existingMap[$key] - $value) < 0.000001) {
            $unchanged++;
            continue;
        }
        $dateRef = parseMaybeDate((string)($pt['date_raw'] ?? ''));
        upsertMacroValue(
            $db,
            $indicatorId,
            $periodicity,
            $year,
            $month > 0 ? $month : null,
            $quarter > 0 ? $quarter : null,
            $value,
            $dateRef,
            $url,
            'Fuente JSON',
            'Serie sincronizada automaticamente'
        );
        if ($hasPrev) $updated++;
        else $inserted++;
    }

    return [
        'source_url_direct' => $url,
        'inserted' => $inserted,
        'updated' => $updated,
        'unchanged' => $unchanged,
        'latest_label' => $latestLabel,
        'latest_order' => $latestOrder,
        'has_new_period' => $latestOrder > $existingMaxOrder,
    ];
}

function syncFredCsvIndicatorSeries(mysqli $db, array $indicator): array
{
    $source = fetchFredCsvWithFallback((string)($indicator['fuente_url'] ?? ''));
    $url = (string)($source['source_url_direct'] ?? '');
    $csv = (string)($source['csv'] ?? '');
    if ($url === '' || $csv === '') {
        throw new RuntimeException('No hay fuente FRED valida configurada para sincronizar.');
    }
    $lines = preg_split('/\r\n|\r|\n/', trim($csv)) ?: [];
    if (count($lines) < 2) throw new RuntimeException('La fuente CSV no devolvio filas de datos.');

    $periodicity = (string)($indicator['periodicidad'] ?? 'trimestral');
    $unit = (string)($indicator['unidad'] ?? '');
    $code = strtoupper(trim((string)($indicator['codigo'] ?? '')));
    $isIpcIndexTrim = $code === 'IPC_INDICE_TRIM';
    $pointsMap = [];
    foreach ($lines as $idx => $line) {
        if ($idx === 0) continue; // header
        $line = trim((string)$line);
        if ($line === '') continue;
        $cols = str_getcsv($line);
        if (!is_array($cols) || count($cols) < 2) continue;
        $dateRaw = trim((string)($cols[0] ?? ''));
        $valueRaw = trim((string)($cols[1] ?? ''));
        if ($dateRaw === '' || $valueRaw === '' || strtoupper($valueRaw) === 'NA' || strtoupper($valueRaw) === 'N/A') continue;
        $value = parseFloatLoose($valueRaw);
        if ($value === null || !is_finite($value)) continue;
        if ($isIpcIndexTrim && abs((float)$value) > 0 && abs((float)$value) < 10.0) {
            // FRED/OECD suele publicar el indice en escala base 1; se convierte a base 100 para lectura ejecutiva.
            $value = (float)$value * 100.0;
        }
        if (str_contains($unit, '%') && abs((float)$value) > 120.0) continue;
        $ts = strtotime($dateRaw);
        if ($ts === false) continue;

        $year = (int)date('Y', $ts);
        $month = (int)date('n', $ts);
        $quarter = (int)ceil($month / 3);
        if ($periodicity === 'anual') {
            $month = 0;
            $quarter = 0;
        } elseif ($periodicity === 'trimestral') {
            // Si llegan filas mensuales, conserva el ultimo mes de cada trimestre.
            $month = 0;
        } else {
            $quarter = 0;
        }
        if ($year <= 1900) continue;

        $order = periodOrder($year, $month, $quarter, $periodicity);
        $key = $year . '|' . $month . '|' . $quarter;
        $pointsMap[$key] = [
            'year' => $year,
            'month' => $month,
            'quarter' => $quarter,
            'order' => $order,
            'value' => (float)$value,
            'date_raw' => $dateRaw,
            'idx' => (int)$idx,
        ];
    }
    if (count($pointsMap) === 0) throw new RuntimeException('No se encontraron puntos validos en CSV.');

    $points = array_values($pointsMap);
    usort($points, static function (array $a, array $b): int {
        if ((int)$a['order'] !== (int)$b['order']) return ((int)$a['order']) <=> ((int)$b['order']);
        return ((int)$a['idx']) <=> ((int)$b['idx']);
    });
    $windowYears = 10;
    if (in_array($code, ['INFLACION_IPC_TRIM', 'IPC_INDICE_TRIM'], true)) {
        $windowYears = 20;
    }
    $cutYear = (int)date('Y') - $windowYears;
    $points = array_values(array_filter(
        $points,
        static fn(array $p): bool => (int)($p['year'] ?? 0) >= $cutYear
    ));
    if (count($points) === 0) {
        throw new RuntimeException('No hay puntos en la ventana historica configurada para este indicador (' . $windowYears . ' anos).');
    }

    $indicatorId = (int)($indicator['id'] ?? 0);
    $existingMaxOrder = 0;
    $existingRows = [];
    $st = $db->prepare('SELECT periodo_anio,periodo_mes,periodo_trimestre,valor,periodo_orden FROM macro_indicadores_valores WHERE indicador_id=?');
    $st->bind_param('i', $indicatorId);
    $st->execute();
    $existingRows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $existingMap = [];
    foreach ($existingRows as $er) {
        $y = (int)($er['periodo_anio'] ?? 0);
        $m = (int)($er['periodo_mes'] ?? 0);
        $q = (int)($er['periodo_trimestre'] ?? 0);
        $k = $y . '|' . $m . '|' . $q;
        $existingMap[$k] = (float)($er['valor'] ?? 0.0);
        $existingMaxOrder = max($existingMaxOrder, (int)($er['periodo_orden'] ?? 0));
    }

    $inserted = 0;
    $updated = 0;
    $unchanged = 0;
    $latestOrder = 0;
    $latestLabel = '';
    foreach ($points as $pt) {
        $year = (int)$pt['year'];
        $month = (int)$pt['month'];
        $quarter = (int)$pt['quarter'];
        $value = (float)$pt['value'];
        $order = (int)$pt['order'];
        if ($order > $latestOrder) {
            $latestOrder = $order;
            $latestLabel = periodLabel($year, $month, $quarter, $periodicity);
        }
        $key = $year . '|' . $month . '|' . $quarter;
        $hasPrev = array_key_exists($key, $existingMap);
        if ($hasPrev && abs((float)$existingMap[$key] - $value) < 0.000001) {
            $unchanged++;
            continue;
        }
        $dateRef = parseMaybeDate((string)($pt['date_raw'] ?? ''));
        upsertMacroValue(
            $db,
            $indicatorId,
            $periodicity,
            $year,
            $month > 0 ? $month : null,
            $quarter > 0 ? $quarter : null,
            $value,
            $dateRef,
            $url,
            'Fuente FRED CSV',
            'Serie sincronizada automaticamente'
        );
        if ($hasPrev) $updated++;
        else $inserted++;
    }

    return [
        'source_url_direct' => $url,
        'inserted' => $inserted,
        'updated' => $updated,
        'unchanged' => $unchanged,
        'latest_label' => $latestLabel,
        'latest_order' => $latestOrder,
        'has_new_period' => $latestOrder > $existingMaxOrder,
    ];
}

function fredCsvUrlFromSeriesOrUrl(string $seriesOrUrl): string
{
    $raw = trim($seriesOrUrl);
    if ($raw === '') return '';
    if (preg_match('/^https?:\/\//i', $raw) === 1) {
        $qid = '';
        $query = (string)(parse_url($raw, PHP_URL_QUERY) ?? '');
        if ($query !== '') {
            parse_str($query, $qParts);
            $qid = strtoupper(trim((string)($qParts['id'] ?? '')));
        }
        if ($qid !== '') {
            $qid = preg_replace('/[^A-Z0-9._-]+/', '', $qid) ?? $qid;
            return 'https://fred.stlouisfed.org/graph/fredgraph.csv?id=' . rawurlencode($qid);
        }
        return $raw;
    }
    $series = strtoupper(trim($raw));
    $series = preg_replace('/[^A-Z0-9._-]+/', '', $series) ?? $series;
    if ($series === '') return '';
    return 'https://fred.stlouisfed.org/graph/fredgraph.csv?id=' . rawurlencode($series);
}

function fredSeriesIdFromSeriesOrUrl(string $seriesOrUrl): string
{
    $raw = trim($seriesOrUrl);
    if ($raw === '') return '';
    if (preg_match('/^https?:\/\//i', $raw) === 1) {
        $query = (string)(parse_url($raw, PHP_URL_QUERY) ?? '');
        if ($query !== '') {
            parse_str($query, $qParts);
            $qid = strtoupper(trim((string)($qParts['id'] ?? '')));
            $qid = preg_replace('/[^A-Z0-9._-]+/', '', $qid) ?? '';
            if ($qid !== '') return $qid;
        }
        $path = (string)(parse_url($raw, PHP_URL_PATH) ?? '');
        if ($path !== '') {
            if (preg_match('~/series/([^/]+)/downloaddata~i', $path, $m) === 1) {
                $sid = strtoupper(trim((string)($m[1] ?? '')));
                $sid = preg_replace('/[^A-Z0-9._-]+/', '', $sid) ?? '';
                if ($sid !== '') return $sid;
            }
            if (preg_match('~/([^/]+)\.csv$~i', $path, $m) === 1) {
                $sid = strtoupper(trim((string)($m[1] ?? '')));
                $sid = preg_replace('/[^A-Z0-9._-]+/', '', $sid) ?? '';
                if ($sid !== '') return $sid;
            }
        }
        return '';
    }
    $series = strtoupper(trim($raw));
    $series = preg_replace('/[^A-Z0-9._-]+/', '', $series) ?? '';
    return $series;
}

function buildFredCsvCandidateUrls(string $seriesOrUrl): array
{
    $raw = trim($seriesOrUrl);
    $seriesId = fredSeriesIdFromSeriesOrUrl($raw);
    $urls = [];

    $canonical = fredCsvUrlFromSeriesOrUrl($raw);
    if ($canonical !== '') $urls[] = $canonical;
    if ($seriesId !== '') {
        $urls[] = 'https://fred.stlouisfed.org/series/' . rawurlencode($seriesId) . '/downloaddata/' . rawurlencode($seriesId) . '.csv';
        $urls[] = 'https://fred.stlouisfed.org/graph/fredgraph.csv?id=' . rawurlencode($seriesId) . '&cosd=1990-01-01';
    }
    if (preg_match('/^https?:\/\//i', $raw) === 1) $urls[] = $raw;

    $final = [];
    $seen = [];
    foreach ($urls as $url) {
        $u = trim((string)$url);
        if ($u === '' || isset($seen[$u])) continue;
        $seen[$u] = true;
        $final[] = $u;
    }
    $proxyBase = array_slice($final, 0, 2);
    foreach ($proxyBase as $u) {
        $proxy1 = 'https://api.allorigins.win/raw?url=' . rawurlencode($u);
        if (!isset($seen[$proxy1])) {
            $seen[$proxy1] = true;
            $final[] = $proxy1;
        }
        $uHttp = preg_replace('/^https:\/\//i', 'http://', $u) ?? $u;
        $proxy2 = 'https://r.jina.ai/http://' . preg_replace('/^https?:\/\//i', '', $uHttp);
        if (!isset($seen[$proxy2])) {
            $seen[$proxy2] = true;
            $final[] = $proxy2;
        }
    }
    return $final;
}

function normalizeFredCsvPayload(string $payload): string
{
    $body = ltrim($payload, "\xEF\xBB\xBF \t\r\n");
    $lines = preg_split('/\r\n|\r|\n/', $body) ?: [];
    $csvLines = [];
    $started = false;

    foreach ($lines as $line) {
        $line = trim((string)$line);
        if ($line === '' || str_starts_with($line, '```')) continue;

        if (!$started) {
            if (preg_match('/^DATE\s*,/i', $line) === 1) {
                $started = true;
                $csvLines[] = $line;
                continue;
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2}\s*,/i', $line) === 1) {
                $started = true;
                $csvLines[] = 'DATE,VALUE';
                $csvLines[] = $line;
                continue;
            }
            continue;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}\s*,/i', $line) === 1) {
            $csvLines[] = $line;
            continue;
        }
        if (preg_match('/^DATE\s*,/i', $line) === 1 && count($csvLines) === 0) {
            $csvLines[] = $line;
            continue;
        }
    }

    if (count($csvLines) < 2) {
        throw new RuntimeException('La respuesta FRED no contiene filas CSV validas.');
    }
    return implode("\n", $csvLines);
}

function fetchFredCsvWithFallback(string $seriesOrUrl): array
{
    $candidates = buildFredCsvCandidateUrls($seriesOrUrl);
    if (count($candidates) === 0) {
        throw new RuntimeException('No hay URL/serie FRED valida para sincronizar.');
    }
    $errors = [];
    foreach ($candidates as $candidate) {
        $isProxy = str_contains($candidate, 'allorigins.win') || str_contains($candidate, 'r.jina.ai');
        try {
            $raw = remoteFetchQuick($candidate, $isProxy ? 3 : 5, $isProxy ? 8 : 15);
        } catch (Throwable $eQuick) {
            $errors[] = $candidate . ' => ' . $eQuick->getMessage();
            continue;
        }
        try {
            $csv = normalizeFredCsvPayload((string)$raw);
            return [
                'csv' => $csv,
                'source_url_direct' => $candidate,
                'source_url_primary' => fredCsvUrlFromSeriesOrUrl($seriesOrUrl),
            ];
        } catch (Throwable $eCsv) {
            $errors[] = $candidate . ' => ' . $eCsv->getMessage();
        }
    }

    $msg = 'No se pudo leer FRED en ninguno de los endpoints alternos.';
    if (count($errors) > 0) {
        $msg .= ' Detalle: ' . implode(' | ', array_slice($errors, 0, 4));
    }
    throw new RuntimeException($msg);
}

function loadFredCsvMonthlySeries(string $seriesOrUrl, int $cutYear): array
{
    $source = fetchFredCsvWithFallback($seriesOrUrl);
    $csv = (string)($source['csv'] ?? '');
    if ($csv === '') throw new RuntimeException('No hay serie FRED configurada para sincronizar.');
    $lines = preg_split('/\r\n|\r|\n/', trim($csv)) ?: [];
    if (count($lines) < 2) {
        throw new RuntimeException('La fuente FRED no devolvio filas de datos.');
    }
    $pointsByOrder = [];
    foreach ($lines as $idx => $line) {
        if ($idx === 0) continue;
        $line = trim((string)$line);
        if ($line === '') continue;
        $cols = str_getcsv($line);
        if (!is_array($cols) || count($cols) < 2) continue;
        $dateRaw = trim((string)($cols[0] ?? ''));
        $valueRaw = trim((string)($cols[1] ?? ''));
        if ($dateRaw === '' || $valueRaw === '' || strtoupper($valueRaw) === 'NA' || strtoupper($valueRaw) === 'N/A') continue;
        $value = parseFloatLoose($valueRaw);
        if ($value === null || !is_finite($value)) continue;
        $ts = strtotime($dateRaw);
        if ($ts === false) continue;
        $year = (int)date('Y', $ts);
        $month = (int)date('n', $ts);
        if ($year < $cutYear || $month < 1 || $month > 12) continue;
        $order = periodOrder($year, $month, 0, 'mensual');
        $pointsByOrder[$order] = [
            'year' => $year,
            'month' => $month,
            'value' => (float)$value,
            'date_raw' => $dateRaw,
            'order' => $order,
        ];
    }
    if (count($pointsByOrder) === 0) {
        throw new RuntimeException('No se encontraron puntos validos en la fuente FRED configurada.');
    }
    ksort($pointsByOrder);
    return array_values($pointsByOrder);
}

function syncCountryRiskSpreadIndicator(mysqli $db, array $indicator): array
{
    $colSeriesSource = trim((string)($indicator['json_rows_path'] ?? ''));
    if ($colSeriesSource === '') $colSeriesSource = 'COLIRLTLT01STM';
    $usSeriesSource = trim((string)($indicator['json_value_path'] ?? ''));
    if ($usSeriesSource === '') $usSeriesSource = 'IRLTLT01USM156N';

    $cutYear = (int)date('Y') - 10;
    $colRows = loadFredCsvMonthlySeries($colSeriesSource, $cutYear);
    $usRows = loadFredCsvMonthlySeries($usSeriesSource, $cutYear);

    $usMap = [];
    foreach ($usRows as $row) {
        $k = (int)$row['year'] . '|' . (int)$row['month'];
        $usMap[$k] = $row;
    }

    $points = [];
    foreach ($colRows as $row) {
        $k = (int)$row['year'] . '|' . (int)$row['month'];
        if (!isset($usMap[$k])) continue;
        $colValue = (float)($row['value'] ?? 0.0);
        $usValue = (float)($usMap[$k]['value'] ?? 0.0);
        $spreadPb = ($colValue - $usValue) * 100.0;
        $points[] = [
            'year' => (int)$row['year'],
            'month' => (int)$row['month'],
            'quarter' => 0,
            'order' => periodOrder((int)$row['year'], (int)$row['month'], 0, 'mensual'),
            'value' => (float)$spreadPb,
            'date_raw' => (string)($row['date_raw'] ?? ''),
        ];
    }
    if (count($points) === 0) {
        throw new RuntimeException('No hay cruces mensuales entre las series FRED para calcular riesgo pais.');
    }
    usort($points, static function (array $a, array $b): int {
        return ((int)$a['order']) <=> ((int)$b['order']);
    });

    $indicatorId = (int)($indicator['id'] ?? 0);
    $existingMaxOrder = 0;
    $existingRows = [];
    $st = $db->prepare('SELECT periodo_anio,periodo_mes,valor,periodo_orden FROM macro_indicadores_valores WHERE indicador_id=?');
    if (!$st) {
        throw new RuntimeException('No se pudo consultar historico local de riesgo pais.');
    }
    $st->bind_param('i', $indicatorId);
    $st->execute();
    $existingRows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $existingMap = [];
    foreach ($existingRows as $er) {
        $yy = (int)($er['periodo_anio'] ?? 0);
        $mm = (int)($er['periodo_mes'] ?? 0);
        if ($yy <= 0 || $mm < 1 || $mm > 12) continue;
        $k = $yy . '|' . $mm;
        $existingMap[$k] = (float)($er['valor'] ?? 0.0);
        $existingMaxOrder = max($existingMaxOrder, (int)($er['periodo_orden'] ?? 0));
    }

    $inserted = 0;
    $updated = 0;
    $unchanged = 0;
    $latestOrder = 0;
    $latestLabel = '';
    $urlCol = fredCsvUrlFromSeriesOrUrl($colSeriesSource);
    $urlUs = fredCsvUrlFromSeriesOrUrl($usSeriesSource);
    $sourceDetail = 'Proxy tecnico riesgo pais: spread 10Y Colombia - USA (pb) desde FRED/OECD.';
    $sourceUrl = $urlCol;
    if ($urlUs !== '') $sourceUrl .= ' | ' . $urlUs;

    foreach ($points as $pt) {
        $year = (int)$pt['year'];
        $month = (int)$pt['month'];
        $value = (float)$pt['value'];
        $order = (int)$pt['order'];
        if ($order > $latestOrder) {
            $latestOrder = $order;
            $latestLabel = periodLabel($year, $month, null, 'mensual');
        }
        $k = $year . '|' . $month;
        $hasPrev = array_key_exists($k, $existingMap);
        if ($hasPrev && abs((float)$existingMap[$k] - $value) < 0.000001) {
            $unchanged++;
            continue;
        }
        $dateRef = parseMaybeDate((string)($pt['date_raw'] ?? ''));
        upsertMacroValue(
            $db,
            $indicatorId,
            'mensual',
            $year,
            $month,
            null,
            $value,
            $dateRef,
            $sourceUrl,
            $sourceDetail,
            'Actualizacion automatica de spread soberano COL-US en puntos basicos.'
        );
        if ($hasPrev) $updated++;
        else $inserted++;
    }

    return [
        'source_url_direct' => $urlCol,
        'inserted' => $inserted,
        'updated' => $updated,
        'unchanged' => $unchanged,
        'latest_label' => $latestLabel,
        'latest_order' => $latestOrder,
        'has_new_period' => $latestOrder > $existingMaxOrder,
    ];
}

function banrepSessionRequest(string $url, string $cookieFile, ?array $postFields = null): string
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('Curl no disponible para consultar DataSerie de BanRep.');
    }
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_USERAGENT => 'SKC-MacroUpdater/1.0',
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_COOKIEJAR => $cookieFile,
    ];
    if (defined('CURLOPT_HTTP_VERSION') && defined('CURL_HTTP_VERSION_1_1')) {
        $opts[CURLOPT_HTTP_VERSION] = CURL_HTTP_VERSION_1_1;
    }
    if (defined('CURLOPT_IPRESOLVE') && defined('CURL_IPRESOLVE_V4')) {
        $opts[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
    }
    if ($postFields !== null) {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = http_build_query($postFields);
        $opts[CURLOPT_HTTPHEADER] = ['Content-Type: application/x-www-form-urlencoded; charset=UTF-8'];
    }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if (!is_string($body) || $code >= 400) {
        throw new RuntimeException('No se pudo consultar BanRep (' . $code . '): ' . ($err !== '' ? $err : $url));
    }
    return $body;
}

function fetchBanrepCurrentPolicyRatePoint(): array
{
    $url = 'https://suameca.banrep.gov.co/estadisticas-economicas-back/rest/'
        . 'estadisticaEconomicaRestService/consultaInformacionSerie?idSerie=59';
    $decoded = json_decode(remoteFetch($url), true);
    if (is_array($decoded) && isset($decoded[0]) && is_array($decoded[0])) {
        $decoded = $decoded[0];
    }
    if (!is_array($decoded) || !is_array($decoded['data'] ?? null)) {
        throw new RuntimeException('El nuevo servicio oficial de BanRep no devolvio la serie de tasa de politica.');
    }

    $lastChange = null;
    $previousValue = null;
    foreach ($decoded['data'] as $row) {
        if (!is_array($row) || count($row) < 2) continue;
        $timestampMs = is_numeric((string)($row[0] ?? '')) ? (float)$row[0] : 0.0;
        $value = parseFloatLoose((string)($row[1] ?? ''));
        if ($timestampMs <= 0.0 || $value === null || !is_finite($value)) continue;
        if ($previousValue === null || abs((float)$previousValue - (float)$value) > 0.000001) {
            $lastChange = [
                'timestamp' => (int)round($timestampMs / 1000.0),
                'value' => (float)$value,
            ];
        }
        $previousValue = (float)$value;
    }
    if (!is_array($lastChange) || (int)$lastChange['timestamp'] <= 0) {
        throw new RuntimeException('La serie oficial de BanRep no contiene cambios de tasa validos.');
    }

    $timestamp = (int)$lastChange['timestamp'];
    $day = (int)gmdate('j', $timestamp);
    $month = (int)gmdate('n', $timestamp);
    $year = (int)gmdate('Y', $timestamp);

    return [
        'url' => $url,
        'year' => $year,
        'month' => $month,
        'day' => $day,
        'value' => (float)$lastChange['value'],
        'date' => sprintf('%04d-%02d-%02d', $year, $month, $day),
    ];
}

function syncBanrepCurrentPolicyRate(mysqli $db, array $indicator): array
{
    $point = fetchBanrepCurrentPolicyRatePoint();
    $indicatorId = (int)($indicator['id'] ?? 0);
    if ($indicatorId <= 0) {
        throw new RuntimeException('Indicador BanRep invalido para sincronizar tasa actual.');
    }

    $existingMaxOrder = 0;
    $previousValue = null;
    $st = $db->prepare('SELECT periodo_anio,periodo_mes,periodo_orden,valor FROM macro_indicadores_valores WHERE indicador_id=?');
    $st->bind_param('i', $indicatorId);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    foreach ($rows as $row) {
        $existingMaxOrder = max($existingMaxOrder, (int)($row['periodo_orden'] ?? 0));
        if ((int)($row['periodo_anio'] ?? 0) === (int)$point['year']
            && (int)($row['periodo_mes'] ?? 0) === (int)$point['month']) {
            $previousValue = (float)($row['valor'] ?? 0.0);
        }
    }

    $order = periodOrder((int)$point['year'], (int)$point['month'], 0, 'mensual');
    $unchanged = $previousValue !== null && abs($previousValue - (float)$point['value']) < 0.000001;
    if (!$unchanged) {
        upsertMacroValue(
            $db,
            $indicatorId,
            'mensual',
            (int)$point['year'],
            (int)$point['month'],
            null,
            (float)$point['value'],
            (string)$point['date'],
            (string)$point['url'],
            'BanRep - tasa vigente publicada',
            'Respaldo oficial cuando DataSerie no esta disponible'
        );
    }

    return [
        'source_url_direct' => (string)$point['url'],
        'inserted' => !$unchanged && $previousValue === null ? 1 : 0,
        'updated' => !$unchanged && $previousValue !== null ? 1 : 0,
        'unchanged' => $unchanged ? 1 : 0,
        'latest_label' => periodLabel((int)$point['year'], (int)$point['month'], 0, 'mensual'),
        'latest_order' => $order,
        'has_new_period' => $order > $existingMaxOrder,
        'fallback' => 'pagina_oficial_banrep',
    ];
}

function syncBanrepDataSerieIndicator(mysqli $db, array $indicator): array
{
    $landingUrl = trim((string)($indicator['fuente_url'] ?? ''));
    if ($landingUrl === '') $landingUrl = 'https://totoro.banrep.gov.co/estadisticas-economicas/';
    $commandSource = trim((string)($indicator['json_rows_path'] ?? ''));
    if ($commandSource === '') $commandSource = 'maincontent:datacatalogopadre:34:datacatalogohijo:120:indicadorId';
    $seriesKey = trim((string)($indicator['json_value_path'] ?? ''));
    if ($seriesKey === '') $seriesKey = '59-1';
    $mode = strtolower(trim((string)($indicator['json_date_path'] ?? 'change_points')));
    if ($mode === '') $mode = 'change_points';

    $cookieFile = tempnam(sys_get_temp_dir(), 'banrep_cookie_');
    if ($cookieFile === false) {
        throw new RuntimeException('No se pudo crear cookie temporal para sesion BanRep.');
    }

    try {
        $homeHtml = banrepSessionRequest($landingUrl, $cookieFile);
        if (preg_match('/name="javax\.faces\.ViewState"\s+value="([^"]+)"/', $homeHtml, $mVs) !== 1) {
            throw new RuntimeException('No se pudo leer ViewState de BanRep.');
        }
        $viewState = (string)$mVs[1];
        if (preg_match('/<form id="maincontent"[^>]*action="([^"]+)"/', $homeHtml, $mAct) !== 1) {
            throw new RuntimeException('No se pudo ubicar formulario principal de BanRep.');
        }
        $actionUrl = html_entity_decode((string)$mAct[1], ENT_QUOTES, 'UTF-8');
        if (str_starts_with($actionUrl, '/')) {
            $parts = parse_url($landingUrl);
            $scheme = (string)($parts['scheme'] ?? 'https');
            $host = (string)($parts['host'] ?? 'totoro.banrep.gov.co');
            $actionUrl = $scheme . '://' . $host . $actionUrl;
        }

        $ajaxBody = [
            'javax.faces.partial.ajax' => 'true',
            'javax.faces.source' => $commandSource,
            'javax.faces.partial.execute' => $commandSource,
            'javax.faces.partial.render' => 'maincontent',
            $commandSource => $commandSource,
            'maincontent' => 'maincontent',
            'javax.faces.ViewState' => $viewState,
        ];
        $ajaxXml = banrepSessionRequest($actionUrl, $cookieFile, $ajaxBody);
        if (preg_match('/<redirect url="([^"]+)"/', $ajaxXml, $mRed) !== 1) {
            if (strtoupper(trim((string)($indicator['codigo'] ?? ''))) === 'TASA_BANREP') {
                return syncBanrepCurrentPolicyRate($db, $indicator);
            }
            throw new RuntimeException('BanRep no retorno redireccion de serie.');
        }
        $redirectUrl = html_entity_decode((string)$mRed[1], ENT_QUOTES, 'UTF-8');
        if (str_starts_with($redirectUrl, '/')) {
            $parts = parse_url($landingUrl);
            $scheme = (string)($parts['scheme'] ?? 'https');
            $host = (string)($parts['host'] ?? 'totoro.banrep.gov.co');
            $redirectUrl = $scheme . '://' . $host . $redirectUrl;
        }
        // Activa la sesion de grafico antes de solicitar DataSerie.
        banrepSessionRequest($redirectUrl, $cookieFile);

        $parts = parse_url($redirectUrl);
        $scheme = (string)($parts['scheme'] ?? 'https');
        $host = (string)($parts['host'] ?? 'totoro.banrep.gov.co');
        $dataUrl = $scheme . '://' . $host . '/estadisticas-economicas/DataSerie';
        $jsonBody = banrepSessionRequest($dataUrl, $cookieFile);
        $decoded = json_decode($jsonBody, true);
        if (!is_array($decoded) || count($decoded) === 0) {
            throw new RuntimeException('DataSerie BanRep no devolvio JSON valido.');
        }

        $series = null;
        if (isset($decoded[$seriesKey]) && is_array($decoded[$seriesKey])) {
            $series = $decoded[$seriesKey];
        } else {
            $firstKey = (string)array_key_first($decoded);
            if ($firstKey === '' || !isset($decoded[$firstKey]) || !is_array($decoded[$firstKey])) {
                throw new RuntimeException('No se encontro serie en DataSerie BanRep.');
            }
            $seriesKey = $firstKey;
            $series = $decoded[$firstKey];
        }
        $rawPoints = $series['data'] ?? null;
        if (!is_array($rawPoints) || count($rawPoints) === 0) {
            throw new RuntimeException('DataSerie BanRep no devolvio puntos para la serie seleccionada.');
        }

        $pointsAsc = [];
        $cutTs = strtotime('-11 years');
        foreach ($rawPoints as $p) {
            if (!is_array($p) || count($p) < 2) continue;
            $tsMs = is_numeric((string)($p[0] ?? '')) ? (float)$p[0] : 0.0;
            $val = parseFloatLoose((string)($p[1] ?? ''));
            if ($tsMs <= 0.0 || $val === null || !is_finite($val)) continue;
            $ts = (int)round($tsMs / 1000.0);
            if ($ts <= 0) continue;
            if ($cutTs !== false && $ts < $cutTs) continue;
            $pointsAsc[] = ['ts' => $ts, 'value' => (float)$val];
        }
        usort($pointsAsc, static fn(array $a, array $b): int => ((int)$a['ts']) <=> ((int)$b['ts']));
        if (count($pointsAsc) === 0) {
            throw new RuntimeException('DataSerie BanRep no reporta puntos en ventana util.');
        }

        $targetPeriodicity = strtolower(trim((string)($indicator['periodicidad'] ?? 'mensual')));
        if (!in_array($targetPeriodicity, ['mensual', 'trimestral', 'anual'], true)) {
            $targetPeriodicity = 'mensual';
        }
        $modeChange = in_array($mode, ['change_points', 'change', 'eventos'], true);
        $modeQuarterlyQoq = in_array($mode, ['quarterly_qoq_pct', 'qoq_pct', 'quarterly_variation'], true);

        $basePoints = [];
        $prev = null;
        foreach ($pointsAsc as $pt) {
            $curr = (float)$pt['value'];
            $keep = true;
            if ($modeChange) {
                $keep = $prev === null || abs($curr - (float)$prev) > 0.000001;
            }
            if ($keep) $basePoints[] = $pt;
            $prev = $curr;
        }
        if (count($basePoints) === 0) {
            throw new RuntimeException('No se pudieron identificar puntos validos en DataSerie BanRep.');
        }

        $points = [];
        if ($modeQuarterlyQoq) {
            // Convierte serie de indice trimestral en variacion trimestral (% qoq).
            $targetPeriodicity = 'trimestral';
            $quarterLevels = [];
            foreach ($basePoints as $pt) {
                $ts = (int)$pt['ts'];
                $y = (int)date('Y', $ts);
                $m = (int)date('n', $ts);
                $q = intdiv(max(1, min(12, $m)) - 1, 3) + 1;
                $key = $y . '|' . $q;
                $quarterLevels[$key] = [
                    'year' => $y,
                    'month' => 0,
                    'quarter' => $q,
                    'ts' => $ts,
                    'value' => (float)$pt['value'],
                ];
            }
            $levelRows = array_values($quarterLevels);
            usort($levelRows, static function (array $a, array $b): int {
                $ao = ((int)$a['year'] * 10) + (int)$a['quarter'];
                $bo = ((int)$b['year'] * 10) + (int)$b['quarter'];
                if ($ao !== $bo) return $ao <=> $bo;
                return ((int)$a['ts']) <=> ((int)$b['ts']);
            });
            $prevLevel = null;
            foreach ($levelRows as $row) {
                $currLevel = (float)$row['value'];
                if ($prevLevel !== null && abs((float)$prevLevel) > 0.000001) {
                    $row['value'] = (($currLevel / (float)$prevLevel) - 1.0) * 100.0;
                    $points[] = $row;
                }
                $prevLevel = $currLevel;
            }
        } else {
            $periodMap = [];
            foreach ($basePoints as $pt) {
                $ts = (int)$pt['ts'];
                $y = (int)date('Y', $ts);
                $m = (int)date('n', $ts);
                $q = intdiv(max(1, min(12, $m)) - 1, 3) + 1;
                if ($targetPeriodicity === 'trimestral') {
                    $key = $y . '|0|' . $q;
                    $periodMap[$key] = ['year' => $y, 'month' => 0, 'quarter' => $q, 'ts' => $ts, 'value' => (float)$pt['value']];
                } elseif ($targetPeriodicity === 'anual') {
                    $key = $y . '|0|0';
                    $periodMap[$key] = ['year' => $y, 'month' => 0, 'quarter' => 0, 'ts' => $ts, 'value' => (float)$pt['value']];
                } else {
                    $key = $y . '|' . $m . '|0';
                    $periodMap[$key] = ['year' => $y, 'month' => $m, 'quarter' => 0, 'ts' => $ts, 'value' => (float)$pt['value']];
                }
            }
            $points = array_values($periodMap);
        }

        $cutYear = (int)date('Y') - 10;
        $points = array_values(array_filter($points, static fn(array $p): bool => (int)$p['year'] >= $cutYear));
        usort($points, static function (array $a, array $b) use ($targetPeriodicity): int {
            $aOrder = periodOrder((int)$a['year'], (int)$a['month'], (int)$a['quarter'], $targetPeriodicity);
            $bOrder = periodOrder((int)$b['year'], (int)$b['month'], (int)$b['quarter'], $targetPeriodicity);
            if ($aOrder !== $bOrder) return $aOrder <=> $bOrder;
            return ((int)$a['ts']) <=> ((int)$b['ts']);
        });
        if (count($points) === 0) {
            throw new RuntimeException('No hay puntos disponibles en los ultimos 10 anos para la serie BanRep seleccionada.');
        }

        $indicatorId = (int)($indicator['id'] ?? 0);
        $existingMaxOrder = 0;
        $existingMap = [];
        $st = $db->prepare('SELECT periodo_anio,periodo_mes,periodo_trimestre,valor,periodo_orden FROM macro_indicadores_valores WHERE indicador_id=?');
        $st->bind_param('i', $indicatorId);
        $st->execute();
        $existingRows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        foreach ($existingRows as $er) {
            $y = (int)($er['periodo_anio'] ?? 0);
            $m = (int)($er['periodo_mes'] ?? 0);
            $q = (int)($er['periodo_trimestre'] ?? 0);
            $existingMap[$y . '|' . $m . '|' . $q] = (float)($er['valor'] ?? 0.0);
            $existingMaxOrder = max($existingMaxOrder, (int)($er['periodo_orden'] ?? 0));
        }

        $inserted = 0;
        $updated = 0;
        $unchanged = 0;
        $latestOrder = 0;
        $latestLabel = '';
        $sourceDetail = 'BanRep DataSerie (' . $seriesKey . ')';
        $obsText = 'Serie oficial BanRep consolidada por periodo';
        if ($modeChange) {
            $obsText = 'Decision/cambio de politica monetaria';
        } elseif ($modeQuarterlyQoq) {
            $obsText = 'Variacion trimestral calculada desde indice nominal BanRep';
            $sourceDetail = 'BanRep DataSerie (' . $seriesKey . ') qoq';
        }
        foreach ($points as $pt) {
            $year = (int)$pt['year'];
            $month = $targetPeriodicity === 'mensual' ? (int)$pt['month'] : null;
            $quarter = $targetPeriodicity === 'trimestral' ? (int)$pt['quarter'] : null;
            $value = (float)$pt['value'];
            $ts = (int)$pt['ts'];
            $order = periodOrder($year, $month, $quarter, $targetPeriodicity);
            if ($order > $latestOrder) {
                $latestOrder = $order;
                $latestLabel = periodLabel($year, $month, $quarter, $targetPeriodicity);
            }
            $k = $year . '|' . (string)($month ?? 0) . '|' . (string)($quarter ?? 0);
            $hasPrev = array_key_exists($k, $existingMap);
            if ($hasPrev && abs((float)$existingMap[$k] - $value) < 0.000001) {
                $unchanged++;
                continue;
            }
            upsertMacroValue(
                $db,
                $indicatorId,
                $targetPeriodicity,
                $year,
                $month,
                $quarter,
                $value,
                date('Y-m-d', $ts),
                $landingUrl,
                $sourceDetail,
                $obsText
            );
            if ($hasPrev) $updated++;
            else $inserted++;
        }

        return [
            'source_url_direct' => $landingUrl,
            'data_url' => $dataUrl,
            'inserted' => $inserted,
            'updated' => $updated,
            'unchanged' => $unchanged,
            'latest_label' => $latestLabel,
            'latest_order' => $latestOrder,
            'has_new_period' => $latestOrder > $existingMaxOrder,
        ];
    } finally {
        @unlink($cookieFile);
    }
}

function upsertMacroValue(
    mysqli $db,
    int $indicatorId,
    string $periodicity,
    int $year,
    ?int $month,
    ?int $quarter,
    float $value,
    ?string $dateRef,
    string $sourceUrl,
    string $sourceDetail,
    string $obs
): void {
    $monthSql = $month !== null ? (string)max(1, min(12, $month)) : '0';
    $quarterSql = $quarter !== null ? (string)max(1, min(4, $quarter)) : '0';
    if ($periodicity === 'anual') {
        $monthSql = '0';
        $quarterSql = '0';
    } elseif ($periodicity === 'mensual') {
        $quarterSql = '0';
    } else {
        $monthSql = '0';
    }
    $order = periodOrder($year, (int)$monthSql, (int)$quarterSql, $periodicity);
    $dateSql = 'NULL';
    $dateRef = trim((string)$dateRef);
    if ($dateRef !== '') {
        $safeDate = date('Y-m-d', strtotime($dateRef) ?: time());
        $dateSql = "'" . $db->real_escape_string($safeDate) . "'";
    }

    $sql = "INSERT INTO macro_indicadores_valores
            (indicador_id,periodo_anio,periodo_mes,periodo_trimestre,periodo_orden,valor,fecha_referencia,fuente_url,fuente_detalle,observaciones)
            VALUES (?,?,{$monthSql},{$quarterSql},?,?,{$dateSql},?,?,?)
            ON DUPLICATE KEY UPDATE
              periodo_orden=VALUES(periodo_orden),
              valor=VALUES(valor),
              fecha_referencia=VALUES(fecha_referencia),
              fuente_url=VALUES(fuente_url),
              fuente_detalle=VALUES(fuente_detalle),
              observado_en=NOW(),
              observaciones=VALUES(observaciones)";
    $st = $db->prepare($sql);
    $st->bind_param('iiidsss', $indicatorId, $year, $order, $value, $sourceUrl, $sourceDetail, $obs);
    $st->execute();
    $st->close();
}

function touchLatestIndicatorObserved(mysqli $db, int $indicatorId, ?string $sourceUrl = null): void
{
    if ($indicatorId <= 0) return;
    $sql = 'UPDATE macro_indicadores_valores SET observado_en=NOW()';
    $sourceUrl = trim((string)$sourceUrl);
    if ($sourceUrl !== '') {
        $sql .= ", fuente_url='" . $db->real_escape_string($sourceUrl) . "'";
    }
    $sql .= ' WHERE indicador_id=' . (int)$indicatorId . ' ORDER BY periodo_orden DESC, id DESC LIMIT 1';
    try {
        $db->query($sql);
    } catch (Throwable $e) {
        // Evita frenar la sincronizacion principal por fallo de heartbeat.
    }
}

function resolveSyncDirectUrl(array $indicator, array $sync = []): string
{
    foreach (['source_url_direct', 'xlsx_url', 'data_url', 'source_page'] as $k) {
        $v = trim((string)($sync[$k] ?? ''));
        if ($v !== '') return $v;
    }
    return trim((string)($indicator['fuente_url'] ?? ''));
}

function registerMacroSyncAttempt(
    mysqli $db,
    array $indicator,
    string $accion,
    string $estado,
    string $detalle,
    ?string $errorDetalle,
    ?string $sourceDirecta,
    ?string $latestPeriodo,
    int $inserted,
    int $updated,
    int $unchanged
): void {
    static $hasSyncLogTable = null;
    if ($hasSyncLogTable === null) $hasSyncLogTable = tableExists($db, 'macro_sync_log');
    if (!$hasSyncLogTable) return;
    $estado = strtolower(trim($estado));
    if (!in_array($estado, ['ok', 'warning', 'error'], true)) $estado = 'ok';

    $areaId = (int)($indicator['area_id'] ?? 0);
    $indicatorId = (int)($indicator['id'] ?? 0);
    $codigo = trim((string)($indicator['codigo'] ?? ''));
    $nombre = trim((string)($indicator['nombre'] ?? ''));
    $accion = trim($accion);
    if ($accion === '') $accion = 'sync';
    $detalle = trim($detalle);
    $errorDetalle = trim((string)$errorDetalle);
    if ($errorDetalle === '') $errorDetalle = null;
    $sourceConfig = trim((string)($indicator['fuente_url'] ?? ''));
    $sourceDirecta = trim((string)$sourceDirecta);
    if ($sourceDirecta === '') $sourceDirecta = null;
    $latestPeriodo = trim((string)$latestPeriodo);
    if ($latestPeriodo === '') $latestPeriodo = null;

    $st = $db->prepare(
        'INSERT INTO macro_sync_log
         (area_id,indicador_id,indicador_codigo,indicador_nombre,accion,estado,detalle,error_detalle,source_url_config,source_url_directa,latest_periodo,inserted_count,updated_count,unchanged_count,checked_at)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())'
    );
    if (!$st) return;
    $st->bind_param(
        'iisssssssssiii',
        $areaId,
        $indicatorId,
        $codigo,
        $nombre,
        $accion,
        $estado,
        $detalle,
        $errorDetalle,
        $sourceConfig,
        $sourceDirecta,
        $latestPeriodo,
        $inserted,
        $updated,
        $unchanged
    );
    $st->execute();
    $st->close();
}

function tableExists(mysqli $db, string $tableName): bool
{
    $tableName = trim($tableName);
    if ($tableName === '') return false;
    $safe = $db->real_escape_string($tableName);
    $rs = $db->query("SHOW TABLES LIKE '{$safe}'");
    if (!$rs) return false;
    $ok = $rs->num_rows > 0;
    $rs->close();
    return $ok;
}

function shortStayPolicyDefaults(): array
{
    return [
        'margen_entrar_min_pct' => 20.0,
        'margen_piloto_min_pct' => 8.0,
        'equilibrio_entrar_max_pct' => 60.0,
        'equilibrio_piloto_max_pct' => 75.0,
        'buffer_entrar_min_pp' => 8.0,
        'buffer_piloto_min_pp' => 3.0,
        'stress_tarifa_drop_pct' => 10.0,
        'stress_ocupacion_drop_pp' => 10.0,
        'stress_margen_min_pct' => 0.0,
        'notas' => '',
    ];
}

function normalizeShortStayPolicy(array $raw): array
{
    $d = shortStayPolicyDefaults();
    $margenEntrar = max(0.0, min(100.0, (float)($raw['margen_entrar_min_pct'] ?? $d['margen_entrar_min_pct'])));
    $margenPiloto = max(0.0, min(100.0, (float)($raw['margen_piloto_min_pct'] ?? $d['margen_piloto_min_pct'])));
    if ($margenPiloto > $margenEntrar) $margenPiloto = $margenEntrar;

    $equilibrioEntrar = max(0.0, min(100.0, (float)($raw['equilibrio_entrar_max_pct'] ?? $d['equilibrio_entrar_max_pct'])));
    $equilibrioPiloto = max(0.0, min(100.0, (float)($raw['equilibrio_piloto_max_pct'] ?? $d['equilibrio_piloto_max_pct'])));
    if ($equilibrioPiloto < $equilibrioEntrar) $equilibrioPiloto = $equilibrioEntrar;

    $bufferEntrar = max(-100.0, min(100.0, (float)($raw['buffer_entrar_min_pp'] ?? $d['buffer_entrar_min_pp'])));
    $bufferPiloto = max(-100.0, min(100.0, (float)($raw['buffer_piloto_min_pp'] ?? $d['buffer_piloto_min_pp'])));
    if ($bufferPiloto > $bufferEntrar) $bufferPiloto = $bufferEntrar;

    $stressTarifaDrop = max(0.0, min(90.0, (float)($raw['stress_tarifa_drop_pct'] ?? $d['stress_tarifa_drop_pct'])));
    $stressOccDrop = max(0.0, min(100.0, (float)($raw['stress_ocupacion_drop_pp'] ?? $d['stress_ocupacion_drop_pp'])));
    $stressMargenMin = max(-100.0, min(100.0, (float)($raw['stress_margen_min_pct'] ?? $d['stress_margen_min_pct'])));
    $notas = trim((string)($raw['notas'] ?? ''));

    return [
        'margen_entrar_min_pct' => $margenEntrar,
        'margen_piloto_min_pct' => $margenPiloto,
        'equilibrio_entrar_max_pct' => $equilibrioEntrar,
        'equilibrio_piloto_max_pct' => $equilibrioPiloto,
        'buffer_entrar_min_pp' => $bufferEntrar,
        'buffer_piloto_min_pp' => $bufferPiloto,
        'stress_tarifa_drop_pct' => $stressTarifaDrop,
        'stress_ocupacion_drop_pp' => $stressOccDrop,
        'stress_margen_min_pct' => $stressMargenMin,
        'notas' => $notas,
    ];
}

function fetchShortStayPolicy(mysqli $db, int $areaId): array
{
    $defaults = shortStayPolicyDefaults();
    if ($areaId <= 0 || !tableExists($db, 'macro_estancias_cortas_politica')) {
        return $defaults;
    }
    $st = $db->prepare('SELECT * FROM macro_estancias_cortas_politica WHERE area_id=? LIMIT 1');
    if (!$st) return $defaults;
    $st->bind_param('i', $areaId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if (!is_array($row)) return $defaults;
    return normalizeShortStayPolicy($row);
}

function shortStayTemplateMetrics(array $row, array $policy): array
{
    $policy = normalizeShortStayPolicy($policy);
    $tarifaNetaNoche = max(0.0, (float)($row['tarifa_neta_noche'] ?? 0.0));
    $ocupacionPct = max(0.0, min(100.0, (float)($row['ocupacion_esperada_pct'] ?? 0.0)));
    $costoFijoMensual = max(0.0, (float)($row['costo_fijo_mensual'] ?? 0.0));
    $costoVariablePct = max(0.0, min(100.0, (float)($row['costo_variable_pct'] ?? 0.0)));
    $comisionPct = max(0.0, min(100.0, (float)($row['comision_plataforma_pct'] ?? 0.0)));
    $nochesMes = max(1, min(31, (int)($row['noches_mes_base'] ?? 30)));

    $ocupadas = ($ocupacionPct / 100.0) * $nochesMes;
    $ingresoBruto = $tarifaNetaNoche * $ocupadas;
    $variableTotalPct = min(100.0, $costoVariablePct + $comisionPct);
    $costoVariable = $ingresoBruto * ($variableTotalPct / 100.0);
    $costoTotal = $costoFijoMensual + $costoVariable;
    $margenNeto = $ingresoBruto - $costoTotal;
    $margenNetoPct = $ingresoBruto > 0.000001 ? (($margenNeto / $ingresoBruto) * 100.0) : null;
    $contribucionNetaNoche = $tarifaNetaNoche * (1.0 - ($variableTotalPct / 100.0));
    $ocupacionEquilibrioPct = null;
    if ($contribucionNetaNoche > 0.000001 && $nochesMes > 0) {
        $ocupacionEquilibrioPct = ($costoFijoMensual / ($contribucionNetaNoche * $nochesMes)) * 100.0;
    }
    $bufferVsEquilibrio = $ocupacionEquilibrioPct !== null ? ($ocupacionPct - $ocupacionEquilibrioPct) : null;

    $stressTarifaNoche = $tarifaNetaNoche * (1.0 - ($policy['stress_tarifa_drop_pct'] / 100.0));
    if (!is_finite($stressTarifaNoche) || $stressTarifaNoche < 0.0) $stressTarifaNoche = 0.0;
    $stressOcupacionPct = max(0.0, $ocupacionPct - $policy['stress_ocupacion_drop_pp']);
    $stressNochesOcupadas = ($stressOcupacionPct / 100.0) * $nochesMes;
    $stressIngresoBruto = $stressTarifaNoche * $stressNochesOcupadas;
    $stressCostoVariable = $stressIngresoBruto * ($variableTotalPct / 100.0);
    $stressMargenNeto = $stressIngresoBruto - $costoFijoMensual - $stressCostoVariable;
    $stressMargenNetoPct = $stressIngresoBruto > 0.000001 ? (($stressMargenNeto / $stressIngresoBruto) * 100.0) : null;

    $decision = 'No entrar';
    $decisionTone = 'danger';
    $decisionRule = 'No cumple umbrales de politica de riesgo.';
    if ($margenNetoPct !== null && $ocupacionEquilibrioPct !== null && $bufferVsEquilibrio !== null && $stressMargenNetoPct !== null && $margenNeto > 0.0) {
        $passStress = $stressMargenNetoPct >= $policy['stress_margen_min_pct'];
        $passEnter = $margenNetoPct >= $policy['margen_entrar_min_pct']
            && $ocupacionEquilibrioPct <= $policy['equilibrio_entrar_max_pct']
            && $bufferVsEquilibrio >= $policy['buffer_entrar_min_pp']
            && $passStress;
        $passPilot = $margenNetoPct >= $policy['margen_piloto_min_pct']
            && $ocupacionEquilibrioPct <= $policy['equilibrio_piloto_max_pct']
            && $bufferVsEquilibrio >= $policy['buffer_piloto_min_pp']
            && $passStress;

        if ($passEnter) {
            $decision = 'Entrar';
            $decisionTone = 'success';
            $decisionRule = 'Cumple umbrales de margen, equilibrio, buffer y estres.';
        } elseif ($passPilot) {
            $decision = 'Piloto';
            $decisionTone = 'warning';
            $decisionRule = 'Cumple umbral minimo para piloto y validacion operativa.';
        } else {
            $failReasons = [];
            if ($margenNetoPct < $policy['margen_piloto_min_pct']) $failReasons[] = 'margen neto bajo';
            if ($ocupacionEquilibrioPct > $policy['equilibrio_piloto_max_pct']) $failReasons[] = 'equilibrio exigente';
            if ($bufferVsEquilibrio < $policy['buffer_piloto_min_pp']) $failReasons[] = 'buffer comercial corto';
            if (!$passStress) $failReasons[] = 'estres no resistente';
            if (count($failReasons) > 0) {
                $decisionRule = 'No cumple: ' . implode(', ', $failReasons) . '.';
            }
        }
    }

    return [
        'noches_ocupadas' => $ocupadas,
        'ingreso_bruto_mensual' => $ingresoBruto,
        'costo_variable_mensual' => $costoVariable,
        'costo_total_mensual' => $costoTotal,
        'margen_neto_mensual' => $margenNeto,
        'margen_neto_pct' => $margenNetoPct,
        'ocupacion_equilibrio_pct' => $ocupacionEquilibrioPct,
        'buffer_vs_equilibrio_pp' => $bufferVsEquilibrio,
        'stress_ingreso_bruto_mensual' => $stressIngresoBruto,
        'stress_margen_neto_mensual' => $stressMargenNeto,
        'stress_margen_neto_pct' => $stressMargenNetoPct,
        'stress_ocupacion_pct' => $stressOcupacionPct,
        'decision' => $decision,
        'decision_tone' => $decisionTone,
        'decision_rule' => $decisionRule,
        'variable_total_pct' => $variableTotalPct,
    ];
}

function fetchShortStayTemplateRows(mysqli $db, int $areaId, array $policy): array
{
    if (!tableExists($db, 'macro_estancias_cortas_plantilla')) return [];
    $st = $db->prepare(
        'SELECT * FROM macro_estancias_cortas_plantilla
         WHERE area_id=? AND activo=1
         ORDER BY orden_vis ASC, id DESC
         LIMIT 500'
    );
    if (!$st) return [];
    $st->bind_param('i', $areaId);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    foreach ($rows as &$row) {
        $row['_metrics'] = shortStayTemplateMetrics($row, $policy);
    }
    unset($row);
    return $rows;
}

function normalizeKey(string $value): string
{
    $value = trim($value);
    if ($value === '') return '';
    if (function_exists('iconv')) {
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        if (is_string($ascii) && $ascii !== '') $value = $ascii;
    }
    $value = mb_strtolower($value, 'UTF-8');
    $value = preg_replace('/[^a-z0-9]+/u', ' ', $value) ?? $value;
    return trim((string)(preg_replace('/\s+/u', ' ', $value) ?? $value));
}

function loadXlsxParserLib(): void
{
    if (function_exists('xlsxReadSheets')) return;
    if (!defined('MACRO_XLSX_READER_ALLOW_INCLUDE')) define('MACRO_XLSX_READER_ALLOW_INCLUDE', true);
    require_once __DIR__ . '/xlsx_reader.php';
}

function daneQuarterFromToken(string $token): int
{
    $token = strtoupper(trim($token));
    if ($token === 'I' || $token === '1' || $token === 'Q1' || $token === 'T1') return 1;
    if ($token === 'II' || $token === '2' || $token === 'Q2' || $token === 'T2') return 2;
    if ($token === 'III' || $token === '3' || $token === 'Q3' || $token === 'T3') return 3;
    if ($token === 'IV' || $token === '4' || $token === 'Q4' || $token === 'T4') return 4;
    return 0;
}

function urlExistsLight(string $url): bool
{
    $url = trim($url);
    if ($url === '') return false;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_NOBODY => false,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_USERAGENT => 'SKC-MacroUpdater/1.0',
            CURLOPT_RANGE => '0-0',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if (defined('CURLOPT_HTTP_VERSION') && defined('CURL_HTTP_VERSION_1_1')) {
            $opts[CURLOPT_HTTP_VERSION] = CURL_HTTP_VERSION_1_1;
        }
        if (defined('CURLOPT_IPRESOLVE') && defined('CURL_IPRESOLVE_V4')) {
            $opts[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ($code >= 200 && $code < 400) && is_string($body);
    }
    $ctx = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 12, 'header' => "User-Agent: SKC-MacroUpdater/1.0\r\nRange: bytes=0-0\r\n"]]);
    $h = @get_headers($url, true, $ctx);
    if (!is_array($h) || count($h) === 0) return false;
    $first = is_string($h[0] ?? null) ? (string)$h[0] : '';
    return preg_match('/\s(20\d|30\d)\s/', $first) === 1;
}

function scoreDanePibXlsxLink(string $url): int
{
    $path = (string)(parse_url($url, PHP_URL_PATH) ?? $url);
    $base = basename($path);
    $norm = strtolower($path);
    $score = 0;
    if (str_contains($norm, '/files/operaciones/pib/')) $score += 100000;
    if (preg_match('/produccionconstantes|produccion_constantes/i', $base) !== 1) return -1;
    $score += 10000;

    $year = 0;
    $quarter = 0;
    if (preg_match('/(I{1,3}|IV)trim(20\d{2})/i', $base, $m) === 1) {
        $quarter = daneQuarterFromToken((string)$m[1]);
        $year = (int)$m[2];
    } elseif (preg_match('/(?:_|-)(I{1,3}|IV)(?:_|-)(20\d{2})/i', $base, $m2) === 1) {
        $quarter = daneQuarterFromToken((string)$m2[1]);
        $year = (int)$m2[2];
    } elseif (preg_match('/(20\d{2}).*(I{1,3}|IV)/i', $base, $m3) === 1) {
        $year = (int)$m3[1];
        $quarter = daneQuarterFromToken((string)$m3[2]);
    } elseif (preg_match('/(20\d{2})/i', $base, $m4) === 1) {
        $year = (int)$m4[1];
    }
    if ($year > 0) $score += ($year * 10) + max(0, $quarter);
    return $score;
}

function resolveDanePibXlsxUrl(string $sourceUrl): array
{
    $sourceUrl = trim($sourceUrl);
    if ($sourceUrl === '') {
        $sourceUrl = 'https://www.dane.gov.co/index.php/estadisticas-por-tema/cuentas-nacionales/cuentas-nacionales-trimestrales';
    }
    if (preg_match('/\.xlsx(?:\?|$)/i', $sourceUrl) === 1) {
        return ['xlsx_url' => $sourceUrl, 'source_page' => $sourceUrl];
    }

    $pages = [$sourceUrl];
    $pages[] = 'https://www.dane.gov.co/index.php/estadisticas-por-tema/cuentas-nacionales/cuentas-nacionales-trimestrales/pib-informacion-tecnica';
    $pages[] = 'https://www.dane.gov.co/index.php/estadisticas-por-tema/cuentas-nacionales/cuentas-nacionales-trimestrales/historicos-producto-interno-bruto-pib';
    $pages = array_values(array_unique(array_filter(array_map('trim', $pages), static fn(string $u): bool => $u !== '')));

    $best = '';
    $bestScore = -1;
    $bestPage = $sourceUrl;
    foreach ($pages as $pageUrl) {
        try {
            $html = remoteFetch($pageUrl);
        } catch (Throwable $e) {
            continue;
        }
        $htmlNorm = str_replace(['\\/', '\u002F'], '/', $html);
        preg_match_all('/(?:https?:\/\/(?:www\.)?dane\.gov\.co)?\/files\/[^"\'\s>]+\.xlsx/i', $htmlNorm, $m);
        $rawLinks = array_values(array_unique($m[0] ?? []));
        foreach ($rawLinks as $rawLink) {
            $link = str_starts_with($rawLink, 'http') ? $rawLink : ('https://www.dane.gov.co' . $rawLink);
            $score = scoreDanePibXlsxLink($link);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $link;
                $bestPage = $pageUrl;
            }
        }
    }
    if ($best !== '') {
        return ['xlsx_url' => $best, 'source_page' => $bestPage];
    }

    // Fallback: probar rutas directas recientes si la pagina no expone el link en HTML.
    $roman = [4 => 'IV', 3 => 'III', 2 => 'II', 1 => 'I'];
    $yearNow = (int)date('Y');
    $candidates = [];
    for ($y = $yearNow; $y >= $yearNow - 5; $y--) {
        for ($q = 4; $q >= 1; $q--) {
            $candidates[] = 'https://www.dane.gov.co/files/operaciones/PIB/anex-ProduccionConstantes-' . $roman[$q] . 'trim' . $y . '.xlsx';
        }
    }
    foreach ($candidates as $cand) {
        if (urlExistsLight($cand)) {
            return ['xlsx_url' => $cand, 'source_page' => $sourceUrl];
        }
    }
    throw new RuntimeException('No se encontro enlace XLSX de anexo de produccion en DANE.');
}

function scoreDaneIpvnXlsxLink(string $url): int
{
    $path = (string)(parse_url($url, PHP_URL_PATH) ?? $url);
    $norm = strtolower($path);
    $base = basename($path);
    if (!str_contains($norm, '/ipvn/')) return -1;
    if (preg_match('/\.xlsx$/i', $base) !== 1) return -1;
    if (!str_contains(strtolower($base), 'anex')) return -1;

    $score = 10000;
    if (str_contains($norm, '/files/operaciones/ipvn/')) $score += 100000;
    if (str_contains($norm, '/files/investigaciones/boletines/ipvn/')) $score += 50000;

    $year = 0;
    $quarter = 0;
    if (preg_match('/(I{1,3}|IV)\s*trim(?:estre)?\s*(\d{2,4})/i', $base, $m) === 1) {
        $quarter = daneQuarterFromToken((string)$m[1]);
        $year = (int)$m[2];
    } elseif (preg_match('/(\d{2,4}).*(I{1,3}|IV)/i', $base, $m2) === 1) {
        $year = (int)$m2[1];
        $quarter = daneQuarterFromToken((string)$m2[2]);
    }
    if ($year > 0 && $year < 100) {
        $year += 2000;
    }
    if ($year >= 2000) $score += ($year * 10) + max(0, $quarter);
    return $score;
}

function resolveDaneIpvnXlsxUrl(string $sourceUrl): array
{
    $sourceUrl = trim($sourceUrl);
    if ($sourceUrl === '') {
        $sourceUrl = 'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-precios-de-vivienda-nueva-ipvn/indice-de-precios-de-vivienda-nueva';
    }
    if (preg_match('/\.xlsx(?:\?|$)/i', $sourceUrl) === 1) {
        return ['xlsx_url' => $sourceUrl, 'source_page' => $sourceUrl];
    }

    $pages = [$sourceUrl];
    $pages[] = 'https://www.dane.gov.co/index.php/estadisticas-por-tema/precios-y-costos/indice-de-precios-de-la-vivienda-nueva-ipvn';
    $pages[] = 'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-precios-de-vivienda-nueva-ipvn/indice-de-precios-de-vivienda-nueva';
    $pages = array_values(array_unique(array_filter(array_map('trim', $pages), static fn(string $u): bool => $u !== '')));

    $best = '';
    $bestScore = -1;
    $bestPage = $sourceUrl;
    foreach ($pages as $pageUrl) {
        try {
            $html = remoteFetch($pageUrl);
        } catch (Throwable $e) {
            continue;
        }
        $htmlNorm = str_replace(['\\/', '\u002F'], '/', $html);
        preg_match_all('/(?:https?:\/\/(?:www\.)?dane\.gov\.co)?\/files\/[^"\'\s>]+\.xlsx/i', $htmlNorm, $m);
        $rawLinks = array_values(array_unique($m[0] ?? []));
        foreach ($rawLinks as $rawLink) {
            $link = str_starts_with($rawLink, 'http') ? $rawLink : ('https://www.dane.gov.co' . $rawLink);
            $score = scoreDaneIpvnXlsxLink($link);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $link;
                $bestPage = $pageUrl;
            }
        }
    }
    if ($best !== '') {
        return ['xlsx_url' => $best, 'source_page' => $bestPage];
    }

    $roman = [4 => 'IV', 3 => 'III', 2 => 'II', 1 => 'I'];
    $yearNow = (int)date('Y');
    for ($y = $yearNow; $y >= $yearNow - 5; $y--) {
        for ($q = 4; $q >= 1; $q--) {
            $cand = 'https://www.dane.gov.co/files/operaciones/IPVN/anex-IPVN-' . $roman[$q] . 'trim' . $y . '.xlsx';
            if (urlExistsLight($cand)) {
                return ['xlsx_url' => $cand, 'source_page' => $sourceUrl];
            }
        }
    }
    throw new RuntimeException('No se encontro enlace XLSX de anexo IPVN en DANE.');
}

function parseDaneIpvnQuarterlyVariation(string $xlsxBinary): array
{
    loadXlsxParserLib();
    $tmpFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dane_ipvn_' . bin2hex(random_bytes(8)) . '.xlsx';
    file_put_contents($tmpFile, $xlsxBinary);
    try {
        $book = xlsxReadSheets($tmpFile);
    } finally {
        @unlink($tmpFile);
    }
    if (!is_array($book) || count($book) === 0) {
        throw new RuntimeException('El anexo IPVN no contiene hojas legibles.');
    }

    $rows = null;
    foreach ($book as $sheetName => $sheetRows) {
        $norm = normalizeKey((string)$sheetName);
        if (str_contains($norm, 'total y destinos')) {
            $rows = $sheetRows;
            break;
        }
    }
    if (!is_array($rows) && isset($book['TOTAL Y DESTINOS']) && is_array($book['TOTAL Y DESTINOS'])) {
        $rows = $book['TOTAL Y DESTINOS'];
    }
    if (!is_array($rows)) {
        $allSheets = array_values($book);
        $rows = is_array($allSheets[1] ?? null) ? $allSheets[1] : null;
    }
    if (!is_array($rows)) {
        throw new RuntimeException('No se encontro la hoja de variacion total en anexo IPVN.');
    }

    $points = [];
    $currentYear = 0;
    foreach ($rows as $rowNum => $row) {
        if (!is_array($row)) continue;
        $yearRaw = trim((string)($row[1] ?? ''));
        if (preg_match('/^(?:19|20)\d{2}$/', $yearRaw) === 1) {
            $currentYear = (int)$yearRaw;
        }
        if ($currentYear <= 0) continue;

        $quarter = daneQuarterFromToken((string)($row[2] ?? ''));
        if ($quarter < 1 || $quarter > 4) continue;

        $value = parseFloatLoose((string)($row[3] ?? ''));
        if ($value === null || !is_finite($value)) continue;
        if (abs($value) > 40.0) continue;

        $key = $currentYear . '|' . $quarter;
        $points[$key] = [
            'year' => $currentYear,
            'quarter' => $quarter,
            'value' => (float)$value,
            'row' => (int)$rowNum,
        ];
    }
    if (count($points) < 12) {
        throw new RuntimeException('No se pudo construir la serie trimestral IPVN desde el anexo.');
    }

    $list = array_values($points);
    usort($list, static function (array $a, array $b): int {
        $oa = ((int)$a['year'] * 10) + (int)$a['quarter'];
        $ob = ((int)$b['year'] * 10) + (int)$b['quarter'];
        if ($oa !== $ob) return $oa <=> $ob;
        return ((int)$a['row']) <=> ((int)$b['row']);
    });
    return $list;
}

function ipvnScopeCodeFromMunicipioName(string $rawName): ?string
{
    $rawName = trim($rawName);
    if ($rawName === '') return null;
    $rawName = preg_replace('/\s*\d+\s*$/', '', $rawName) ?? $rawName;
    $norm = normalizeKey($rawName);
    if ($norm === '') return null;

    $aliases = [
        'cartagena' => 'CARTAGENA',
        'barranquilla' => 'BARRANQUILLA',
        'bogota' => 'BOGOTA',
        'medellin' => 'MEDELLIN',
        'cali' => 'CALI',
        'bucaramanga' => 'BUCARAMANGA',
        'cucuta' => 'CUCUTA',
        'pereira' => 'PEREIRA',
        'armenia' => 'ARMENIA',
        'manizales' => 'MANIZALES',
        'neiva' => 'NEIVA',
        'villavicencio' => 'VILLAVICENCIO',
        'pasto' => 'PASTO',
        'ibague' => 'IBAGUE',
        'popayan' => 'POPAYAN',
        'santa marta' => 'SANTAMARTA',
        'santamarta' => 'SANTAMARTA',
        'monteria' => 'MONTERIA',
    ];
    foreach ($aliases as $needle => $code) {
        if ($norm === $needle || str_contains($norm, $needle)) {
            return $code;
        }
    }
    return null;
}

function resolveDaneIpvnQ4XlsxUrlByYear(int $year): ?string
{
    if ($year < 2000 || $year > 2100) return null;
    $yy = substr((string)$year, -2);
    $candidates = [
        'https://www.dane.gov.co/files/operaciones/IPVN/anex-IPVN-IVtrim' . $year . '.xlsx',
        'https://www.dane.gov.co/files/investigaciones/boletines/ipvn/anex_ipvn_IVtrim' . $yy . '.xlsx',
        'https://www.dane.gov.co/files/investigaciones/boletines/ipvn/anex_ipvn_IVtrim' . $year . '.xlsx',
    ];
    foreach ($candidates as $url) {
        if (urlExistsLight($url)) return $url;
    }
    return null;
}

function parseDaneIpvnMunicipioAnnualRows(string $xlsxBinary, int $year): array
{
    loadXlsxParserLib();
    $tmpFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dane_ipvn_city_' . bin2hex(random_bytes(8)) . '.xlsx';
    file_put_contents($tmpFile, $xlsxBinary);
    try {
        $book = xlsxReadSheets($tmpFile);
    } finally {
        @unlink($tmpFile);
    }
    if (!is_array($book) || count($book) === 0) return [];

    $rows = null;
    if (isset($book['MUNICIPIO - ESTRATO']) && is_array($book['MUNICIPIO - ESTRATO'])) {
        $rows = $book['MUNICIPIO - ESTRATO'];
    } else {
        foreach ($book as $sheetName => $sheetRows) {
            if (!is_array($sheetRows)) continue;
            $norm = normalizeKey((string)$sheetName);
            if (str_contains($norm, 'municipio') && str_contains($norm, 'estrato')) {
                $rows = $sheetRows;
                break;
            }
        }
    }
    if (!is_array($rows)) return [];

    $scopeCatalog = cityBenchmarkScopesForIndicator('IPVN');
    $outByScope = [];
    foreach ($rows as $row) {
        if (!is_array($row)) continue;
        $cityRaw = trim((string)($row[1] ?? ''));
        if ($cityRaw === '') continue;
        $cityNorm = normalizeKey($cityRaw);
        if (
            $cityNorm === ''
            || str_starts_with($cityNorm, 'fuente')
            || str_starts_with($cityNorm, 'nota')
            || str_starts_with($cityNorm, 'municipios')
            || str_contains($cityNorm, 'actualizado')
        ) {
            continue;
        }
        $scopeCode = ipvnScopeCodeFromMunicipioName($cityRaw);
        if ($scopeCode === null) continue;

        // En hoja "MUNICIPIO - ESTRATO", columna 14 = variacion anual "Total municipio".
        $value = parseFloatLoose((string)($row[14] ?? ''));
        if ($value === null || !is_finite($value)) continue;
        if (abs((float)$value) > 120.0) continue;

        $scopeName = (string)($scopeCatalog[$scopeCode] ?? trim($cityRaw));
        $outByScope[$scopeCode] = [
            'periodo_anio' => $year,
            'scope_code' => $scopeCode,
            'scope_nombre' => $scopeName,
            'valor' => (float)$value,
            'observaciones' => 'IPVN anual por ciudad (MUNICIPIO - ESTRATO, total municipio).',
        ];
    }
    return array_values($outByScope);
}

function syncDaneIpvnCityAnnualBenchmark(mysqli $db, array $indicator, int $yearsWindow = 5): array
{
    $indicatorId = (int)($indicator['id'] ?? 0);
    if ($indicatorId <= 0 || !tableExists($db, 'macro_accesibilidad_ciudad_anual')) {
        return [
            'benchmark_rows' => 0,
            'benchmark_years' => 0,
            'benchmark_scopes' => 0,
            'benchmark_last_url' => '',
            'benchmark_errors' => '',
        ];
    }

    $yearsWindow = max(2, min(10, $yearsWindow));
    $currentYear = (int)date('Y');
    $startYear = $currentYear - ($yearsWindow - 1);

    $stDel = $db->prepare('DELETE FROM macro_accesibilidad_ciudad_anual WHERE indicador_id=? AND periodo_anio>=?');
    if ($stDel) {
        $stDel->bind_param('ii', $indicatorId, $startYear);
        $stDel->execute();
        $stDel->close();
    }

    $stUpsert = $db->prepare(
        "INSERT INTO macro_accesibilidad_ciudad_anual
         (indicador_id,periodo_anio,scope_code,scope_nombre,valor,observaciones)
         VALUES (?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE
           scope_nombre=VALUES(scope_nombre),
           valor=VALUES(valor),
           observaciones=VALUES(observaciones),
           updated_at=CURRENT_TIMESTAMP"
    );
    if (!$stUpsert) {
        return [
            'benchmark_rows' => 0,
            'benchmark_years' => 0,
            'benchmark_scopes' => 0,
            'benchmark_last_url' => '',
            'benchmark_errors' => 'No se pudo preparar upsert de comparativo por ciudades.',
        ];
    }

    $rowsCount = 0;
    $yearsLoaded = [];
    $scopesLoaded = [];
    $lastUrl = '';
    $errors = [];
    try {
        for ($year = $startYear; $year <= $currentYear; $year++) {
            $url = resolveDaneIpvnQ4XlsxUrlByYear($year);
            if ($url === null || $url === '') continue;
            $lastUrl = $url;
            try {
                $xlsxRaw = remoteFetchLarge($url, 120);
                $cityRows = parseDaneIpvnMunicipioAnnualRows($xlsxRaw, $year);
                if (count($cityRows) === 0) continue;
                foreach ($cityRows as $r) {
                    $yy = (int)($r['periodo_anio'] ?? 0);
                    $sc = (string)($r['scope_code'] ?? '');
                    $sn = (string)($r['scope_nombre'] ?? '');
                    $vv = (float)($r['valor'] ?? 0.0);
                    $oo = (string)($r['observaciones'] ?? '');
                    if ($yy < $startYear || $yy > ($currentYear + 1) || $sc === '' || !is_finite($vv)) continue;
                    $stUpsert->bind_param('iissds', $indicatorId, $yy, $sc, $sn, $vv, $oo);
                    $stUpsert->execute();
                    $rowsCount++;
                    $yearsLoaded[$yy] = true;
                    $scopesLoaded[$sc] = true;
                }
            } catch (Throwable $e) {
                if (count($errors) < 3) $errors[] = $year . ': ' . $e->getMessage();
            }
        }
    } finally {
        $stUpsert->close();
    }

    return [
        'benchmark_rows' => $rowsCount,
        'benchmark_years' => count($yearsLoaded),
        'benchmark_scopes' => count($scopesLoaded),
        'benchmark_last_url' => $lastUrl,
        'benchmark_errors' => implode(' | ', $errors),
    ];
}

function syncDaneIpvnIndicator(mysqli $db, array $indicator): array
{
    $resolved = resolveDaneIpvnXlsxUrl((string)($indicator['fuente_url'] ?? ''));
    $xlsxUrl = (string)$resolved['xlsx_url'];
    $xlsxRaw = remoteFetch($xlsxUrl);
    $points = parseDaneIpvnQuarterlyVariation($xlsxRaw);

    $cutYear = (int)date('Y') - 10;
    $points = array_values(array_filter(
        $points,
        static fn(array $p): bool => (int)($p['year'] ?? 0) >= $cutYear
    ));
    if (count($points) === 0) {
        throw new RuntimeException('La serie IPVN no tiene puntos en los ultimos 10 anos.');
    }

    $indicatorId = (int)($indicator['id'] ?? 0);
    $existingMaxOrder = 0;
    $existingRows = [];
    $st = $db->prepare('SELECT periodo_anio,periodo_trimestre,valor,periodo_orden FROM macro_indicadores_valores WHERE indicador_id=?');
    $st->bind_param('i', $indicatorId);
    $st->execute();
    $existingRows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $existingMap = [];
    foreach ($existingRows as $er) {
        $y = (int)($er['periodo_anio'] ?? 0);
        $q = (int)($er['periodo_trimestre'] ?? 0);
        if ($y <= 0 || $q < 1 || $q > 4) continue;
        $k = $y . '|' . $q;
        $existingMap[$k] = (float)($er['valor'] ?? 0.0);
        $existingMaxOrder = max($existingMaxOrder, (int)($er['periodo_orden'] ?? 0));
    }

    $inserted = 0;
    $updated = 0;
    $unchanged = 0;
    $latestOrder = 0;
    $latestLabel = '';
    foreach ($points as $pt) {
        $year = (int)$pt['year'];
        $quarter = (int)$pt['quarter'];
        $value = (float)$pt['value'];
        $order = ($year * 10) + $quarter;
        if ($order > $latestOrder) {
            $latestOrder = $order;
            $latestLabel = sprintf('%04d T%d', $year, $quarter);
        }
        $key = $year . '|' . $quarter;
        $hasPrev = array_key_exists($key, $existingMap);
        if ($hasPrev && abs((float)$existingMap[$key] - $value) < 0.000001) {
            $unchanged++;
            continue;
        }
        upsertMacroValue(
            $db,
            $indicatorId,
            'trimestral',
            $year,
            null,
            $quarter,
            $value,
            sprintf('%04d-%02d-01', $year, (($quarter - 1) * 3) + 1),
            $xlsxUrl,
            'DANE IPVN anexo oficial',
            'Variacion trimestral total IPVN'
        );
        if ($hasPrev) $updated++;
        else $inserted++;
    }

    $citySync = syncDaneIpvnCityAnnualBenchmark($db, $indicator, 6);

    return array_merge([
        'xlsx_url' => $xlsxUrl,
        'source_page' => (string)$resolved['source_page'],
        'inserted' => $inserted,
        'updated' => $updated,
        'unchanged' => $unchanged,
        'latest_label' => $latestLabel,
        'has_new_period' => $latestOrder > $existingMaxOrder,
        'latest_order' => $latestOrder,
        'source_url_direct' => $xlsxUrl,
    ], $citySync);
}

function ipcCityBenchmarkScopeCodeByDaneCityCode(string $rawCode): ?string
{
    $digits = preg_replace('/\D+/', '', $rawCode) ?? '';
    if ($digits === '') return null;
    $map = [
        '13001' => 'CARTAGENA',
        '08001' => 'BARRANQUILLA',
        '23001' => 'MONTERIA',
        '11001' => 'BOGOTA',
        '05001' => 'MEDELLIN',
        '76001' => 'CALI',
        '68001' => 'BUCARAMANGA',
        '54001' => 'CUCUTA',
        '66001' => 'PEREIRA',
        '63001' => 'ARMENIA',
        '17001' => 'MANIZALES',
        '41001' => 'NEIVA',
        '50001' => 'VILLAVICENCIO',
        '52001' => 'PASTO',
        '73001' => 'IBAGUE',
        '19001' => 'POPAYAN',
        '47001' => 'SANTAMARTA',
        '99999' => 'NACIONAL',
    ];
    return $map[$digits] ?? null;
}

function resolveDaneIpcCityAnnualXlsxUrlByYear(int $year): ?string
{
    if ($year < 2009 || $year > 2100) return null;
    $opsDic = 'https://www.dane.gov.co/files/operaciones/IPC/dic' . $year . '/anex-IPC-CiudadesAnuales-dic' . $year . '.xlsx';
    if (urlExistsLight($opsDic)) return $opsDic;

    $yy = substr((string)$year, -2);
    $legacyDic = 'https://www.dane.gov.co/files/investigaciones/boletines/ipc/anexo_ipc_dic' . $yy . '.xlsx';
    if (urlExistsLight($legacyDic)) return $legacyDic;
    return null;
}

function parseDaneIpcCityAnnualRows(string $xlsxBinary, int $year): array
{
    loadXlsxParserLib();
    $tmpFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dane_ipc_city_' . bin2hex(random_bytes(8)) . '.xlsx';
    file_put_contents($tmpFile, $xlsxBinary);
    try {
        $book = xlsxReadSheets($tmpFile);
    } finally {
        @unlink($tmpFile);
    }
    if (!is_array($book) || count($book) === 0) return [];

    $scopeCatalog = executiveCityBenchmarkScopes();
    $outByScope = [];

    $parseRowsFromAnuales = static function (array $rows) use ($scopeCatalog, $year, &$outByScope): void {
        $headerRow = -1;
        $codeCol = -1;
        $cityCol = -1;
        $decCol = -1;
        foreach ($rows as $idx => $row) {
            if (!is_array($row)) continue;
            foreach ($row as $col => $cell) {
                $norm = normalizeKey((string)$cell);
                if ($norm === '') continue;
                if ($codeCol < 0 && (str_contains($norm, 'codigo ciudad') || ($norm === 'codigo' || $norm === 'codigo ciudad'))) {
                    $codeCol = (int)$col;
                }
                if ($cityCol < 0 && ($norm === 'ciudad' || str_contains($norm, 'ciudad'))) {
                    $cityCol = (int)$col;
                }
                if ($decCol < 0 && str_contains($norm, 'diciembre')) {
                    $decCol = (int)$col;
                }
            }
            if ($codeCol >= 0 && $cityCol >= 0 && $decCol >= 0) {
                $headerRow = (int)$idx;
                break;
            }
        }
        if ($headerRow < 0 || $cityCol < 0 || $decCol < 0) return;

        for ($i = $headerRow + 1; $i < count($rows); $i++) {
            $row = $rows[$i];
            if (!is_array($row)) continue;
            $rawCode = trim((string)($row[$codeCol] ?? ''));
            $rawCity = trim((string)($row[$cityCol] ?? ''));
            if ($rawCode === '' && $rawCity === '') continue;

            $cityNorm = normalizeKey($rawCity);
            if ($cityNorm !== '' && (str_starts_with($cityNorm, 'fuente') || str_starts_with($cityNorm, 'nota'))) {
                break;
            }

            $scopeCode = ipcCityBenchmarkScopeCodeByDaneCityCode($rawCode);
            if ($scopeCode === null) {
                if ($cityNorm === 'ipc total' || $cityNorm === 'total ipc' || str_contains($cityNorm, 'total ipc')) {
                    $scopeCode = 'NACIONAL';
                } else {
                    $scopeCode = cityScopeCodeFromText($rawCity, $scopeCatalog);
                }
            }
            if ($scopeCode === null || !isset($scopeCatalog[$scopeCode])) continue;

            $value = parseFloatLoose((string)($row[$decCol] ?? ''));
            if ($value === null || !is_finite($value)) continue;
            if (abs((float)$value) > 120.0) continue;

            $outByScope[$scopeCode] = [
                'periodo_anio' => $year,
                'scope_code' => $scopeCode,
                'scope_nombre' => (string)$scopeCatalog[$scopeCode],
                'valor' => (float)$value,
                'observaciones' => 'IPC variacion anual por ciudad (DANE, diciembre).',
            ];
        }
    };

    $parseRowsFromLegacy = static function (array $rows) use ($scopeCatalog, $year, &$outByScope): void {
        $headerRow = -1;
        $cityCol = -1;
        $totalCol = -1;
        foreach ($rows as $idx => $row) {
            if (!is_array($row)) continue;
            $tmpCityCol = -1;
            foreach ($row as $col => $cell) {
                $norm = normalizeKey((string)$cell);
                if ($norm === '') continue;
                if ($tmpCityCol < 0 && ($norm === 'ciudades' || str_contains($norm, 'ciudades'))) {
                    $tmpCityCol = (int)$col;
                }
            }
            if ($tmpCityCol < 0) continue;
            $tmpTotalCol = -1;
            foreach ($row as $col => $cell) {
                $norm = normalizeKey((string)$cell);
                if ($norm === 'total' || str_starts_with($norm, 'total ')) {
                    $tmpTotalCol = (int)$col;
                }
            }
            if ($tmpTotalCol > $tmpCityCol) {
                $headerRow = (int)$idx;
                $cityCol = $tmpCityCol;
                $totalCol = $tmpTotalCol;
                break;
            }
        }
        if ($headerRow < 0 || $cityCol < 0 || $totalCol < 0) return;

        for ($i = $headerRow + 1; $i < count($rows); $i++) {
            $row = $rows[$i];
            if (!is_array($row)) continue;
            $rawCity = trim((string)($row[$cityCol] ?? ''));
            if ($rawCity === '') continue;
            $cityNorm = normalizeKey($rawCity);
            if ($cityNorm === '') continue;
            if (str_starts_with($cityNorm, 'fuente') || str_starts_with($cityNorm, 'nota')) break;

            $scopeCode = null;
            if ($cityNorm === 'ipc total' || $cityNorm === 'total ipc' || str_contains($cityNorm, 'total ipc')) {
                $scopeCode = 'NACIONAL';
            } else {
                $scopeCode = cityScopeCodeFromText($rawCity, $scopeCatalog);
            }
            if ($scopeCode === null || !isset($scopeCatalog[$scopeCode])) continue;

            $value = parseFloatLoose((string)($row[$totalCol] ?? ''));
            if ($value === null || !is_finite($value)) continue;
            if (abs((float)$value) > 120.0) continue;

            $outByScope[$scopeCode] = [
                'periodo_anio' => $year,
                'scope_code' => $scopeCode,
                'scope_nombre' => (string)$scopeCatalog[$scopeCode],
                'valor' => (float)$value,
                'observaciones' => 'IPC variacion anual por ciudad (DANE, corte diciembre).',
            ];
        }
    };

    foreach ($book as $sheetName => $rows) {
        if (!is_array($rows)) continue;
        $norm = normalizeKey((string)$sheetName);
        if (str_contains($norm, 'anuales') || str_contains($norm, 'variacion anual')) {
            $parseRowsFromAnuales($rows);
            if (count($outByScope) > 0) break;
        }
    }
    if (count($outByScope) === 0) {
        foreach ($book as $rows) {
            if (!is_array($rows)) continue;
            $parseRowsFromLegacy($rows);
            if (count($outByScope) > 0) break;
        }
    }

    return array_values($outByScope);
}

function syncDaneIpcCityAnnualBenchmark(mysqli $db, array $indicator, int $yearsWindow = 8): array
{
    $indicatorId = (int)($indicator['id'] ?? 0);
    if ($indicatorId <= 0 || !tableExists($db, 'macro_accesibilidad_ciudad_anual')) {
        return [
            'benchmark_rows' => 0,
            'benchmark_years' => 0,
            'benchmark_scopes' => 0,
            'benchmark_last_url' => '',
            'benchmark_errors' => '',
        ];
    }

    $yearsWindow = max(4, min(12, $yearsWindow));
    $currentYear = (int)date('Y');
    $startYear = $currentYear - ($yearsWindow - 1);

    $stDel = $db->prepare('DELETE FROM macro_accesibilidad_ciudad_anual WHERE indicador_id=? AND periodo_anio>=?');
    if ($stDel) {
        $stDel->bind_param('ii', $indicatorId, $startYear);
        $stDel->execute();
        $stDel->close();
    }

    $stUpsert = $db->prepare(
        "INSERT INTO macro_accesibilidad_ciudad_anual
         (indicador_id,periodo_anio,scope_code,scope_nombre,valor,observaciones)
         VALUES (?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE
           scope_nombre=VALUES(scope_nombre),
           valor=VALUES(valor),
           observaciones=VALUES(observaciones),
           updated_at=CURRENT_TIMESTAMP"
    );
    if (!$stUpsert) {
        return [
            'benchmark_rows' => 0,
            'benchmark_years' => 0,
            'benchmark_scopes' => 0,
            'benchmark_last_url' => '',
            'benchmark_errors' => 'No se pudo preparar upsert de comparativo IPC por ciudades.',
        ];
    }

    $rowsCount = 0;
    $yearsLoaded = [];
    $scopesLoaded = [];
    $lastUrl = '';
    $errors = [];
    try {
        for ($year = $startYear; $year <= $currentYear; $year++) {
            $url = resolveDaneIpcCityAnnualXlsxUrlByYear($year);
            if ($url === null || $url === '') continue;
            $lastUrl = $url;
            try {
                $xlsxRaw = remoteFetchLarge($url, 120);
                $rows = parseDaneIpcCityAnnualRows($xlsxRaw, $year);
                if (count($rows) === 0) continue;
                foreach ($rows as $r) {
                    $yy = (int)($r['periodo_anio'] ?? 0);
                    $sc = (string)($r['scope_code'] ?? '');
                    $sn = (string)($r['scope_nombre'] ?? '');
                    $vv = (float)($r['valor'] ?? 0.0);
                    $oo = (string)($r['observaciones'] ?? '');
                    if ($yy < $startYear || $yy > ($currentYear + 1) || $sc === '' || !is_finite($vv)) continue;
                    $stUpsert->bind_param('iissds', $indicatorId, $yy, $sc, $sn, $vv, $oo);
                    $stUpsert->execute();
                    $rowsCount++;
                    $yearsLoaded[$yy] = true;
                    $scopesLoaded[$sc] = true;
                }
            } catch (Throwable $e) {
                if (count($errors) < 4) $errors[] = $year . ': ' . $e->getMessage();
            }
        }
    } finally {
        $stUpsert->close();
    }

    return [
        'benchmark_rows' => $rowsCount,
        'benchmark_years' => count($yearsLoaded),
        'benchmark_scopes' => count($scopesLoaded),
        'benchmark_last_url' => $lastUrl,
        'benchmark_errors' => implode(' | ', $errors),
    ];
}

function resolveDanePmGiniXlsxUrlByYear(int $year): ?string
{
    if ($year < 2008 || $year > 2100) return null;
    $candidates = [
        'https://www.dane.gov.co/files/operaciones/PM/anex-PM-TotalNacional-' . $year . '.xlsx',
        'https://www.dane.gov.co/files/operaciones/pm/anex-PM-TotalNacional-' . $year . '.xlsx',
        'https://www.dane.gov.co/files/operaciones/PM/anex-PM-TotalNacional-' . $year . '.XLSX',
    ];
    foreach ($candidates as $url) {
        if (urlExistsLight($url)) return $url;
    }
    return null;
}

function xlsxRowCellTextByCol1(array $row, int $col1): string
{
    if ($col1 < 1) return '';
    if (array_key_exists($col1, $row)) return trim((string)$row[$col1]);
    $zero = $col1 - 1;
    if ($zero >= 0 && array_key_exists($zero, $row)) return trim((string)$row[$zero]);
    return '';
}

function xlsxRowCellTextByDetectedCol(array $row, int $detectedCol): string
{
    if (array_key_exists($detectedCol, $row)) return trim((string)$row[$detectedCol]);
    if (array_key_exists($detectedCol + 1, $row)) return trim((string)$row[$detectedCol + 1]);
    if (array_key_exists($detectedCol - 1, $row)) return trim((string)$row[$detectedCol - 1]);
    return '';
}

function parseDanePmGiniCityAnnualRows(string $xlsxBinary, int $year): array
{
    loadXlsxParserLib();
    $tmpFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dane_pm_gini_' . bin2hex(random_bytes(8)) . '.xlsx';
    file_put_contents($tmpFile, $xlsxBinary);
    try {
        $book = xlsxReadSheets($tmpFile);
    } finally {
        @unlink($tmpFile);
    }
    if (!is_array($book) || count($book) === 0) return [];

    $rows = null;
    foreach ($book as $sheetName => $sheetRows) {
        if (!is_array($sheetRows)) continue;
        $norm = normalizeKey((string)$sheetName);
        if ($norm === 'gini' || str_contains($norm, 'gini')) {
            $rows = $sheetRows;
            break;
        }
    }
    if (!is_array($rows) || count($rows) === 0) return [];

    $headerRow = -1;
    $yearCols = [];
    foreach ($rows as $idx => $row) {
        if (!is_array($row)) continue;
        $tmpCols = [];
        foreach ($row as $col => $cell) {
            $raw = trim((string)$cell);
            if (preg_match('/^(?:19|20)\d{2}$/', $raw) !== 1) continue;
            $yy = (int)$raw;
            if ($yy < 2000 || $yy > 2100) continue;
            $tmpCols[(int)$col] = $yy;
        }
        if (count($tmpCols) >= 6) {
            if ($headerRow < 0 || count($tmpCols) > count($yearCols)) {
                $headerRow = (int)$idx;
                $yearCols = $tmpCols;
            }
        }
        if ($headerRow >= 0 && $idx > ($headerRow + 6)) break;
    }
    if ($headerRow < 0 || count($yearCols) === 0) return [];

    $scopeMap = accessibilityCityBenchmarkScopes();
    $outByScopeYear = [];
    for ($i = $headerRow + 1; $i < count($rows); $i++) {
        $row = $rows[$i];
        if (!is_array($row)) continue;

        $rawLabel = xlsxRowCellTextByCol1($row, 1);
        if ($rawLabel === '') continue;
        $labelNorm = normalizeKey($rawLabel);
        if ($labelNorm === '') continue;
        if (str_starts_with($labelNorm, 'fuente') || str_starts_with($labelNorm, 'nota')) break;

        $scopeCode = cityScopeCodeFromText($rawLabel, $scopeMap);
        if ($scopeCode === null || !isset($scopeMap[$scopeCode])) continue;

        foreach ($yearCols as $col => $yy) {
            $yy = (int)$yy;
            $rawVal = xlsxRowCellTextByDetectedCol($row, (int)$col);
            $value = parseFloatLoose($rawVal);
            if ($value === null || !is_finite($value)) continue;
            // En algunos anexos viene en escala 0-1; el sistema usa 0-100.
            if (abs((float)$value) <= 1.5) $value = (float)$value * 100.0;
            if ($value < 0.0 || $value > 100.0) continue;

            $k = $scopeCode . '|' . $yy;
            $outByScopeYear[$k] = [
                'periodo_anio' => $yy,
                'scope_code' => $scopeCode,
                'scope_nombre' => (string)$scopeMap[$scopeCode],
                'valor' => (float)$value,
                'observaciones' => 'Gini anual por cobertura (DANE pobreza monetaria, hoja Gini).',
            ];
        }
    }

    return array_values($outByScopeYear);
}

function syncDanePmGiniCityAnnualBenchmark(mysqli $db, array $indicator, int $yearsWindow = 20): array
{
    $indicatorId = (int)($indicator['id'] ?? 0);
    if ($indicatorId <= 0 || !tableExists($db, 'macro_accesibilidad_ciudad_anual')) {
        return [
            'benchmark_rows' => 0,
            'benchmark_years' => 0,
            'benchmark_scopes' => 0,
            'benchmark_last_url' => '',
            'benchmark_errors' => '',
        ];
    }

    $yearsWindow = max(10, min(25, $yearsWindow));
    $currentYear = (int)date('Y');
    $startYear = $currentYear - ($yearsWindow - 1);

    $stDel = $db->prepare('DELETE FROM macro_accesibilidad_ciudad_anual WHERE indicador_id=? AND periodo_anio>=?');
    if ($stDel) {
        $stDel->bind_param('ii', $indicatorId, $startYear);
        $stDel->execute();
        $stDel->close();
    }

    $stUpsert = $db->prepare(
        "INSERT INTO macro_accesibilidad_ciudad_anual
         (indicador_id,periodo_anio,scope_code,scope_nombre,valor,observaciones)
         VALUES (?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE
           scope_nombre=VALUES(scope_nombre),
           valor=VALUES(valor),
           observaciones=VALUES(observaciones),
           updated_at=CURRENT_TIMESTAMP"
    );
    if (!$stUpsert) {
        return [
            'benchmark_rows' => 0,
            'benchmark_years' => 0,
            'benchmark_scopes' => 0,
            'benchmark_last_url' => '',
            'benchmark_errors' => 'No se pudo preparar upsert de benchmark Gini por ciudades.',
        ];
    }

    $rowsCount = 0;
    $yearsLoaded = [];
    $scopesLoaded = [];
    $lastUrl = '';
    $errors = [];
    try {
        $latestYearWithUrl = 0;
        $latestUrl = '';
        for ($year = $currentYear; $year >= $startYear; $year--) {
            $url = resolveDanePmGiniXlsxUrlByYear($year);
            if ($url === null || $url === '') continue;
            $latestYearWithUrl = $year;
            $latestUrl = $url;
            break;
        }
        if ($latestUrl !== '') {
            $lastUrl = $latestUrl;
            try {
                $xlsxRaw = remoteFetchLarge($latestUrl, 120);
                $rows = parseDanePmGiniCityAnnualRows($xlsxRaw, $latestYearWithUrl);
                foreach ($rows as $r) {
                    $yy = (int)($r['periodo_anio'] ?? 0);
                    $sc = (string)($r['scope_code'] ?? '');
                    $sn = (string)($r['scope_nombre'] ?? '');
                    $vv = (float)($r['valor'] ?? 0.0);
                    $oo = (string)($r['observaciones'] ?? '');
                    if ($yy < $startYear || $yy > ($currentYear + 1) || $sc === '' || !is_finite($vv)) continue;
                    $stUpsert->bind_param('iissds', $indicatorId, $yy, $sc, $sn, $vv, $oo);
                    $stUpsert->execute();
                    $rowsCount++;
                    $yearsLoaded[$yy] = true;
                    $scopesLoaded[$sc] = true;
                }
            } catch (Throwable $e) {
                $errors[] = $latestYearWithUrl . ': ' . $e->getMessage();
            }
        } else {
            $errors[] = 'No se encontro anexo DANE de pobreza monetaria en la ventana solicitada.';
        }
    } finally {
        $stUpsert->close();
    }

    return [
        'benchmark_rows' => $rowsCount,
        'benchmark_years' => count($yearsLoaded),
        'benchmark_scopes' => count($scopesLoaded),
        'benchmark_last_url' => $lastUrl,
        'benchmark_errors' => implode(' | ', $errors),
    ];
}

function resolveDaneEcvXlsxUrlByYear(int $year): ?string
{
    if ($year < 2008 || $year > 2100) return null;
    // Ruta principal oficial usada por DANE en anexos ECV recientes.
    // Se evita hacer multiples validaciones HEAD para no disparar timeouts/503 en hosting compartido.
    return 'https://www.dane.gov.co/files/operaciones/ECV/anex-ECV-' . $year . '.xlsx';
}

function resolveEcvDeficitScopeFromRow(string $geoRaw, string $areaRaw): ?array
{
    $geo = normalizeKey($geoRaw);
    $area = normalizeKey($areaRaw);
    if ($geo === '' || str_starts_with($geo, 'departamento')) return null;
    if (str_starts_with($geo, 'fuente') || str_starts_with($geo, 'nota')) return null;

    $isTotal = ($area === '' || str_contains($area, 'total'));
    $isCabecera = str_contains($area, 'cabecera');
    $scopeMap = accessibilityCityBenchmarkScopes();

    if (str_contains($geo, 'total nacional') && $isTotal) {
        return [
            'scope_code' => 'NACIONAL',
            'scope_nombre' => (string)($scopeMap['NACIONAL'] ?? 'Nacional'),
            'priority' => 100,
            'source_note' => 'Nacional total',
        ];
    }
    if (str_contains($geo, 'bogota')) {
        return [
            'scope_code' => 'BOGOTA',
            'scope_nombre' => (string)($scopeMap['BOGOTA'] ?? 'Bogota'),
            'priority' => $isTotal ? 95 : 90,
            'source_note' => $isTotal ? 'Bogota D.C. total' : 'Bogota D.C. cabecera',
        ];
    }
    if (str_contains($geo, 'bolivar')) {
        if ($isCabecera) {
            return [
                'scope_code' => 'CARTAGENA',
                'scope_nombre' => (string)($scopeMap['CARTAGENA'] ?? 'Cartagena'),
                'priority' => 90,
                'source_note' => 'Proxy territorial: Bolivar cabecera (aproxima Cartagena)',
            ];
        }
        if ($isTotal) {
            return [
                'scope_code' => 'BOLIVAR_TOTAL',
                'scope_nombre' => (string)($scopeMap['BOLIVAR_TOTAL'] ?? 'Bolivar total'),
                'priority' => 85,
                'source_note' => 'Bolivar total',
            ];
        }
    }
    if (str_contains($geo, 'atlantico') && $isCabecera) {
        return [
            'scope_code' => 'BARRANQUILLA',
            'scope_nombre' => (string)($scopeMap['BARRANQUILLA'] ?? 'Barranquilla'),
            'priority' => 85,
            'source_note' => 'Proxy territorial: Atlantico cabecera (aproxima Barranquilla)',
        ];
    }
    if (str_contains($geo, 'cordoba') && $isCabecera) {
        return [
            'scope_code' => 'MONTERIA',
            'scope_nombre' => (string)($scopeMap['MONTERIA'] ?? 'Monteria'),
            'priority' => 85,
            'source_note' => 'Proxy territorial: Cordoba cabecera (aproxima Monteria)',
        ];
    }
    if (str_contains($geo, 'magdalena') && $isCabecera) {
        return [
            'scope_code' => 'SANTAMARTA',
            'scope_nombre' => (string)($scopeMap['SANTAMARTA'] ?? 'Santa Marta'),
            'priority' => 85,
            'source_note' => 'Proxy territorial: Magdalena cabecera (aproxima Santa Marta)',
        ];
    }
    if (str_contains($geo, 'antioquia') && $isCabecera) {
        return [
            'scope_code' => 'MEDELLIN',
            'scope_nombre' => (string)($scopeMap['MEDELLIN'] ?? 'Medellin'),
            'priority' => 85,
            'source_note' => 'Proxy territorial: Antioquia cabecera (aproxima Medellin)',
        ];
    }

    $fallbackCode = cityScopeCodeFromText($geoRaw, $scopeMap);
    if ($fallbackCode !== null && isset($scopeMap[$fallbackCode])) {
        return [
            'scope_code' => $fallbackCode,
            'scope_nombre' => (string)$scopeMap[$fallbackCode],
            'priority' => 70,
            'source_note' => 'Cobertura identificada por nombre en anexo ECV',
        ];
    }
    return null;
}

function parseDaneEcvDeficitAnnualRows(string $xlsxBinary, int $yearFallback): array
{
    loadXlsxParserLib();
    $tmpFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dane_ecv_deficit_' . bin2hex(random_bytes(8)) . '.xlsx';
    file_put_contents($tmpFile, $xlsxBinary);
    try {
        $book = xlsxReadSheets($tmpFile);
    } finally {
        @unlink($tmpFile);
    }
    if (!is_array($book) || count($book) === 0) return [];

    $rows = null;
    foreach ($book as $sheetName => $sheetRows) {
        if (!is_array($sheetRows)) continue;
        $nameNorm = normalizeKey((string)$sheetName);
        if ($nameNorm === 'cuadro10' || $nameNorm === 'cuadro 10') {
            $rows = $sheetRows;
            break;
        }
        if (!str_contains($nameNorm, 'cuadro')) continue;
        for ($i = 0; $i < min(30, count($sheetRows)); $i++) {
            $row = $sheetRows[$i];
            if (!is_array($row)) continue;
            foreach ($row as $cell) {
                $cn = normalizeKey((string)$cell);
                if ($cn !== '' && str_contains($cn, 'deficit habitacional')) {
                    $rows = $sheetRows;
                    break 3;
                }
            }
        }
    }
    if (!is_array($rows) || count($rows) === 0) return [];

    $year = $yearFallback;
    for ($i = 0; $i < min(25, count($rows)); $i++) {
        $row = $rows[$i];
        if (!is_array($row)) continue;
        foreach ($row as $cell) {
            $raw = trim((string)$cell);
            if (preg_match('/^(?:19|20)\d{2}$/', $raw) !== 1) continue;
            $yy = (int)$raw;
            if ($yy >= 2000 && $yy <= 2100) {
                $year = $yy;
                break 2;
            }
        }
    }

    $headerRow = -1;
    $deficitHeaderCol = -1;
    for ($i = 0; $i < min(80, count($rows)); $i++) {
        $row = $rows[$i];
        if (!is_array($row)) continue;
        $hasDept = false;
        $hasArea = false;
        $defColTmp = -1;
        foreach ($row as $col => $cell) {
            $cn = normalizeKey((string)$cell);
            if ($cn === '') continue;
            if (str_contains($cn, 'departamento')) $hasDept = true;
            if ($cn === 'area' || str_contains($cn, 'area')) $hasArea = true;
            if (str_contains($cn, 'deficit habitacional')) $defColTmp = (int)$col;
        }
        if ($hasDept && $hasArea && $defColTmp >= 0) {
            $headerRow = $i;
            $deficitHeaderCol = $defColTmp;
            break;
        }
    }
    if ($headerRow < 0 || $deficitHeaderCol < 0) return [];
    $valueCol = $deficitHeaderCol + 4; // Estructura del Cuadro 10: Total, LI, LS, CVE, %

    $outByScopeYear = [];
    for ($i = $headerRow + 1; $i < count($rows); $i++) {
        $row = $rows[$i];
        if (!is_array($row)) continue;

        $geoRaw = xlsxRowCellTextByCol1($row, 1);
        $areaRaw = xlsxRowCellTextByCol1($row, 2);
        if ($geoRaw === '') continue;
        $geoNorm = normalizeKey($geoRaw);
        if ($geoNorm === '') continue;
        if (str_starts_with($geoNorm, 'fuente') || str_starts_with($geoNorm, 'nota')) break;
        if (str_starts_with($geoNorm, 'departamento')) continue;

        $scopeResolved = resolveEcvDeficitScopeFromRow($geoRaw, $areaRaw);
        if ($scopeResolved === null) continue;

        $value = parseFloatLoose(xlsxRowCellTextByDetectedCol($row, $valueCol));
        if ($value === null || !is_finite((float)$value)) continue;
        if ($value < 0.0 || $value > 100.0) continue;

        $scopeCode = strtoupper(trim((string)($scopeResolved['scope_code'] ?? '')));
        if ($scopeCode === '') continue;
        $scopeName = (string)($scopeResolved['scope_nombre'] ?? $scopeCode);
        $priority = (int)($scopeResolved['priority'] ?? 0);
        $sourceNote = trim((string)($scopeResolved['source_note'] ?? ''));
        $obs = 'Deficit habitacional (% hogares) DANE ECV Cuadro 10.';
        if ($sourceNote !== '') $obs .= ' ' . $sourceNote . '.';

        $key = $scopeCode . '|' . (string)$year;
        $currentPriority = (int)($outByScopeYear[$key]['_priority'] ?? -1);
        if ($priority < $currentPriority) continue;
        $outByScopeYear[$key] = [
            'periodo_anio' => (int)$year,
            'scope_code' => $scopeCode,
            'scope_nombre' => $scopeName,
            'valor' => (float)$value,
            'observaciones' => $obs,
            '_priority' => $priority,
        ];
    }

    $out = [];
    foreach ($outByScopeYear as $row) {
        unset($row['_priority']);
        $out[] = $row;
    }
    return $out;
}

function syncDaneEcvDeficitAnnualBenchmark(mysqli $db, array $indicator, int $yearsWindow = 20): array
{
    $indicatorId = (int)($indicator['id'] ?? 0);
    if ($indicatorId <= 0 || !tableExists($db, 'macro_accesibilidad_ciudad_anual')) {
        return [
            'benchmark_rows' => 0,
            'benchmark_years' => 0,
            'benchmark_scopes' => 0,
            'benchmark_last_url' => '',
            'benchmark_errors' => '',
        ];
    }

    $yearsWindow = max(10, min(25, $yearsWindow));
    $currentYear = (int)date('Y');
    $startYear = $currentYear - ($yearsWindow - 1);

    // Modo seguro en hosting compartido:
    // no borrar historico completo ni bajar demasiados anexos en una sola ejecucion.
    $existingYears = [];
    $stExisting = $db->prepare(
        'SELECT DISTINCT periodo_anio
         FROM macro_accesibilidad_ciudad_anual
         WHERE indicador_id=? AND periodo_anio>=?'
    );
    if ($stExisting) {
        $stExisting->bind_param('ii', $indicatorId, $startYear);
        $stExisting->execute();
        $rsExisting = $stExisting->get_result()->fetch_all(MYSQLI_ASSOC);
        $stExisting->close();
        foreach ($rsExisting as $er) {
            $yy = (int)($er['periodo_anio'] ?? 0);
            if ($yy >= $startYear && $yy <= ($currentYear + 1)) $existingYears[$yy] = true;
        }
    }

    $stUpsert = $db->prepare(
        "INSERT INTO macro_accesibilidad_ciudad_anual
         (indicador_id,periodo_anio,scope_code,scope_nombre,valor,observaciones)
         VALUES (?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE
           scope_nombre=VALUES(scope_nombre),
           valor=VALUES(valor),
           observaciones=VALUES(observaciones),
           updated_at=CURRENT_TIMESTAMP"
    );
    if (!$stUpsert) {
        return [
            'benchmark_rows' => 0,
            'benchmark_years' => 0,
            'benchmark_scopes' => 0,
            'benchmark_last_url' => '',
            'benchmark_errors' => 'No se pudo preparar upsert de benchmark deficit por ciudades.',
        ];
    }

    $rowsCount = 0;
    $yearsLoaded = [];
    $scopesLoaded = [];
    $lastUrl = '';
    $errors = [];
    $filesFetched = 0;
    $maxFilesPerRun = 1;
    $forceRefreshFromYear = $currentYear - 3;
    $minYearToTry = max($startYear, $currentYear - 3);
    try {
        for ($year = $currentYear; $year >= $startYear; $year--) {
            if ($filesFetched >= $maxFilesPerRun) break;
            if ($year < $minYearToTry) break;
            if ($year < $forceRefreshFromYear && isset($existingYears[$year])) continue;
            $url = resolveDaneEcvXlsxUrlByYear($year);
            if ($url === null || $url === '') continue;
            $lastUrl = $url;
            try {
                $xlsxRaw = remoteFetchLarge($url, 18);
                $rows = parseDaneEcvDeficitAnnualRows($xlsxRaw, $year);
                if (count($rows) === 0) continue;
                foreach ($rows as $r) {
                    $yy = (int)($r['periodo_anio'] ?? 0);
                    $sc = (string)($r['scope_code'] ?? '');
                    $sn = (string)($r['scope_nombre'] ?? '');
                    $vv = (float)($r['valor'] ?? 0.0);
                    $oo = (string)($r['observaciones'] ?? '');
                    if ($yy < $startYear || $yy > ($currentYear + 1) || $sc === '' || !is_finite($vv)) continue;
                    $stUpsert->bind_param('iissds', $indicatorId, $yy, $sc, $sn, $vv, $oo);
                    $stUpsert->execute();
                    $rowsCount++;
                    $yearsLoaded[$yy] = true;
                    $scopesLoaded[$sc] = true;
                }
                $filesFetched++;
            } catch (Throwable $e) {
                if (count($errors) < 6) $errors[] = $year . ': ' . $e->getMessage();
            }
        }
        if ($rowsCount <= 0 && count($errors) === 0) {
            $errors[] = 'No se encontraron filas utiles de deficit habitacional en esta corrida. Reintenta para continuar la carga incremental.';
        }
    } finally {
        $stUpsert->close();
    }

    return [
        'benchmark_rows' => $rowsCount,
        'benchmark_years' => count($yearsLoaded),
        'benchmark_scopes' => count($scopesLoaded),
        'benchmark_last_url' => $lastUrl,
        'benchmark_errors' => implode(' | ', $errors),
        'benchmark_incremental' => true,
        'benchmark_files_fetched' => $filesFetched,
    ];
}

function parseDaneEcvSatisfaccionAnnualRows(string $xlsxBinary, int $yearFallback): array
{
    loadXlsxParserLib();
    $tmpFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dane_ecv_satisf_' . bin2hex(random_bytes(8)) . '.xlsx';
    file_put_contents($tmpFile, $xlsxBinary);
    try {
        $book = xlsxReadSheets($tmpFile);
    } finally {
        @unlink($tmpFile);
    }
    if (!is_array($book) || count($book) === 0) return [];

    $rows = null;
    foreach ($book as $sheetName => $sheetRows) {
        if (!is_array($sheetRows)) continue;
        $nameNorm = normalizeKey((string)$sheetName);
        if ($nameNorm === 'cuadro34' || $nameNorm === 'cuadro 34') {
            $rows = $sheetRows;
            break;
        }
        if (!str_contains($nameNorm, 'cuadro')) continue;
        for ($i = 0; $i < min(40, count($sheetRows)); $i++) {
            $row = $sheetRows[$i];
            if (!is_array($row)) continue;
            $lineNorm = normalizeKey(implode(' ', array_map(static fn($v): string => (string)$v, $row)));
            if (
                $lineNorm !== ''
                && str_contains($lineNorm, 'departamento')
                && str_contains($lineNorm, 'seguro')
                && str_contains($lineNorm, 'inseguro')
            ) {
                $rows = $sheetRows;
                break 2;
            }
        }
    }
    if (!is_array($rows) || count($rows) === 0) return [];

    $year = $yearFallback;
    for ($i = 0; $i < min(25, count($rows)); $i++) {
        $row = $rows[$i];
        if (!is_array($row)) continue;
        foreach ($row as $cell) {
            $raw = trim((string)$cell);
            if (preg_match('/^(?:19|20)\d{2}$/', $raw) !== 1) continue;
            $yy = (int)$raw;
            if ($yy >= 2000 && $yy <= 2100) {
                $year = $yy;
                break 2;
            }
        }
    }

    $headerRow = -1;
    $seguroHeaderCol = -1;
    for ($i = 0; $i < min(80, count($rows)); $i++) {
        $row = $rows[$i];
        if (!is_array($row)) continue;
        $hasDept = false;
        $hasArea = false;
        $segColTmp = -1;
        foreach ($row as $col => $cell) {
            $cn = normalizeKey((string)$cell);
            if ($cn === '') continue;
            if (str_contains($cn, 'departamento')) $hasDept = true;
            if ($cn === 'area' || str_contains($cn, 'area')) $hasArea = true;
            if ($segColTmp < 0 && str_starts_with($cn, 'seguro') && !str_contains($cn, 'inseguro')) {
                $segColTmp = (int)$col;
            }
        }
        if ($hasDept && $hasArea && $segColTmp >= 0) {
            $headerRow = $i;
            $seguroHeaderCol = $segColTmp;
            break;
        }
    }
    if ($headerRow < 0 || $seguroHeaderCol < 0) return [];
    $valueCol = $seguroHeaderCol + 4; // estructura ECV: Total, LI, LS, CVE, %

    $outByScopeYear = [];
    for ($i = $headerRow + 1; $i < count($rows); $i++) {
        $row = $rows[$i];
        if (!is_array($row)) continue;

        $geoRaw = xlsxRowCellTextByCol1($row, 1);
        $areaRaw = xlsxRowCellTextByCol1($row, 2);
        if ($geoRaw === '') continue;
        $geoNorm = normalizeKey($geoRaw);
        if ($geoNorm === '') continue;
        if (str_starts_with($geoNorm, 'fuente') || str_starts_with($geoNorm, 'nota')) break;
        if (str_starts_with($geoNorm, 'departamento')) continue;

        $scopeResolved = resolveEcvDeficitScopeFromRow($geoRaw, $areaRaw);
        if ($scopeResolved === null) continue;

        $value = parseFloatLoose(xlsxRowCellTextByDetectedCol($row, $valueCol));
        if ($value === null || !is_finite((float)$value)) continue;
        if ($value < 0.0 || $value > 100.0) continue;

        $scopeCode = strtoupper(trim((string)($scopeResolved['scope_code'] ?? '')));
        if ($scopeCode === '') continue;
        $scopeName = (string)($scopeResolved['scope_nombre'] ?? $scopeCode);
        $priority = (int)($scopeResolved['priority'] ?? 0);
        $sourceNote = trim((string)($scopeResolved['source_note'] ?? ''));
        $obs = 'Proxy de satisfaccion residencial: % hogares que se sienten seguros (DANE ECV Cuadro 34).';
        if ($sourceNote !== '') $obs .= ' ' . $sourceNote . '.';

        $key = $scopeCode . '|' . (string)$year;
        $currentPriority = (int)($outByScopeYear[$key]['_priority'] ?? -1);
        if ($priority < $currentPriority) continue;
        $outByScopeYear[$key] = [
            'periodo_anio' => (int)$year,
            'scope_code' => $scopeCode,
            'scope_nombre' => $scopeName,
            'valor' => (float)$value,
            'observaciones' => $obs,
            '_priority' => $priority,
        ];
    }

    $out = [];
    foreach ($outByScopeYear as $row) {
        unset($row['_priority']);
        $out[] = $row;
    }
    return $out;
}

function syncDaneEcvSatisfaccionAnnualBenchmark(mysqli $db, array $indicator, int $yearsWindow = 10): array
{
    $indicatorId = (int)($indicator['id'] ?? 0);
    if ($indicatorId <= 0 || !tableExists($db, 'macro_accesibilidad_ciudad_anual')) {
        return [
            'benchmark_rows' => 0,
            'benchmark_years' => 0,
            'benchmark_scopes' => 0,
            'benchmark_last_url' => '',
            'benchmark_errors' => '',
        ];
    }

    $yearsWindow = max(6, min(20, $yearsWindow));
    $currentYear = (int)date('Y');
    $startYear = $currentYear - ($yearsWindow - 1);

    $existingYears = [];
    $stExisting = $db->prepare(
        'SELECT DISTINCT periodo_anio
         FROM macro_accesibilidad_ciudad_anual
         WHERE indicador_id=? AND periodo_anio>=?'
    );
    if ($stExisting) {
        $stExisting->bind_param('ii', $indicatorId, $startYear);
        $stExisting->execute();
        $rsExisting = $stExisting->get_result()->fetch_all(MYSQLI_ASSOC);
        $stExisting->close();
        foreach ($rsExisting as $er) {
            $yy = (int)($er['periodo_anio'] ?? 0);
            if ($yy >= $startYear && $yy <= ($currentYear + 1)) $existingYears[$yy] = true;
        }
    }

    $stUpsert = $db->prepare(
        "INSERT INTO macro_accesibilidad_ciudad_anual
         (indicador_id,periodo_anio,scope_code,scope_nombre,valor,observaciones)
         VALUES (?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE
           scope_nombre=VALUES(scope_nombre),
           valor=VALUES(valor),
           observaciones=VALUES(observaciones),
           updated_at=CURRENT_TIMESTAMP"
    );
    if (!$stUpsert) {
        return [
            'benchmark_rows' => 0,
            'benchmark_years' => 0,
            'benchmark_scopes' => 0,
            'benchmark_last_url' => '',
            'benchmark_errors' => 'No se pudo preparar upsert de benchmark de satisfaccion residencial.',
        ];
    }

    $rowsCount = 0;
    $yearsLoaded = [];
    $scopesLoaded = [];
    $lastUrl = '';
    $errors = [];
    $filesFetched = 0;
    $maxFilesPerRun = 1;
    $forceRefreshFromYear = $currentYear - 3;
    $minYearToTry = max($startYear, $currentYear - 3);
    try {
        for ($year = $currentYear; $year >= $startYear; $year--) {
            if ($filesFetched >= $maxFilesPerRun) break;
            if ($year < $minYearToTry) break;
            if ($year < $forceRefreshFromYear && isset($existingYears[$year])) continue;
            $url = resolveDaneEcvXlsxUrlByYear($year);
            if ($url === null || $url === '') continue;
            $lastUrl = $url;
            try {
                $xlsxRaw = remoteFetchLarge($url, 18);
                $rows = parseDaneEcvSatisfaccionAnnualRows($xlsxRaw, $year);
                if (count($rows) === 0) continue;
                foreach ($rows as $r) {
                    $yy = (int)($r['periodo_anio'] ?? 0);
                    $sc = (string)($r['scope_code'] ?? '');
                    $sn = (string)($r['scope_nombre'] ?? '');
                    $vv = (float)($r['valor'] ?? 0.0);
                    $oo = (string)($r['observaciones'] ?? '');
                    if ($yy < $startYear || $yy > ($currentYear + 1) || $sc === '' || !is_finite($vv)) continue;
                    $stUpsert->bind_param('iissds', $indicatorId, $yy, $sc, $sn, $vv, $oo);
                    $stUpsert->execute();
                    $rowsCount++;
                    $yearsLoaded[$yy] = true;
                    $scopesLoaded[$sc] = true;
                }
                $filesFetched++;
            } catch (Throwable $e) {
                if (count($errors) < 6) $errors[] = $year . ': ' . $e->getMessage();
            }
        }
        if ($rowsCount <= 0 && count($errors) === 0) {
            $errors[] = 'No se encontraron filas utiles de satisfaccion residencial en esta corrida. Reintenta para continuar la carga incremental.';
        }
    } finally {
        $stUpsert->close();
    }

    return [
        'benchmark_rows' => $rowsCount,
        'benchmark_years' => count($yearsLoaded),
        'benchmark_scopes' => count($scopesLoaded),
        'benchmark_last_url' => $lastUrl,
        'benchmark_errors' => implode(' | ', $errors),
        'benchmark_incremental' => true,
        'benchmark_files_fetched' => $filesFetched,
    ];
}

function syncDaneFiviMunicipalVentasAnnualBenchmark(mysqli $db, array $indicator, int $yearsWindow = 6): array
{
    $indicatorId = (int)($indicator['id'] ?? 0);
    if ($indicatorId <= 0 || !tableExists($db, 'macro_accesibilidad_ciudad_anual')) {
        return [
            'benchmark_rows' => 0,
            'benchmark_years' => 0,
            'benchmark_scopes' => 0,
            'benchmark_last_url' => '',
            'benchmark_errors' => '',
        ];
    }

    $resolved = resolveDaneFiviMunicipalXlsxUrl((string)($indicator['fuente_url'] ?? ''));
    $xlsxUrl = (string)($resolved['xlsx_url'] ?? '');
    if ($xlsxUrl === '') {
        return [
            'benchmark_rows' => 0,
            'benchmark_years' => 0,
            'benchmark_scopes' => 0,
            'benchmark_last_url' => '',
            'benchmark_errors' => 'No se pudo resolver URL del anexo FIVI municipal.',
        ];
    }
    $xlsxRaw = remoteFetchLargeCached($xlsxUrl, 240);
    if (strlen($xlsxRaw) > (55 * 1024 * 1024)) {
        throw new RuntimeException('El anexo FIVI municipal excede el tamano permitido para sincronizacion segura.');
    }

    $yearsWindow = max(4, min(10, $yearsWindow));
    $currentYear = (int)date('Y');
    $startYear = $currentYear - ($yearsWindow - 1);

    $tmpFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dane_fivi_mun_ventas_' . bin2hex(random_bytes(8)) . '.xlsx';
    file_put_contents($tmpFile, $xlsxRaw);
    $annualAgg = [];
    $scopeNames = accessibilityCityBenchmarkScopes();
    $municipioToScope = [
        '13001' => 'CARTAGENA',
        '08001' => 'BARRANQUILLA',
        '23001' => 'MONTERIA',
        '47001' => 'SANTAMARTA',
        '11001' => 'BOGOTA',
        '05001' => 'MEDELLIN',
    ];
    $appendAnnual = static function (array &$agg, string $scopeCode, int $year, float $value): void {
        $k = $scopeCode . '|' . $year;
        if (!isset($agg[$k])) $agg[$k] = 0.0;
        $agg[$k] += $value;
    };

    try {
        $sheets = macroResolveXlsxSheetTargets($tmpFile);
        $creditSheetPath = '';
        foreach ($sheets as $sh) {
            $norm = (string)($sh['norm'] ?? '');
            if ($norm === 'serie creditos hipotecarios') {
                $creditSheetPath = (string)($sh['path'] ?? '');
                break;
            }
            if (
                $creditSheetPath === ''
                && str_contains($norm, 'serie')
                && str_contains($norm, 'creditos')
                && str_contains($norm, 'hipotecarios')
            ) {
                $creditSheetPath = (string)($sh['path'] ?? '');
            }
        }
        if ($creditSheetPath === '') {
            throw new RuntimeException('No se encontro la hoja de serie de creditos hipotecarios en el anexo FIVI municipal.');
        }

        $sharedStrings = macroXlsxReadSharedStrings($tmpFile);
        macroStreamXlsxSheetRows(
            $tmpFile,
            $creditSheetPath,
            [1, 2, 6, 19],
            $sharedStrings,
            static function (array $row) use (&$annualAgg, $appendAnnual, $municipioToScope, $startYear, $currentYear): void {
                $year = (int)(preg_replace('/\D+/', '', (string)($row[1] ?? '')) ?? '0');
                $quarter = (int)(preg_replace('/\D+/', '', (string)($row[2] ?? '')) ?? '0');
                if ($year < $startYear || $year > ($currentYear + 1)) return;
                if ($quarter < 1 || $quarter > 4) return;

                $munDigits = preg_replace('/\D+/', '', (string)($row[6] ?? '')) ?? '';
                if ($munDigits === '') return;
                if (strlen($munDigits) > 5) $munDigits = substr($munDigits, -5);
                $munCode = str_pad($munDigits, 5, '0', STR_PAD_LEFT);
                if ($munCode === '00000') return;

                $value = parseFloatLoose((string)($row[19] ?? ''));
                if ($value === null || !is_finite($value) || $value <= 0.0) return;

                $appendAnnual($annualAgg, 'NACIONAL', $year, (float)$value);
                if (isset($municipioToScope[$munCode])) {
                    $appendAnnual($annualAgg, (string)$municipioToScope[$munCode], $year, (float)$value);
                }
                if (str_starts_with($munCode, '13')) {
                    $appendAnnual($annualAgg, 'BOLIVAR_TOTAL', $year, (float)$value);
                }
            }
        );
    } finally {
        @unlink($tmpFile);
    }

    if (count($annualAgg) === 0) {
        return [
            'benchmark_rows' => 0,
            'benchmark_years' => 0,
            'benchmark_scopes' => 0,
            'benchmark_last_url' => $xlsxUrl,
            'benchmark_errors' => 'FIVI municipal no devolvio filas utiles de numero de desembolsos para la ventana configurada.',
        ];
    }

    $stDel = $db->prepare('DELETE FROM macro_accesibilidad_ciudad_anual WHERE indicador_id=? AND periodo_anio>=?');
    if ($stDel) {
        $stDel->bind_param('ii', $indicatorId, $startYear);
        $stDel->execute();
        $stDel->close();
    }

    $stUpsert = $db->prepare(
        "INSERT INTO macro_accesibilidad_ciudad_anual
         (indicador_id,periodo_anio,scope_code,scope_nombre,valor,observaciones)
         VALUES (?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE
           scope_nombre=VALUES(scope_nombre),
           valor=VALUES(valor),
           observaciones=VALUES(observaciones),
           updated_at=CURRENT_TIMESTAMP"
    );
    if (!$stUpsert) {
        return [
            'benchmark_rows' => 0,
            'benchmark_years' => 0,
            'benchmark_scopes' => 0,
            'benchmark_last_url' => $xlsxUrl,
            'benchmark_errors' => 'No se pudo preparar upsert de benchmark anual de ventas (proxy FIVI).',
        ];
    }

    $rowsCount = 0;
    $yearsLoaded = [];
    $scopesLoaded = [];
    foreach ($annualAgg as $k => $value) {
        $parts = explode('|', (string)$k);
        if (count($parts) !== 2) continue;
        $scopeCode = strtoupper(trim((string)$parts[0]));
        $year = (int)$parts[1];
        if ($scopeCode === '' || !isset($scopeNames[$scopeCode])) continue;
        if ($year < $startYear || $year > ($currentYear + 1)) continue;
        $scopeName = (string)$scopeNames[$scopeCode];
        $obs = 'Proxy de ventas: suma anual de numero de desembolsos trimestrales desde anexo FIVI serie tipo base municipal.';
        if ($scopeCode === 'NACIONAL') {
            $obs = 'Proxy de ventas nacional: suma anual de desembolsos trimestrales reportados en anexo FIVI serie tipo base municipal.';
        }
        $val = (float)$value;
        $stUpsert->bind_param('iissds', $indicatorId, $year, $scopeCode, $scopeName, $val, $obs);
        $stUpsert->execute();
        $rowsCount++;
        $yearsLoaded[$year] = true;
        $scopesLoaded[$scopeCode] = true;
    }
    $stUpsert->close();

    return [
        'benchmark_rows' => $rowsCount,
        'benchmark_years' => count($yearsLoaded),
        'benchmark_scopes' => count($scopesLoaded),
        'benchmark_last_url' => $xlsxUrl,
        'benchmark_errors' => '',
    ];
}

function daneMonthFromAbbrev(string $token): int
{
    $token = strtolower(trim($token));
    $token = str_replace(['á', 'é', 'í', 'ó', 'ú'], ['a', 'e', 'i', 'o', 'u'], $token);
    $map = [
        'ene' => 1,
        'feb' => 2,
        'mar' => 3,
        'abr' => 4,
        'may' => 5,
        'jun' => 6,
        'jul' => 7,
        'ago' => 8,
        'sep' => 9,
        'oct' => 10,
        'nov' => 11,
        'dic' => 12,
    ];
    return $map[$token] ?? 0;
}

function daneMonthFromText(string $token): int
{
    $norm = normalizeKey($token);
    if ($norm === '') return 0;
    $compact = str_replace(' ', '', $norm);
    if ($compact === '') return 0;
    return daneMonthFromAbbrev(substr($compact, 0, 3));
}

function macroXlsxZipUri(string $xlsxFile, string $entry): string
{
    $real = realpath($xlsxFile);
    $base = $real !== false ? $real : $xlsxFile;
    $base = str_replace('\\', '/', $base);
    $entry = ltrim(str_replace('\\', '/', $entry), '/');
    return 'zip://' . $base . '#' . $entry;
}

function macroXlsxColToIndexSafe(string $ref): int
{
    $letters = preg_replace('/[^A-Z]/', '', strtoupper($ref)) ?? '';
    if ($letters === '') return 0;
    $out = 0;
    $len = strlen($letters);
    for ($i = 0; $i < $len; $i++) {
        $out = ($out * 26) + (ord($letters[$i]) - 64);
    }
    return $out;
}

function macroXlsxSkipElement(XMLReader $xr): void
{
    if ($xr->isEmptyElement) return;
    $depth = $xr->depth;
    while ($xr->read()) {
        if ($xr->nodeType === XMLReader::END_ELEMENT && $xr->depth === $depth) {
            return;
        }
    }
}

function macroXlsxReadSharedStrings(string $xlsxFile): array
{
    if (!class_exists('XMLReader')) return [];
    $uri = macroXlsxZipUri($xlsxFile, 'xl/sharedStrings.xml');
    $xr = new XMLReader();
    if (!$xr->open($uri, null, LIBXML_NONET | LIBXML_COMPACT)) return [];
    $out = [];
    $idx = 0;
    while ($xr->read()) {
        if ($xr->nodeType !== XMLReader::ELEMENT || $xr->name !== 'si') continue;
        $siDepth = $xr->depth;
        $text = '';
        while ($xr->read()) {
            if ($xr->nodeType === XMLReader::ELEMENT && ($xr->name === 't' || $xr->name === 'v')) {
                $text .= $xr->readString();
                continue;
            }
            if ($xr->nodeType === XMLReader::END_ELEMENT && $xr->name === 'si' && $xr->depth === $siDepth) {
                break;
            }
        }
        $out[$idx] = $text;
        $idx++;
    }
    $xr->close();
    return $out;
}

function macroXlsxReadCellValue(XMLReader $xr, array $sharedStrings): string
{
    $type = (string)($xr->getAttribute('t') ?? '');
    if ($xr->isEmptyElement) return '';
    $cellDepth = $xr->depth;
    $raw = '';
    while ($xr->read()) {
        if ($xr->nodeType === XMLReader::ELEMENT && ($xr->name === 'v' || $xr->name === 't')) {
            $raw .= $xr->readString();
            continue;
        }
        if ($xr->nodeType === XMLReader::END_ELEMENT && $xr->name === 'c' && $xr->depth === $cellDepth) {
            break;
        }
    }
    $raw = trim($raw);
    if ($type === 's') {
        $idx = (int)$raw;
        return (string)($sharedStrings[$idx] ?? '');
    }
    return $raw;
}

function macroResolveXlsxSheetTargets(string $xlsxFile): array
{
    $zip = new ZipArchive();
    if ($zip->open($xlsxFile) !== true) {
        throw new RuntimeException('No se pudo abrir el XLSX de licencias.');
    }
    try {
        $workbookRaw = $zip->getFromName('xl/workbook.xml');
        $relsRaw = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if (!is_string($workbookRaw) || !is_string($relsRaw)) {
            throw new RuntimeException('XLSX invalido: faltan metadatos workbook.');
        }
        $workbook = simplexml_load_string($workbookRaw);
        $rels = simplexml_load_string($relsRaw);
        if ($workbook === false || $rels === false) {
            throw new RuntimeException('XLSX invalido: no se pudo leer workbook/rels.');
        }

        $rels->registerXPathNamespace('r', 'http://schemas.openxmlformats.org/package/2006/relationships');
        $targetById = [];
        foreach ($rels->xpath('//r:Relationship') as $rel) {
            $id = (string)$rel['Id'];
            $target = str_replace('\\', '/', (string)$rel['Target']);
            while (str_starts_with($target, '../')) $target = substr($target, 3);
            if (str_starts_with($target, '/')) $target = substr($target, 1);
            if (!str_starts_with($target, 'xl/')) $target = 'xl/' . $target;
            $targetById[$id] = $target;
        }

        $workbook->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $out = [];
        foreach ($workbook->xpath('//x:sheets/x:sheet') as $sheet) {
            $name = trim((string)$sheet['name']);
            $rid = (string)$sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            if ($name === '' || $rid === '' || !isset($targetById[$rid])) continue;
            $out[] = [
                'name' => $name,
                'norm' => normalizeKey($name),
                'path' => (string)$targetById[$rid],
            ];
        }
        return $out;
    } finally {
        $zip->close();
    }
}

function macroStreamXlsxSheetRows(string $xlsxFile, string $sheetPath, array $wantedCols, array $sharedStrings, callable $onRow): void
{
    if (!class_exists('XMLReader')) {
        throw new RuntimeException('XMLReader no disponible en el servidor para lectura segura de XLSX.');
    }
    $wantedMap = [];
    foreach ($wantedCols as $c) $wantedMap[(int)$c] = true;

    $uri = macroXlsxZipUri($xlsxFile, $sheetPath);
    $xr = new XMLReader();
    if (!$xr->open($uri, null, LIBXML_NONET | LIBXML_COMPACT)) {
        throw new RuntimeException('No se pudo abrir hoja XLSX: ' . $sheetPath);
    }
    try {
        while ($xr->read()) {
            if ($xr->nodeType !== XMLReader::ELEMENT || $xr->name !== 'row') continue;
            $rowDepth = $xr->depth;
            $cells = [];
            while ($xr->read()) {
                if ($xr->nodeType === XMLReader::ELEMENT && $xr->name === 'c') {
                    $ref = (string)($xr->getAttribute('r') ?? '');
                    $col = macroXlsxColToIndexSafe($ref);
                    if ($col <= 0 || !isset($wantedMap[$col])) {
                        macroXlsxSkipElement($xr);
                        continue;
                    }
                    $cells[$col] = macroXlsxReadCellValue($xr, $sharedStrings);
                    continue;
                }
                if ($xr->nodeType === XMLReader::END_ELEMENT && $xr->name === 'row' && $xr->depth === $rowDepth) {
                    break;
                }
            }
            if (count($cells) > 0) $onRow($cells);
        }
    } finally {
        $xr->close();
    }
}

function scoreDaneElicXlsxLink(string $url): int
{
    $path = (string)(parse_url($url, PHP_URL_PATH) ?? $url);
    $base = basename($path);
    $score = 0;
    if (stripos($path, '/files/operaciones/elic/') !== false) $score += 100000;
    if (preg_match('/anex-ELIC-SerieTipoBaseMun-(ene|feb|mar|abr|may|jun|jul|ago|sep|oct|nov|dic)(20\d{2})\.xlsx/i', $base, $m) === 1) {
        $month = daneMonthFromAbbrev((string)$m[1]);
        $year = (int)$m[2];
        return $score + ($year * 100) + $month + 10000;
    }
    return -1;
}

function resolveDaneElicXlsxUrl(string $sourceUrl): array
{
    $sourceUrl = trim($sourceUrl);
    if ($sourceUrl === '') {
        $sourceUrl = 'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/licencias-de-construccion';
    }
    if (preg_match('/\.xlsx(?:\?|$)/i', $sourceUrl) === 1) {
        return ['xlsx_url' => $sourceUrl, 'source_page' => $sourceUrl];
    }

    $pages = [$sourceUrl, 'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/licencias-de-construccion'];
    $pages = array_values(array_unique(array_filter(array_map('trim', $pages), static fn(string $u): bool => $u !== '')));

    $best = '';
    $bestScore = -1;
    $bestPage = $sourceUrl;
    foreach ($pages as $pageUrl) {
        try {
            $html = remoteFetch($pageUrl);
        } catch (Throwable $e) {
            continue;
        }
        $htmlNorm = str_replace(['\\/', '\u002F'], '/', $html);
        preg_match_all('/(?:https?:\/\/(?:www\.)?dane\.gov\.co)?\/files\/operaciones\/ELIC\/[^"\'\s>]+\.xlsx/i', $htmlNorm, $m);
        $rawLinks = array_values(array_unique($m[0] ?? []));
        foreach ($rawLinks as $rawLink) {
            $link = str_starts_with($rawLink, 'http') ? $rawLink : ('https://www.dane.gov.co' . $rawLink);
            $score = scoreDaneElicXlsxLink($link);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $link;
                $bestPage = $pageUrl;
            }
        }
    }
    if ($best !== '') {
        return ['xlsx_url' => $best, 'source_page' => $bestPage];
    }

    $abbr = [1 => 'ene', 2 => 'feb', 3 => 'mar', 4 => 'abr', 5 => 'may', 6 => 'jun', 7 => 'jul', 8 => 'ago', 9 => 'sep', 10 => 'oct', 11 => 'nov', 12 => 'dic'];
    $yearNow = (int)date('Y');
    for ($y = $yearNow; $y >= $yearNow - 2; $y--) {
        for ($m = 12; $m >= 1; $m--) {
            $cand = 'https://www.dane.gov.co/files/operaciones/ELIC/anex-ELIC-SerieTipoBaseMun-' . $abbr[$m] . $y . '.xlsx';
            if (urlExistsLight($cand)) {
                return ['xlsx_url' => $cand, 'source_page' => $sourceUrl];
            }
        }
    }
    throw new RuntimeException('No se encontro anexo ELIC municipal en DANE.');
}

function syncDaneElicLicenciasIndicator(mysqli $db, array $indicator): array
{
    $resolved = resolveDaneElicXlsxUrl((string)($indicator['fuente_url'] ?? ''));
    $xlsxUrl = (string)$resolved['xlsx_url'];
    $xlsxRaw = remoteFetchLarge($xlsxUrl, 180);
    if (strlen($xlsxRaw) > (40 * 1024 * 1024)) {
        throw new RuntimeException('El anexo ELIC excede el tamano permitido para sincronizacion segura.');
    }
    $tmpFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dane_elic_' . bin2hex(random_bytes(8)) . '.xlsx';
    file_put_contents($tmpFile, $xlsxRaw);
    $currentYear = (int)date('Y');
    $startYear = $currentYear - 10;

    $scopesByCity = [
        '13001' => ['code' => 'CARTAGENA', 'name' => 'Cartagena de Indias'],
        '08001' => ['code' => 'BARRANQUILLA', 'name' => 'Barranquilla'],
        '47001' => ['code' => 'SANTAMARTA', 'name' => 'Santa Marta'],
        '11001' => ['code' => 'BOGOTA', 'name' => 'Bogota D.C.'],
        '05001' => ['code' => 'MEDELLIN', 'name' => 'Medellin'],
    ];

    $monthAgg = [];
    $add = static function (
        array &$bucket,
        string $scopeCode,
        string $scopeName,
        int $year,
        int $month,
        float $area,
        float $lic,
        int $objTra,
        int $modal
    ): void {
        $k = $scopeCode . '|' . $year . '|' . $month;
        if (!isset($bucket[$k])) {
            $bucket[$k] = [
                'scope_code' => $scopeCode,
                'scope_name' => $scopeName,
                'year' => $year,
                'month' => $month,
                'm2_total' => 0.0,
                'lic_total' => 0.0,
                'm2_obj_nuevo' => 0.0,
                'm2_obj_modificacion' => 0.0,
                'lic_obj_nuevo' => 0.0,
                'lic_obj_modificacion' => 0.0,
                'm2_modal_nueva' => 0.0,
                'm2_modal_ampliacion' => 0.0,
                'lic_modal_nueva' => 0.0,
                'lic_modal_ampliacion' => 0.0,
            ];
        }
        $bucket[$k]['m2_total'] += $area;
        $bucket[$k]['lic_total'] += $lic;

        if ($objTra === 1) {
            $bucket[$k]['m2_obj_nuevo'] += $area;
            $bucket[$k]['lic_obj_nuevo'] += $lic;
        } else {
            $bucket[$k]['m2_obj_modificacion'] += $area;
            $bucket[$k]['lic_obj_modificacion'] += $lic;
        }

        if ($modal === 1) {
            $bucket[$k]['m2_modal_nueva'] += $area;
            $bucket[$k]['lic_modal_nueva'] += $lic;
        } elseif ($modal === 2) {
            $bucket[$k]['m2_modal_ampliacion'] += $area;
            $bucket[$k]['lic_modal_ampliacion'] += $lic;
        }
    };

    try {
        $sheets = macroResolveXlsxSheetTargets($tmpFile);
        $elicSheetPath = '';
        foreach ($sheets as $sh) {
            $norm = (string)($sh['norm'] ?? '');
            if ($norm === 'elic') {
                $elicSheetPath = (string)($sh['path'] ?? '');
                break;
            }
            if ($elicSheetPath === '' && str_contains($norm, 'elic')) {
                $elicSheetPath = (string)($sh['path'] ?? '');
            }
        }
        if ($elicSheetPath === '') {
            throw new RuntimeException('No se encontro la hoja ELIC en el anexo oficial.');
        }
        $sharedStrings = macroXlsxReadSharedStrings($tmpFile);
        macroStreamXlsxSheetRows(
            $tmpFile,
            $elicSheetPath,
            [1, 2, 3, 4, 5, 7, 12, 14],
            $sharedStrings,
            static function (array $row) use (&$monthAgg, $add, $scopesByCity, $startYear, $currentYear): void {
                $year = (int)(preg_replace('/\D+/', '', (string)($row[1] ?? '')) ?? '0');
                if ($year < $startYear || $year > ($currentYear + 1)) return;

                $monthRaw = trim((string)($row[2] ?? ''));
                $month = (int)(preg_replace('/\D+/', '', $monthRaw) ?? '0');
                if ($month < 1 || $month > 12) {
                    $monthToken = strtolower(substr(normalizeKey($monthRaw), 0, 3));
                    $month = daneMonthFromAbbrev($monthToken);
                }
                if ($month < 1 || $month > 12) return;

                $dept = preg_replace('/\D+/', '', (string)($row[3] ?? '')) ?? '';
                $mun = preg_replace('/\D+/', '', (string)($row[4] ?? '')) ?? '';
                if ($dept === '' || $mun === '') return;
                $dept = str_pad($dept, 2, '0', STR_PAD_LEFT);
                $mun = str_pad($mun, 3, '0', STR_PAD_LEFT);
                $city = $dept . $mun;

                $objTra = (int)(preg_replace('/\D+/', '', (string)($row[5] ?? '')) ?? '0');
                if ($objTra === 3) $objTra = 2;
                if ($objTra !== 1) $objTra = 2;
                $modal = (int)(preg_replace('/\D+/', '', (string)($row[7] ?? '')) ?? '0');
                $area = parseFloatLoose((string)($row[12] ?? ''));
                $lic = parseFloatLoose((string)($row[14] ?? ''));
                if ($area === null) $area = 0.0;
                if ($lic === null) $lic = 0.0;

                $add($monthAgg, 'NACIONAL', 'Nacional', $year, $month, (float)$area, (float)$lic, $objTra, $modal);
                if (isset($scopesByCity[$city])) {
                    $scope = $scopesByCity[$city];
                    $add($monthAgg, (string)$scope['code'], (string)$scope['name'], $year, $month, (float)$area, (float)$lic, $objTra, $modal);
                }
                if ($dept === '13') {
                    $add($monthAgg, 'BOLIVAR_TOTAL', 'Bolivar total', $year, $month, (float)$area, (float)$lic, $objTra, $modal);
                    if ($mun !== '001') {
                        $add($monthAgg, 'BOLIVAR_SIN_CARTAGENA', 'Bolivar sin Cartagena', $year, $month, (float)$area, (float)$lic, $objTra, $modal);
                    }
                }
            }
        );
    } finally {
        @unlink($tmpFile);
    }

    if (count($monthAgg) === 0) {
        throw new RuntimeException('ELIC no devolvio datos mensuales en la ventana de 10 anos.');
    }

    $indicatorId = (int)($indicator['id'] ?? 0);
    $deleteDetails = $db->prepare('DELETE FROM macro_licencias_mensual WHERE indicador_id=? AND periodo_anio>=?');
    if (!$deleteDetails) {
        throw new RuntimeException('No se pudo preparar limpieza local de licencias: ' . $db->error);
    }
    $deleteDetails->bind_param('ii', $indicatorId, $startYear);
    $deleteDetails->execute();
    $deleteDetails->close();

    $insDetails = $db->prepare(
        'INSERT INTO macro_licencias_mensual
         (indicador_id,periodo_anio,periodo_mes,scope_code,scope_nombre,m2_total,lic_total,m2_obj_nuevo,m2_obj_modificacion,lic_obj_nuevo,lic_obj_modificacion,m2_modal_nueva,m2_modal_ampliacion,lic_modal_nueva,lic_modal_ampliacion)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE
          scope_nombre=VALUES(scope_nombre),
          m2_total=VALUES(m2_total),
          lic_total=VALUES(lic_total),
          m2_obj_nuevo=VALUES(m2_obj_nuevo),
          m2_obj_modificacion=VALUES(m2_obj_modificacion),
          lic_obj_nuevo=VALUES(lic_obj_nuevo),
          lic_obj_modificacion=VALUES(lic_obj_modificacion),
          m2_modal_nueva=VALUES(m2_modal_nueva),
          m2_modal_ampliacion=VALUES(m2_modal_ampliacion),
          lic_modal_nueva=VALUES(lic_modal_nueva),
          lic_modal_ampliacion=VALUES(lic_modal_ampliacion),
          updated_at=NOW()'
    );

    if (!$insDetails) {
        throw new RuntimeException('No se pudo preparar carga local de licencias: ' . $db->error);
    }
    foreach ($monthAgg as $row) {
        $scopeCode = (string)$row['scope_code'];
        $scopeName = (string)$row['scope_name'];
        $year = (int)$row['year'];
        $month = (int)$row['month'];
        $m2Total = (float)$row['m2_total'];
        $licTotal = (float)$row['lic_total'];
        $m2Nuevo = (float)$row['m2_obj_nuevo'];
        $m2Mod = (float)$row['m2_obj_modificacion'];
        $licNuevo = (float)$row['lic_obj_nuevo'];
        $licMod = (float)$row['lic_obj_modificacion'];
        $m2ModalNueva = (float)$row['m2_modal_nueva'];
        $m2ModalAmp = (float)$row['m2_modal_ampliacion'];
        $licModalNueva = (float)$row['lic_modal_nueva'];
        $licModalAmp = (float)$row['lic_modal_ampliacion'];
        $insDetails->bind_param(
            'iiissdddddddddd',
            $indicatorId,
            $year,
            $month,
            $scopeCode,
            $scopeName,
            $m2Total,
            $licTotal,
            $m2Nuevo,
            $m2Mod,
            $licNuevo,
            $licMod,
            $m2ModalNueva,
            $m2ModalAmp,
            $licModalNueva,
            $licModalAmp
        );
        $insDetails->execute();
    }
    $insDetails->close();

    $existingMaxOrder = 0;
    $existingMap = [];
    $st = $db->prepare('SELECT periodo_anio,periodo_mes,valor,periodo_orden FROM macro_indicadores_valores WHERE indicador_id=?');
    if (!$st) {
        throw new RuntimeException('No se pudo leer historico de licencias: ' . $db->error);
    }
    $st->bind_param('i', $indicatorId);
    $st->execute();
    $existingRows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    foreach ($existingRows as $er) {
        $y = (int)($er['periodo_anio'] ?? 0);
        $m = (int)($er['periodo_mes'] ?? 0);
        if ($y < $startYear || $m < 1 || $m > 12) continue;
        $k = $y . '|' . $m . '|0';
        $existingMap[$k] = (float)($er['valor'] ?? 0.0);
        $existingMaxOrder = max($existingMaxOrder, (int)($er['periodo_orden'] ?? 0));
    }

    $nationalRows = [];
    $cartagenaRows = [];
    foreach ($monthAgg as $row) {
        if ((string)$row['scope_code'] === 'NACIONAL') {
            $nationalRows[] = $row;
        }
        if ((string)$row['scope_code'] !== 'CARTAGENA') continue;
        $cartagenaRows[] = $row;
    }
    usort($nationalRows, static function (array $a, array $b): int {
        $ao = ((int)$a['year'] * 100) + (int)$a['month'];
        $bo = ((int)$b['year'] * 100) + (int)$b['month'];
        return $ao <=> $bo;
    });
    usort($cartagenaRows, static function (array $a, array $b): int {
        $ao = ((int)$a['year'] * 100) + (int)$a['month'];
        $bo = ((int)$b['year'] * 100) + (int)$b['month'];
        return $ao <=> $bo;
    });
    $primaryRows = count($nationalRows) > 0 ? $nationalRows : $cartagenaRows;
    $primaryDetail = count($nationalRows) > 0
        ? 'DANE ELIC - Nacional m2'
        : 'DANE ELIC - Cartagena m2';
    $primaryObs = count($nationalRows) > 0
        ? 'Area licenciada mensual nacional (m2)'
        : 'Area licenciada mensual Cartagena (m2)';
    if (count($primaryRows) === 0) {
        throw new RuntimeException('ELIC no reporta registros nacionales/cartagena en la ventana configurada.');
    }

    $inserted = 0;
    $updated = 0;
    $unchanged = 0;
    $latestOrder = 0;
    $latestLabel = '';
    foreach ($primaryRows as $row) {
        $year = (int)$row['year'];
        $month = (int)$row['month'];
        $value = (float)$row['m2_total'];
        $order = periodOrder($year, $month, null, 'mensual');
        if ($order > $latestOrder) {
            $latestOrder = $order;
            $latestLabel = periodLabel($year, $month, null, 'mensual');
        }
        $k = $year . '|' . $month . '|0';
        $hasPrev = array_key_exists($k, $existingMap);
        if ($hasPrev && abs((float)$existingMap[$k] - $value) < 0.000001) {
            $unchanged++;
            continue;
        }
        upsertMacroValue(
            $db,
            $indicatorId,
            'mensual',
            $year,
            $month,
            null,
            $value,
            sprintf('%04d-%02d-01', $year, $month),
            $xlsxUrl,
            $primaryDetail,
            $primaryObs
        );
        if ($hasPrev) $updated++;
        else $inserted++;
    }

    $cycleSync = [
        'cycle_rows' => 0,
        'cycle_years' => 0,
        'cycle_errors' => '',
        'cycle_source_url' => '',
    ];
    try {
        $cycleSync = syncLicenciasConstructionCycleSeries($db, $indicator, $monthAgg, 10);
    } catch (Throwable $e) {
        $cycleSync['cycle_errors'] = trim((string)$e->getMessage());
    }

    return array_merge([
        'xlsx_url' => $xlsxUrl,
        'source_page' => (string)$resolved['source_page'],
        'inserted' => $inserted,
        'updated' => $updated,
        'unchanged' => $unchanged,
        'latest_label' => $latestLabel,
        'latest_order' => $latestOrder,
        'has_new_period' => $latestOrder > $existingMaxOrder,
        'rows_scopes' => count($monthAgg),
    ], $cycleSync);
}

function constructionDivisionCodeFromRaw(string $raw): ?string
{
    $norm = strtoupper(trim($raw));
    if ($norm === '') return null;
    $norm = preg_replace('/[^A-Z0-9]+/', '', $norm) ?? '';
    if ($norm === '') return null;
    if (in_array($norm, ['F01', 'F1', '41', '4101'], true)) return '41';
    if (in_array($norm, ['F02', 'F2', '42', '4201'], true)) return '42';
    if (in_array($norm, ['F03', 'F3', '43', '4301'], true)) return '43';
    return null;
}

function parseDaneConstructionDivisionsQuarterlyLevels(string $xlsxBinary): array
{
    loadXlsxParserLib();
    $tmpFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dane_pib_div_' . bin2hex(random_bytes(8)) . '.xlsx';
    file_put_contents($tmpFile, $xlsxBinary);
    try {
        $book = xlsxReadSheets($tmpFile);
    } finally {
        @unlink($tmpFile);
    }
    if (!is_array($book) || count($book) === 0) {
        throw new RuntimeException('El anexo de produccion DANE no contiene hojas legibles.');
    }

    $rows = null;
    if (isset($book['Cuadro 2']) && is_array($book['Cuadro 2'])) {
        $rows = $book['Cuadro 2'];
    } else {
        foreach ($book as $sheetName => $sheetRows) {
            if (!is_array($sheetRows)) continue;
            $norm = normalizeKey((string)$sheetName);
            if (str_contains($norm, 'cuadro 2')) {
                $rows = $sheetRows;
                break;
            }
        }
    }
    if (!is_array($rows) || count($rows) === 0) {
        throw new RuntimeException('No se encontro la hoja "Cuadro 2" en el anexo DANE de produccion.');
    }

    $rowNums = array_keys($rows);
    sort($rowNums, SORT_NUMERIC);
    $yearRow = 0;
    $quarterRow = 0;
    foreach ($rowNums as $rnum) {
        $row = $rows[$rnum] ?? null;
        if (!is_array($row)) continue;
        $countYears = 0;
        foreach ($row as $c => $v) {
            if ((int)$c < 4) continue;
            $txt = trim((string)$v);
            if (preg_match('/^((?:19|20)\d{2})(?:\s*[a-z]{0,3})?$/i', $txt) === 1) {
                $countYears++;
            }
        }
        if ($countYears >= 4) {
            $yearRow = (int)$rnum;
            break;
        }
    }
    if ($yearRow <= 0) {
        throw new RuntimeException('No se detecto fila de anos para divisiones 41/42/43 en DANE.');
    }
    foreach ($rowNums as $rnum) {
        if ((int)$rnum <= $yearRow) continue;
        $row = $rows[$rnum] ?? null;
        if (!is_array($row)) continue;
        $qCount = 0;
        foreach ($row as $c => $v) {
            if ((int)$c < 4) continue;
            $q = daneQuarterFromToken((string)$v);
            if ($q >= 1 && $q <= 4) $qCount++;
        }
        if ($qCount >= 4) {
            $quarterRow = (int)$rnum;
            break;
        }
    }
    if ($quarterRow <= 0) {
        throw new RuntimeException('No se detecto fila de trimestres para divisiones 41/42/43 en DANE.');
    }

    $yearStarts = [];
    foreach (($rows[$yearRow] ?? []) as $c => $v) {
        $col = (int)$c;
        if ($col < 4) continue;
        $txt = trim((string)$v);
        if (preg_match('/^((?:19|20)\d{2})(?:\s*[a-z]{0,3})?$/i', $txt, $m) === 1) {
            $yearStarts[$col] = (int)$m[1];
        }
    }
    ksort($yearStarts, SORT_NUMERIC);
    $periodMap = [];
    foreach ($yearStarts as $startCol => $year) {
        for ($i = 0; $i < 4; $i++) {
            $col = (int)$startCol + $i;
            $qToken = trim((string)(($rows[$quarterRow][$col] ?? '') ?: ''));
            $q = daneQuarterFromToken($qToken);
            if ($q < 1 || $q > 4) $q = $i + 1;
            if ($q < 1 || $q > 4) continue;
            $periodMap[$col] = ['year' => $year, 'quarter' => $q];
        }
    }
    if (count($periodMap) < 20) {
        throw new RuntimeException('No se pudo construir mapa trimestral de divisiones 41/42/43.');
    }

    $codeCol = 3;
    foreach ([2, 3, 4, 5] as $candCol) {
        $found = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $code = constructionDivisionCodeFromRaw((string)($row[$candCol] ?? ''));
            if ($code === null) continue;
            $found[$code] = true;
        }
        if (count($found) >= 3) {
            $codeCol = $candCol;
            break;
        }
    }
    $conceptCol = $codeCol + 1;
    $levelsByCode = [];
    $conceptByCode = [];
    foreach ($rowNums as $rnum) {
        if ((int)$rnum <= $quarterRow) continue;
        $row = $rows[$rnum] ?? null;
        if (!is_array($row)) continue;

        $t1 = normalizeKey((string)($row[1] ?? ''));
        $t2 = normalizeKey((string)($row[2] ?? ''));
        $t3 = normalizeKey((string)($row[3] ?? ''));
        $t4 = normalizeKey((string)($row[4] ?? ''));
        if (
            str_starts_with($t1, 'fuente')
            || str_starts_with($t2, 'fuente')
            || str_starts_with($t3, 'fuente')
            || str_starts_with($t4, 'fuente')
            || str_contains($t1, 'tasa de crecimiento')
            || str_contains($t2, 'tasa de crecimiento')
            || str_contains($t3, 'tasa de crecimiento')
            || str_contains($t4, 'tasa de crecimiento')
        ) {
            break;
        }

        $code = constructionDivisionCodeFromRaw((string)($row[$codeCol] ?? ''));
        if ($code === null) continue;
        $concept = trim((string)($row[$conceptCol] ?? ''));
        if ($concept !== '' && !isset($conceptByCode[$code])) {
            $conceptByCode[$code] = $concept;
        }
        foreach ($periodMap as $col => $meta) {
            $value = parseFloatLoose((string)($row[$col] ?? ''));
            if ($value === null || !is_finite($value)) continue;
            $k = (int)$meta['year'] . '|' . (int)$meta['quarter'];
            $levelsByCode[$code][$k] = (float)$value;
        }
    }

    foreach (['41', '42', '43'] as $code) {
        if (count((array)($levelsByCode[$code] ?? [])) < 16) {
            throw new RuntimeException('No hay niveles trimestrales suficientes para Division ' . $code . ' en anexo DANE.');
        }
    }

    return [
        'levels' => $levelsByCode,
        'concepts' => $conceptByCode,
    ];
}

function buildAnnualYoYFromQuarterLevels(array $levelsByCode, int $startYear): array
{
    $out = [];
    foreach ($levelsByCode as $code => $map) {
        if (!is_array($map) || count($map) === 0) continue;
        $byYear = [];
        foreach ($map as $k => $v) {
            [$yy, $qq] = array_pad(explode('|', (string)$k), 2, '0');
            $year = (int)$yy;
            $quarter = (int)$qq;
            $value = parseFloatLoose((string)$v);
            if ($year < 1900 || $quarter < 1 || $quarter > 4 || $value === null || !is_finite($value)) continue;
            if (!isset($byYear[$year])) $byYear[$year] = [];
            $byYear[$year][$quarter] = (float)$value;
        }
        if (count($byYear) === 0) continue;
        ksort($byYear, SORT_NUMERIC);

        $series = [];
        foreach ($byYear as $year => $qMap) {
            $currQ = isset($qMap[4]) ? 4 : max(array_keys($qMap));
            $currVal = (float)($qMap[$currQ] ?? 0.0);
            $prevYear = (int)$year - 1;
            if (!isset($byYear[$prevYear])) continue;
            $prevMap = $byYear[$prevYear];
            $prevVal = isset($prevMap[$currQ]) ? (float)$prevMap[$currQ] : null;
            if ($prevVal === null || abs($prevVal) < 0.000001) continue;
            $yoy = (($currVal / $prevVal) - 1.0) * 100.0;
            if (!is_finite($yoy) || abs($yoy) > 300.0) continue;
            if ((int)$year < $startYear) continue;
            $series[(int)$year] = (float)$yoy;
        }
        if (count($series) > 0) {
            $out[(string)$code] = $series;
        }
    }
    return $out;
}

function buildCartagenaProxyAnnualYoYFromLicenciasAgg(array $monthAgg, int $startYear): array
{
    $yearBase = [];
    foreach ($monthAgg as $row) {
        if (!is_array($row)) continue;
        $scope = strtoupper(trim((string)($row['scope_code'] ?? '')));
        if ($scope !== 'CARTAGENA') continue;
        $year = (int)($row['year'] ?? 0);
        if ($year < ($startYear - 1)) continue;
        if (!isset($yearBase[$year])) {
            $yearBase[$year] = [
                'PRX_41' => 0.0, // edificaciones (objeto nuevo)
                'PRX_42' => 0.0, // proxy debil para obras civiles (modalidad ampliacion)
                'PRX_43' => 0.0, // actividades especializadas (objeto modificacion)
            ];
        }
        $yearBase[$year]['PRX_41'] += (float)($row['m2_obj_nuevo'] ?? 0.0);
        $yearBase[$year]['PRX_42'] += (float)($row['m2_modal_ampliacion'] ?? 0.0);
        $yearBase[$year]['PRX_43'] += (float)($row['m2_obj_modificacion'] ?? 0.0);
    }
    if (count($yearBase) === 0) return [];
    ksort($yearBase, SORT_NUMERIC);

    $seriesOut = [
        'PRX_41' => [],
        'PRX_42' => [],
        'PRX_43' => [],
    ];
    foreach (array_keys($seriesOut) as $serieCode) {
        $prev = null;
        foreach ($yearBase as $year => $vals) {
            $current = (float)($vals[$serieCode] ?? 0.0);
            if ($prev === null) {
                $prev = $current;
                continue;
            }
            if ((int)$year < $startYear) {
                $prev = $current;
                continue;
            }
            if (abs((float)$prev) < 0.000001) {
                $prev = $current;
                continue;
            }
            $yoy = (($current / (float)$prev) - 1.0) * 100.0;
            if (!is_finite($yoy) || abs($yoy) > 500.0) {
                $prev = $current;
                continue;
            }
            $seriesOut[$serieCode][(int)$year] = (float)$yoy;
            $prev = $current;
        }
    }
    return $seriesOut;
}

function syncLicenciasConstructionCycleSeries(mysqli $db, array $indicator, array $monthAgg, int $yearsWindow = 10): array
{
    $indicatorId = (int)($indicator['id'] ?? 0);
    if ($indicatorId <= 0) {
        throw new RuntimeException('Indicador LICENCIAS invalido para sincronizar ciclo 41/42/43.');
    }
    if (!tableExists($db, 'macro_construccion_ciclo_anual')) {
        return [
            'cycle_rows' => 0,
            'cycle_years' => 0,
            'cycle_errors' => 'No existe tabla local de ciclo 41/42/43.',
            'cycle_source_url' => '',
        ];
    }

    $yearsWindow = max(6, min(15, $yearsWindow));
    $currentYear = (int)date('Y');
    $startYear = $currentYear - ($yearsWindow - 1);
    $errors = [];
    $sourceUrl = '';

    $nationalSeries = [];
    $nationalConcepts = [];
    try {
        $resolved = resolveDanePibXlsxUrl('https://www.dane.gov.co/index.php/estadisticas-por-tema/cuentas-nacionales/cuentas-nacionales-trimestrales/historicos-producto-interno-bruto-pib');
        $sourceUrl = (string)($resolved['xlsx_url'] ?? '');
        $pibRaw = remoteFetchLarge($sourceUrl !== '' ? $sourceUrl : (string)($indicator['fuente_url'] ?? ''), 180);
        $parsed = parseDaneConstructionDivisionsQuarterlyLevels($pibRaw);
        $nationalSeries = buildAnnualYoYFromQuarterLevels((array)($parsed['levels'] ?? []), $startYear);
        $nationalConcepts = is_array($parsed['concepts'] ?? null) ? (array)$parsed['concepts'] : [];
    } catch (Throwable $e) {
        $errors[] = 'Nacional 41/42/43: ' . $e->getMessage();
    }

    $proxySeries = buildCartagenaProxyAnnualYoYFromLicenciasAgg($monthAgg, $startYear);
    if (count($proxySeries) === 0) {
        $errors[] = 'Proxy Cartagena: no hay base anual suficiente desde licencias municipales.';
    }

    $stDel = $db->prepare('DELETE FROM macro_construccion_ciclo_anual WHERE indicador_id=? AND periodo_anio>=?');
    if ($stDel) {
        $stDel->bind_param('ii', $indicatorId, $startYear);
        $stDel->execute();
        $stDel->close();
    }

    $stUp = $db->prepare(
        "INSERT INTO macro_construccion_ciclo_anual
         (indicador_id,periodo_anio,serie_code,serie_nombre,grupo_code,valor,calidad_tag,calidad_detalle,fuente_url,observaciones)
         VALUES (?,?,?,?,?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE
          serie_nombre=VALUES(serie_nombre),
          grupo_code=VALUES(grupo_code),
          valor=VALUES(valor),
          calidad_tag=VALUES(calidad_tag),
          calidad_detalle=VALUES(calidad_detalle),
          fuente_url=VALUES(fuente_url),
          observaciones=VALUES(observaciones),
          updated_at=CURRENT_TIMESTAMP"
    );
    if (!$stUp) {
        return [
            'cycle_rows' => 0,
            'cycle_years' => 0,
            'cycle_errors' => 'No se pudo preparar upsert de ciclo 41/42/43.',
            'cycle_source_url' => $sourceUrl,
        ];
    }

    $natDefs = [
        '41' => ['code' => 'NAT_41', 'name' => 'Nacional Div. 41 - Edificaciones'],
        '42' => ['code' => 'NAT_42', 'name' => 'Nacional Div. 42 - Obras civiles'],
        '43' => ['code' => 'NAT_43', 'name' => 'Nacional Div. 43 - Especializadas'],
    ];
    $proxyDefs = [
        'PRX_41' => ['name' => 'Cartagena proxy Div. 41 - Edificaciones', 'quality' => 'Alta', 'quality_note' => 'Proxy alto: ELIC capta directamente m2 de edificaciones (objeto nuevo).'],
        'PRX_42' => ['name' => 'Cartagena proxy Div. 42 - Obras civiles', 'quality' => 'Baja', 'quality_note' => 'Proxy bajo: ELIC no mide obras civiles; se usa modalidad ampliacion como aproximacion operativa.'],
        'PRX_43' => ['name' => 'Cartagena proxy Div. 43 - Especializadas', 'quality' => 'Media', 'quality_note' => 'Proxy medio: objeto modificacion captura parte de actividades especializadas.'],
    ];

    $rowsCount = 0;
    $yearsSet = [];
    try {
        foreach ($natDefs as $natCode => $cfg) {
            $series = is_array($nationalSeries[$natCode] ?? null) ? (array)$nationalSeries[$natCode] : [];
            if (count($series) === 0) continue;
            foreach ($series as $year => $value) {
                $yy = (int)$year;
                $vv = parseFloatLoose((string)$value);
                if ($yy < $startYear || $vv === null || !is_finite($vv)) continue;
                $serieCode = (string)$cfg['code'];
                $serieName = (string)$cfg['name'];
                $grupoCode = 'NACIONAL';
                $qualityTag = 'Oficial';
                $qualityDetail = 'Serie oficial DANE (CIIU Rev.4 A.C., division nacional).';
                $fUrl = $sourceUrl;
                $obs = trim((string)($nationalConcepts[$natCode] ?? ''));
                $stUp->bind_param('iisssdssss', $indicatorId, $yy, $serieCode, $serieName, $grupoCode, $vv, $qualityTag, $qualityDetail, $fUrl, $obs);
                $stUp->execute();
                $rowsCount++;
                $yearsSet[$yy] = true;
            }
        }

        $proxyUrl = trim((string)($indicator['fuente_url'] ?? ''));
        foreach ($proxyDefs as $serieCode => $cfg) {
            $series = is_array($proxySeries[$serieCode] ?? null) ? (array)$proxySeries[$serieCode] : [];
            if (count($series) === 0) continue;
            foreach ($series as $year => $value) {
                $yy = (int)$year;
                $vv = parseFloatLoose((string)$value);
                if ($yy < $startYear || $vv === null || !is_finite($vv)) continue;
                $serieName = (string)$cfg['name'];
                $grupoCode = 'CART_PROXY';
                $qualityTag = (string)$cfg['quality'];
                $qualityDetail = (string)$cfg['quality_note'];
                $obs = 'Proxy Cartagena anual derivado de tabla local ELIC.';
                $stUp->bind_param('iisssdssss', $indicatorId, $yy, $serieCode, $serieName, $grupoCode, $vv, $qualityTag, $qualityDetail, $proxyUrl, $obs);
                $stUp->execute();
                $rowsCount++;
                $yearsSet[$yy] = true;
            }
        }
    } finally {
        $stUp->close();
    }

    return [
        'cycle_rows' => $rowsCount,
        'cycle_years' => count($yearsSet),
        'cycle_errors' => implode(' | ', $errors),
        'cycle_source_url' => $sourceUrl,
    ];
}

function scoreDaneFiviMunicipalXlsxLink(string $url): int
{
    $path = (string)(parse_url($url, PHP_URL_PATH) ?? $url);
    $base = basename($path);
    if (preg_match('/\.xlsx$/i', $base) !== 1) return -1;
    $normPath = strtolower($path);
    if (!str_contains($normPath, '/fivi/')) return -1;
    $normBase = normalizeKey($base);
    if (!str_contains(str_replace(' ', '', $normBase), 'serietipobasemun')) return -1;

    $score = 10000;
    if (str_contains($normPath, '/files/operaciones/fivi/')) $score += 100000;
    if (preg_match('/(I{1,3}|IV)\s*trim(?:estre)?\s*(20\d{2})/i', $base, $m) === 1) {
        $q = daneQuarterFromToken((string)$m[1]);
        $y = (int)$m[2];
        $score += ($y * 10) + max(0, $q);
    }
    return $score;
}

function resolveDaneFiviMunicipalXlsxUrl(string $sourceUrl): array
{
    $sourceUrl = trim($sourceUrl);
    if ($sourceUrl === '') {
        $sourceUrl = 'https://www.dane.gov.co/index.php/estadisticas-por-tema-2/construccion/financiacion-de-vivienda/financiacion-de-vivienda';
    }
    if (preg_match('/\.xlsx(?:\?|$)/i', $sourceUrl) === 1) {
        return ['xlsx_url' => $sourceUrl, 'source_page' => $sourceUrl];
    }

    $pages = [
        $sourceUrl,
        'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/financiacion-de-vivienda',
        'https://www.dane.gov.co/index.php/estadisticas-por-tema-2/construccion/financiacion-de-vivienda/financiacion-de-vivienda',
    ];
    $pages = array_values(array_unique(array_filter(array_map('trim', $pages), static fn(string $u): bool => $u !== '')));

    $best = '';
    $bestScore = -1;
    $bestPage = $sourceUrl;
    foreach ($pages as $pageUrl) {
        try {
            $html = remoteFetch($pageUrl);
        } catch (Throwable $e) {
            continue;
        }
        $htmlNorm = str_replace(['\\/', '\u002F'], '/', $html);
        preg_match_all('/(?:https?:\/\/(?:www\.)?dane\.gov\.co)?\/files\/operaciones\/FIVI\/[^"\'\s>]+\.xlsx/i', $htmlNorm, $m);
        $rawLinks = array_values(array_unique($m[0] ?? []));
        foreach ($rawLinks as $rawLink) {
            $link = str_starts_with($rawLink, 'http') ? $rawLink : ('https://www.dane.gov.co' . $rawLink);
            $score = scoreDaneFiviMunicipalXlsxLink($link);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $link;
                $bestPage = $pageUrl;
            }
        }
    }
    if ($best !== '') {
        return ['xlsx_url' => $best, 'source_page' => $bestPage];
    }

    $roman = [4 => 'IV', 3 => 'III', 2 => 'II', 1 => 'I'];
    $yearNow = (int)date('Y');
    for ($y = $yearNow; $y >= $yearNow - 4; $y--) {
        for ($q = 4; $q >= 1; $q--) {
            $cand = 'https://www.dane.gov.co/files/operaciones/FIVI/anex-FIVI-SerieTipoBaseMun-' . $roman[$q] . 'trim' . $y . '.xlsx';
            if (urlExistsLight($cand)) {
                return ['xlsx_url' => $cand, 'source_page' => $sourceUrl];
            }
        }
    }
    throw new RuntimeException('No se encontro anexo FIVI municipal en DANE.');
}

function syncDaneFiviMunicipalCreditosIndicator(mysqli $db, array $indicator): array
{
    $resolved = resolveDaneFiviMunicipalXlsxUrl((string)($indicator['fuente_url'] ?? ''));
    $xlsxUrl = (string)$resolved['xlsx_url'];
    $xlsxRaw = remoteFetchLargeCached($xlsxUrl, 240);
    if (strlen($xlsxRaw) > (55 * 1024 * 1024)) {
        throw new RuntimeException('El anexo FIVI municipal excede el tamano permitido para sincronizacion segura.');
    }
    $tmpFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dane_fivi_mun_' . bin2hex(random_bytes(8)) . '.xlsx';
    file_put_contents($tmpFile, $xlsxRaw);

    $currentYear = (int)date('Y');
    $startYear = $currentYear - 5;
    $municipioToScope = [
        '13001' => 'CARTAGENA',
        '08001' => 'BARRANQUILLA',
        '47001' => 'SANTAMARTA',
        '11001' => 'BOGOTA',
        '05001' => 'MEDELLIN',
    ];
    $scopeNames = accessibilityCityBenchmarkScopes();
    $quarterAgg = [];
    $annualAgg = [];
    $append = static function (array &$qAgg, array &$aAgg, string $scopeCode, int $year, int $quarter, float $value): void {
        $qKey = $scopeCode . '|' . $year . '|' . $quarter;
        if (!isset($qAgg[$qKey])) $qAgg[$qKey] = 0.0;
        $qAgg[$qKey] += $value;

        $aKey = $scopeCode . '|' . $year;
        if (!isset($aAgg[$aKey])) $aAgg[$aKey] = 0.0;
        $aAgg[$aKey] += $value;
    };

    try {
        $sheets = macroResolveXlsxSheetTargets($tmpFile);
        $creditSheetPath = '';
        foreach ($sheets as $sh) {
            $norm = (string)($sh['norm'] ?? '');
            if ($norm === 'serie creditos hipotecarios') {
                $creditSheetPath = (string)($sh['path'] ?? '');
                break;
            }
            if (
                $creditSheetPath === ''
                && str_contains($norm, 'serie')
                && str_contains($norm, 'creditos')
                && str_contains($norm, 'hipotecarios')
            ) {
                $creditSheetPath = (string)($sh['path'] ?? '');
            }
        }
        if ($creditSheetPath === '') {
            throw new RuntimeException('No se encontro la hoja de serie de creditos hipotecarios en el anexo FIVI municipal.');
        }

        $sharedStrings = macroXlsxReadSharedStrings($tmpFile);
        macroStreamXlsxSheetRows(
            $tmpFile,
            $creditSheetPath,
            [1, 2, 6, 20],
            $sharedStrings,
            static function (array $row) use (
                &$quarterAgg,
                &$annualAgg,
                $append,
                $municipioToScope,
                $startYear,
                $currentYear
            ): void {
                $year = (int)(preg_replace('/\D+/', '', (string)($row[1] ?? '')) ?? '0');
                $quarter = (int)(preg_replace('/\D+/', '', (string)($row[2] ?? '')) ?? '0');
                if ($year < $startYear || $year > ($currentYear + 1)) return;
                if ($quarter < 1 || $quarter > 4) return;

                $munDigits = preg_replace('/\D+/', '', (string)($row[6] ?? '')) ?? '';
                if ($munDigits === '') return;
                if (strlen($munDigits) > 5) $munDigits = substr($munDigits, -5);
                $munCode = str_pad($munDigits, 5, '0', STR_PAD_LEFT);
                if ($munCode === '00000') return;

                $value = parseFloatLoose((string)($row[20] ?? ''));
                if ($value === null || !is_finite($value) || $value <= 0.0) return;

                $append($quarterAgg, $annualAgg, 'NACIONAL', $year, $quarter, (float)$value);
                if (isset($municipioToScope[$munCode])) {
                    $append($quarterAgg, $annualAgg, (string)$municipioToScope[$munCode], $year, $quarter, (float)$value);
                }
                if (str_starts_with($munCode, '13')) {
                    $append($quarterAgg, $annualAgg, 'BOLIVAR_TOTAL', $year, $quarter, (float)$value);
                }
            }
        );
    } finally {
        @unlink($tmpFile);
    }

    if (count($quarterAgg) === 0) {
        throw new RuntimeException('FIVI municipal no devolvio datos utiles en la ventana de 5 anos.');
    }

    $indicatorId = (int)($indicator['id'] ?? 0);
    $existingMaxOrder = 0;
    $existingMap = [];
    $st = $db->prepare('SELECT periodo_anio,periodo_trimestre,valor,periodo_orden FROM macro_indicadores_valores WHERE indicador_id=?');
    if (!$st) {
        throw new RuntimeException('No se pudo leer historico local de creditos: ' . $db->error);
    }
    $st->bind_param('i', $indicatorId);
    $st->execute();
    $existingRows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    foreach ($existingRows as $er) {
        $y = (int)($er['periodo_anio'] ?? 0);
        $q = (int)($er['periodo_trimestre'] ?? 0);
        if ($y < $startYear || $q < 1 || $q > 4) continue;
        $k = $y . '|' . $q;
        $existingMap[$k] = (float)($er['valor'] ?? 0.0);
        $existingMaxOrder = max($existingMaxOrder, (int)($er['periodo_orden'] ?? 0));
    }

    $cartRows = [];
    foreach ($quarterAgg as $k => $v) {
        if (!str_starts_with($k, 'CARTAGENA|')) continue;
        $parts = explode('|', $k);
        if (count($parts) !== 3) continue;
        $cartRows[] = [
            'year' => (int)$parts[1],
            'quarter' => (int)$parts[2],
            'value' => (float)$v,
        ];
    }
    usort($cartRows, static function (array $a, array $b): int {
        $ao = ((int)$a['year'] * 10) + (int)$a['quarter'];
        $bo = ((int)$b['year'] * 10) + (int)$b['quarter'];
        return $ao <=> $bo;
    });
    if (count($cartRows) === 0) {
        throw new RuntimeException('FIVI municipal no reporta filas Cartagena en la ventana configurada.');
    }

    $inserted = 0;
    $updated = 0;
    $unchanged = 0;
    $latestOrder = 0;
    $latestLabel = 'N/D';
    foreach ($cartRows as $row) {
        $year = (int)$row['year'];
        $quarter = (int)$row['quarter'];
        $value = (float)$row['value'];
        $order = periodOrder($year, null, $quarter, 'trimestral');
        if ($order > $latestOrder) {
            $latestOrder = $order;
            $latestLabel = periodLabel($year, null, $quarter, 'trimestral');
        }
        $key = $year . '|' . $quarter;
        $hasPrev = array_key_exists($key, $existingMap);
        if ($hasPrev && abs((float)$existingMap[$key] - $value) < 0.000001) {
            $unchanged++;
            continue;
        }
        upsertMacroValue(
            $db,
            $indicatorId,
            'trimestral',
            $year,
            null,
            $quarter,
            $value,
            sprintf('%04d-%02d-01', $year, (($quarter - 1) * 3) + 1),
            $xlsxUrl,
            'DANE FIVI serie municipal - Cartagena',
            'Desembolsos trimestrales de creditos hipotecarios en pesos corrientes.'
        );
        if ($hasPrev) $updated++;
        else $inserted++;
    }

    $benchmarkRows = 0;
    if (tableExists($db, 'macro_accesibilidad_ciudad_anual')) {
        $stDel = $db->prepare('DELETE FROM macro_accesibilidad_ciudad_anual WHERE indicador_id=? AND periodo_anio>=?');
        if ($stDel) {
            $stDel->bind_param('ii', $indicatorId, $startYear);
            $stDel->execute();
            $stDel->close();
        }
        $stCmp = $db->prepare(
            "INSERT INTO macro_accesibilidad_ciudad_anual
             (indicador_id,periodo_anio,scope_code,scope_nombre,valor,observaciones)
             VALUES (?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
               scope_nombre=VALUES(scope_nombre),
               valor=VALUES(valor),
               observaciones=VALUES(observaciones),
               updated_at=CURRENT_TIMESTAMP"
        );
        if ($stCmp) {
            foreach ($annualAgg as $k => $value) {
                $parts = explode('|', $k);
                if (count($parts) !== 2) continue;
                $scopeCode = (string)$parts[0];
                $year = (int)$parts[1];
                if (!isset($scopeNames[$scopeCode])) continue;
                if ($year < $startYear || $year > ($currentYear + 1)) continue;
                $scopeName = (string)$scopeNames[$scopeCode];
                $obs = 'Suma anual de desembolsos trimestrales desde anexo FIVI serie tipo base municipal.';
                $val = (float)$value;
                $stCmp->bind_param('iissds', $indicatorId, $year, $scopeCode, $scopeName, $val, $obs);
                $stCmp->execute();
                $benchmarkRows++;
            }
            $stCmp->close();
        }
    }

    return [
        'xlsx_url' => $xlsxUrl,
        'source_page' => (string)$resolved['source_page'],
        'inserted' => $inserted,
        'updated' => $updated,
        'unchanged' => $unchanged,
        'latest_label' => $latestLabel,
        'latest_order' => $latestOrder,
        'has_new_period' => $latestOrder > $existingMaxOrder,
        'benchmark_rows' => $benchmarkRows,
        'has_cartagena_rows' => true,
        'source_url_direct' => $xlsxUrl,
    ];
}

function scoreDaneIcocedXlsxLink(string $url): int
{
    $path = (string)(parse_url($url, PHP_URL_PATH) ?? $url);
    $base = basename($path);
    $normPath = strtolower($path);
    $score = 0;
    if (str_contains($normPath, '/files/operaciones/icoced/')) $score += 100000;
    if (str_contains($normPath, '/files/investigaciones/boletines/icoced/')) $score += 50000;
    if (preg_match('/(?:anex-icoced-|anexos_icoced_)(ene|feb|mar|abr|may|jun|jul|ago|sep|oct|nov|dic)(20\d{2})\.xlsx/i', $base, $m) === 1) {
        $month = daneMonthFromAbbrev((string)$m[1]);
        $year = (int)$m[2];
        return $score + ($year * 100) + $month + 10000;
    }
    return -1;
}

function resolveDaneIcocedXlsxUrl(string $sourceUrl): array
{
    $sourceUrl = trim($sourceUrl);
    if ($sourceUrl === '') {
        $sourceUrl = 'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-costos-de-la-construccion-de-edificaciones-icoced/historicos-indice-de-costos-de-la-construccion-de-edificaciones-icoced';
    }
    if (preg_match('/\.xlsx(?:\?|$)/i', $sourceUrl) === 1) {
        return ['xlsx_url' => $sourceUrl, 'source_page' => $sourceUrl];
    }

    $pages = [
        $sourceUrl,
        'https://www.dane.gov.co/index.php/estadisticas-por-tema/precios-y-costos/indice-de-costos-de-la-construccion-de-edificaciones-icoced',
        'https://www.dane.gov.co/index.php/estadisticas-por-tema/precios-y-costos/indice-de-costos-de-la-construccion-de-edificaciones-icoced/indice-de-costos-de-la-construccion-de-edificaciones-icoced-historicos',
        'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-costos-de-la-construccion-de-edificaciones-icoced',
        'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-costos-de-la-construccion-de-edificaciones-icoced/historicos-indice-de-costos-de-la-construccion-de-edificaciones-icoced',
    ];
    $pages = array_values(array_unique(array_filter(array_map('trim', $pages), static fn(string $u): bool => $u !== '')));

    $best = '';
    $bestScore = -1;
    $bestPage = $sourceUrl;
    foreach ($pages as $pageUrl) {
        try {
            $html = remoteFetch($pageUrl);
        } catch (Throwable $e) {
            continue;
        }
        $htmlNorm = str_replace(['\\/', '\u002F'], '/', $html);
        preg_match_all('/(?:https?:\/\/(?:www\.)?dane\.gov\.co)?\/files\/(?:operaciones\/ICOCED|investigaciones\/boletines\/icoced)\/[^"\'\s>]+\.xlsx/i', $htmlNorm, $m);
        $rawLinks = array_values(array_unique($m[0] ?? []));
        foreach ($rawLinks as $rawLink) {
            $link = str_starts_with($rawLink, 'http') ? $rawLink : ('https://www.dane.gov.co' . $rawLink);
            $score = scoreDaneIcocedXlsxLink($link);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $link;
                $bestPage = $pageUrl;
            }
        }
    }
    if ($best !== '') {
        return ['xlsx_url' => $best, 'source_page' => $bestPage];
    }

    $abbr = [1 => 'ene', 2 => 'feb', 3 => 'mar', 4 => 'abr', 5 => 'may', 6 => 'jun', 7 => 'jul', 8 => 'ago', 9 => 'sep', 10 => 'oct', 11 => 'nov', 12 => 'dic'];
    $yearNow = (int)date('Y');
    for ($y = $yearNow; $y >= $yearNow - 5; $y--) {
        for ($m = 12; $m >= 1; $m--) {
            $cand1 = 'https://www.dane.gov.co/files/operaciones/ICOCED/anex-ICOCED-' . $abbr[$m] . $y . '.xlsx';
            if (urlExistsLight($cand1)) {
                return ['xlsx_url' => $cand1, 'source_page' => $sourceUrl];
            }
            $cand2 = 'https://www.dane.gov.co/files/investigaciones/boletines/icoced/anexos_icoced_' . $abbr[$m] . $y . '.xlsx';
            if (urlExistsLight($cand2)) {
                return ['xlsx_url' => $cand2, 'source_page' => $sourceUrl];
            }
        }
    }
    throw new RuntimeException('No se encontro anexo ICOCED en DANE.');
}

function parseDaneIcocedAnexo1AnnualSeries(array $rows, int $annualCol): array
{
    $points = [];
    $currentYear = 0;
    foreach ($rows as $rowNum => $row) {
        if (!is_array($row)) continue;
        $yearRaw = trim((string)($row[1] ?? ''));
        if (preg_match('/^(?:19|20)\d{2}$/', $yearRaw) === 1) {
            $currentYear = (int)$yearRaw;
        }
        if ($currentYear < 2000) continue;
        $month = daneMonthFromText((string)($row[2] ?? ''));
        if ($month < 1 || $month > 12) continue;
        $value = parseFloatLoose((string)($row[$annualCol] ?? ''));
        if ($value === null || !is_finite($value)) continue;
        if (abs($value) > 80.0) continue;
        $key = $currentYear . '|' . $month;
        $points[$key] = [
            'year' => $currentYear,
            'month' => $month,
            'value' => (float)$value,
            'row' => (int)$rowNum,
        ];
    }
    if (count($points) < 12) {
        throw new RuntimeException('Anexo 1 ICOCED sin suficientes puntos para construir serie anual.');
    }
    $list = array_values($points);
    usort($list, static function (array $a, array $b): int {
        $oa = ((int)$a['year'] * 100) + (int)$a['month'];
        $ob = ((int)$b['year'] * 100) + (int)$b['month'];
        if ($oa !== $ob) return $oa <=> $ob;
        return ((int)$a['row']) <=> ((int)$b['row']);
    });
    return $list;
}

function parseDaneIcocedAnexo72AnnualMap(array $rows): array
{
    $rowYears = is_array($rows[6] ?? null) ? $rows[6] : [];
    $rowMonths = is_array($rows[7] ?? null) ? $rows[7] : [];
    $rowKinds = is_array($rows[9] ?? null) ? $rows[9] : [];
    $yearAnchors = [];
    foreach ($rowYears as $col => $v) {
        $txt = trim((string)$v);
        if (preg_match('/^(?:19|20)\d{2}$/', $txt) !== 1) continue;
        $yearAnchors[(int)$col] = (int)$txt;
    }
    if (count($yearAnchors) === 0) {
        throw new RuntimeException('No se detectaron anclas de ano en anexo 7.2 ICOCED.');
    }
    ksort($yearAnchors);

    $map = [];
    foreach ($rowMonths as $col => $monthRaw) {
        $col = (int)$col;
        if ($col < 6) continue;
        $month = daneMonthFromText((string)$monthRaw);
        if ($month < 1 || $month > 12) continue;

        $year = 0;
        foreach ($yearAnchors as $anchorCol => $anchorYear) {
            if ($anchorCol <= $col) $year = $anchorYear;
            else break;
        }
        if ($year < 2000) continue;

        $annualCol = $col + 3;
        $kind = normalizeKey((string)($rowKinds[$annualCol] ?? ''));
        if ($kind !== '' && !str_contains($kind, 'anual')) continue;

        $map[$annualCol] = ['year' => $year, 'month' => $month];
    }
    if (count($map) < 24) {
        throw new RuntimeException('No se detecto mapa mensual suficiente en anexo 7.2 ICOCED.');
    }
    ksort($map);
    return $map;
}

function parseDaneIcocedAnexo72InsumoSeries(array $rows, array $periodMap, string $domainNeedle, string $groupNeedle, string $insumoNeedle): array
{
    $domainNeedle = normalizeKey($domainNeedle);
    $groupNeedle = normalizeKey($groupNeedle);
    $insumoNeedle = normalizeKey($insumoNeedle);
    $bucket = [];
    foreach ($rows as $rowNum => $row) {
        if (!is_array($row)) continue;
        $domain = normalizeKey((string)($row[2] ?? ''));
        $group = normalizeKey((string)($row[3] ?? ''));
        $insumo = normalizeKey((string)($row[4] ?? ''));
        if ($domain === '' || !str_contains($domain, $domainNeedle)) continue;
        if ($groupNeedle !== '' && !str_contains($group, $groupNeedle)) continue;
        if ($insumoNeedle !== '' && !str_contains($insumo, $insumoNeedle)) continue;

        foreach ($periodMap as $annualCol => $meta) {
            $value = parseFloatLoose((string)($row[$annualCol] ?? ''));
            if ($value === null || !is_finite($value)) continue;
            if (abs($value) > 120.0) continue;
            $year = (int)$meta['year'];
            $month = (int)$meta['month'];
            $key = $year . '|' . $month;
            if (!isset($bucket[$key])) $bucket[$key] = ['sum' => 0.0, 'n' => 0, 'year' => $year, 'month' => $month, 'row' => (int)$rowNum];
            $bucket[$key]['sum'] += (float)$value;
            $bucket[$key]['n'] += 1;
            $bucket[$key]['row'] = min((int)$bucket[$key]['row'], (int)$rowNum);
        }
    }
    if (count($bucket) === 0) {
        throw new RuntimeException('No se encontraron datos ICOCED del insumo solicitado.');
    }
    $points = [];
    foreach ($bucket as $b) {
        if ((int)$b['n'] <= 0) continue;
        $points[] = [
            'year' => (int)$b['year'],
            'month' => (int)$b['month'],
            'value' => ((float)$b['sum']) / (float)$b['n'],
            'row' => (int)$b['row'],
        ];
    }
    usort($points, static function (array $a, array $b): int {
        $oa = ((int)$a['year'] * 100) + (int)$a['month'];
        $ob = ((int)$b['year'] * 100) + (int)$b['month'];
        if ($oa !== $ob) return $oa <=> $ob;
        return ((int)$a['row']) <=> ((int)$b['row']);
    });
    return $points;
}

function parseDaneIcocedAnexo72MaterialComposite(array $rows, array $periodMap, string $domainNeedle): array
{
    $domainNeedle = normalizeKey($domainNeedle);
    $targetInsumos = [
        'acero corrugado' => true,
        'cemento' => true,
        'concreto comun' => true,
        'arena' => true,
        'grava' => true,
    ];
    $bucket = [];
    foreach ($rows as $rowNum => $row) {
        if (!is_array($row)) continue;
        $domain = normalizeKey((string)($row[2] ?? ''));
        $group = normalizeKey((string)($row[3] ?? ''));
        $insumo = normalizeKey((string)($row[4] ?? ''));
        if ($domain === '' || !str_contains($domain, $domainNeedle)) continue;
        if ($group !== 'materiales') continue;
        if (!isset($targetInsumos[$insumo])) continue;
        $weight = parseFloatLoose((string)($row[5] ?? ''));
        if ($weight === null || !is_finite($weight) || $weight <= 0.0) $weight = 1.0;

        foreach ($periodMap as $annualCol => $meta) {
            $value = parseFloatLoose((string)($row[$annualCol] ?? ''));
            if ($value === null || !is_finite($value)) continue;
            if (abs($value) > 120.0) continue;
            $year = (int)$meta['year'];
            $month = (int)$meta['month'];
            $key = $year . '|' . $month;
            if (!isset($bucket[$key])) {
                $bucket[$key] = [
                    'sumw' => 0.0,
                    'w' => 0.0,
                    'year' => $year,
                    'month' => $month,
                    'row' => (int)$rowNum,
                ];
            }
            $bucket[$key]['sumw'] += ((float)$value * (float)$weight);
            $bucket[$key]['w'] += (float)$weight;
            $bucket[$key]['row'] = min((int)$bucket[$key]['row'], (int)$rowNum);
        }
    }
    if (count($bucket) === 0) {
        throw new RuntimeException('No se encontraron insumos de materiales para la canasta ICOCED.');
    }
    $points = [];
    foreach ($bucket as $b) {
        if ((float)$b['w'] <= 0.0) continue;
        $points[] = [
            'year' => (int)$b['year'],
            'month' => (int)$b['month'],
            'value' => ((float)$b['sumw']) / (float)$b['w'],
            'row' => (int)$b['row'],
        ];
    }
    usort($points, static function (array $a, array $b): int {
        $oa = ((int)$a['year'] * 100) + (int)$a['month'];
        $ob = ((int)$b['year'] * 100) + (int)$b['month'];
        if ($oa !== $ob) return $oa <=> $ob;
        return ((int)$a['row']) <=> ((int)$b['row']);
    });
    return $points;
}

function parseDaneIcocedWorkbook(string $xlsxBinary): array
{
    loadXlsxParserLib();
    $tmpFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dane_icoced_' . bin2hex(random_bytes(8)) . '.xlsx';
    file_put_contents($tmpFile, $xlsxBinary);
    try {
        $book = xlsxReadSheets($tmpFile);
    } finally {
        @unlink($tmpFile);
    }
    if (!is_array($book) || count($book) === 0) {
        throw new RuntimeException('El anexo ICOCED no contiene hojas legibles.');
    }
    $rowsAnexo1 = null;
    $rowsAnexo72 = null;
    foreach ($book as $sheetName => $sheetRows) {
        if (!is_array($sheetRows)) continue;
        $norm = normalizeKey((string)$sheetName);
        if ($rowsAnexo1 === null && str_contains($norm, 'anexo 1')) $rowsAnexo1 = $sheetRows;
        if ($rowsAnexo72 === null && str_contains($norm, 'anexo 7 2')) $rowsAnexo72 = $sheetRows;
    }
    return [
        'rows_anexo1' => $rowsAnexo1,
        'rows_anexo72' => $rowsAnexo72,
    ];
}

function parseDaneIcocedIndicatorPointsFromSheets(?array $rowsAnexo1, ?array $rowsAnexo72, string $indicatorCode): array
{
    $code = strtoupper(trim($indicatorCode));
    if ($code === 'COSTO_TOTAL_EDIF_CART') {
        if (!is_array($rowsAnexo1)) throw new RuntimeException('No se encontro la hoja Anexo 1 en ICOCED.');
        return parseDaneIcocedAnexo1AnnualSeries($rowsAnexo1, 22);
    }
    if ($code === 'COSTO_TOTAL_EDIF_NAL') {
        if (!is_array($rowsAnexo1)) throw new RuntimeException('No se encontro la hoja Anexo 1 en ICOCED.');
        return parseDaneIcocedAnexo1AnnualSeries($rowsAnexo1, 6);
    }
    if (!is_array($rowsAnexo72)) throw new RuntimeException('No se encontro la hoja Anexo 7.2 en ICOCED.');
    $periodMap = parseDaneIcocedAnexo72AnnualMap($rowsAnexo72);
    if ($code === 'COSTO_CEMENTO_CART') {
        return parseDaneIcocedAnexo72InsumoSeries($rowsAnexo72, $periodMap, 'Cartagena', 'Materiales', 'Cemento');
    }
    if ($code === 'COSTO_ACERO_CORR_CART') {
        return parseDaneIcocedAnexo72InsumoSeries($rowsAnexo72, $periodMap, 'Cartagena', 'Materiales', 'Acero corrugado');
    }
    if ($code === 'COSTO_CONCRETO_CART') {
        return parseDaneIcocedAnexo72InsumoSeries($rowsAnexo72, $periodMap, 'Cartagena', 'Materiales', 'Concreto comun');
    }
    if ($code === 'COSTO_MATERIALES') {
        return parseDaneIcocedAnexo72MaterialComposite($rowsAnexo72, $periodMap, 'Cartagena');
    }
    if ($code === 'COSTO_MANO_OBRA_CART') {
        return parseDaneIcocedAnexo72InsumoSeries($rowsAnexo72, $periodMap, 'Cartagena', 'Mano de obra', '');
    }
    if (!is_array($rowsAnexo1)) throw new RuntimeException('No se encontro la hoja Anexo 1 en ICOCED para el codigo solicitado.');
    return parseDaneIcocedAnexo1AnnualSeries($rowsAnexo1, 22);
}

function parseDaneIcocedIndicatorPoints(string $xlsxBinary, string $indicatorCode): array
{
    $parts = parseDaneIcocedWorkbook($xlsxBinary);
    return parseDaneIcocedIndicatorPointsFromSheets(
        is_array($parts['rows_anexo1'] ?? null) ? $parts['rows_anexo1'] : null,
        is_array($parts['rows_anexo72'] ?? null) ? $parts['rows_anexo72'] : null,
        $indicatorCode
    );
}

function parseDaneIcocedAnexo1ScopeSeries(array $rowsAnexo1): array
{
    $scopeMap = executiveCityBenchmarkScopes();
    $domainAnchorRow = -1;
    $annualRow = -1;
    for ($r = 0; $r <= 20; $r++) {
        if (!isset($rowsAnexo1[$r]) || !is_array($rowsAnexo1[$r])) continue;
        $row = $rowsAnexo1[$r];
        $hasDomain = false;
        foreach ($row as $cell) {
            $norm = normalizeKey((string)$cell);
            if (str_contains($norm, 'dominio geografico')) {
                $hasDomain = true;
                break;
            }
        }
        if ($hasDomain) {
            $domainAnchorRow = $r;
            break;
        }
    }
    if ($domainAnchorRow < 0) {
        throw new RuntimeException('No se detecto encabezado de dominios en Anexo 1 ICOCED.');
    }
    for ($r = $domainAnchorRow; $r <= min($domainAnchorRow + 6, count($rowsAnexo1) - 1); $r++) {
        if (!isset($rowsAnexo1[$r]) || !is_array($rowsAnexo1[$r])) continue;
        $anualHits = 0;
        foreach ($rowsAnexo1[$r] as $cell) {
            if (str_contains(normalizeKey((string)$cell), 'anual')) $anualHits++;
        }
        if ($anualHits >= 4) {
            $annualRow = $r;
            break;
        }
    }
    if ($annualRow < 0) {
        throw new RuntimeException('No se detecto fila de variacion anual en Anexo 1 ICOCED.');
    }

    $domainRow = $domainAnchorRow;
    if (isset($rowsAnexo1[$domainAnchorRow + 1]) && is_array($rowsAnexo1[$domainAnchorRow + 1])) {
        $candidate = $rowsAnexo1[$domainAnchorRow + 1];
        $candidateHits = 0;
        foreach ($candidate as $col => $cell) {
            if ((int)$col < 7) continue;
            if (trim((string)$cell) !== '') $candidateHits++;
        }
        if ($candidateHits >= 4) {
            $domainRow = $domainAnchorRow + 1;
        }
    }

    $scopeAnnualCols = [];
    $headerRow = $rowsAnexo1[$domainRow] ?? [];
    foreach ($headerRow as $col => $rawName) {
        $col = (int)$col;
        $name = trim((string)$rawName);
        if ($name === '') continue;
        $nameNorm = normalizeKey($name);
        if ($col === 3 && $nameNorm === 'total') {
            $scopeAnnualCols['NACIONAL'] = 6;
            continue;
        }
        if ($col < 7) continue;
        $scopeCode = cityScopeCodeFromText($name, $scopeMap);
        if ($scopeCode === null || !isset($scopeMap[$scopeCode])) continue;
        $annualCol = $col + 3;
        $annualMark = normalizeKey((string)($rowsAnexo1[$annualRow][$annualCol] ?? ''));
        if ($annualMark !== '' && !str_contains($annualMark, 'anual')) continue;
        if (!isset($scopeAnnualCols[$scopeCode])) $scopeAnnualCols[$scopeCode] = $annualCol;
    }
    if (!isset($scopeAnnualCols['NACIONAL'])) $scopeAnnualCols['NACIONAL'] = 6;

    $pointsByScope = [];
    $currentYear = 0;
    for ($r = $annualRow + 1; $r < count($rowsAnexo1); $r++) {
        if (!isset($rowsAnexo1[$r]) || !is_array($rowsAnexo1[$r])) continue;
        $row = $rowsAnexo1[$r];
        $yearRaw = trim((string)($row[1] ?? ''));
        if (preg_match('/^(?:19|20)\d{2}$/', $yearRaw) === 1) {
            $currentYear = (int)$yearRaw;
        }
        if ($currentYear < 2000) continue;
        $month = daneMonthFromText((string)($row[2] ?? ''));
        if ($month < 1 || $month > 12) continue;
        foreach ($scopeAnnualCols as $scopeCode => $annualCol) {
            $value = parseFloatLoose((string)($row[$annualCol] ?? ''));
            if ($value === null || !is_finite($value)) continue;
            if (abs((float)$value) > 120.0) continue;
            $key = $scopeCode . '|' . $currentYear . '|' . $month;
            $pointsByScope[$key] = [
                'scope_code' => $scopeCode,
                'scope_nombre' => (string)($scopeMap[$scopeCode] ?? $scopeCode),
                'year' => $currentYear,
                'month' => $month,
                'value' => (float)$value,
                'row' => $r,
            ];
        }
    }

    $out = [];
    foreach ($pointsByScope as $pt) {
        $sc = (string)$pt['scope_code'];
        if (!isset($out[$sc])) $out[$sc] = [];
        $out[$sc][] = $pt;
    }
    foreach ($out as $sc => $list) {
        usort($list, static function (array $a, array $b): int {
            $oa = ((int)$a['year'] * 100) + (int)$a['month'];
            $ob = ((int)$b['year'] * 100) + (int)$b['month'];
            if ($oa !== $ob) return $oa <=> $ob;
            return ((int)$a['row']) <=> ((int)$b['row']);
        });
        $out[$sc] = $list;
    }
    return $out;
}

function summarizeAnnualScopeSeries(array $scopePoints): array
{
    $out = [];
    foreach ($scopePoints as $scopeCode => $points) {
        if (!is_array($points)) continue;
        $byYear = [];
        foreach ($points as $pt) {
            $year = (int)($pt['year'] ?? 0);
            $month = (int)($pt['month'] ?? 0);
            $value = parseFloatLoose((string)($pt['value'] ?? ''));
            if ($year < 2000 || $month < 1 || $month > 12 || $value === null || !is_finite($value)) continue;
            if (!isset($byYear[$year])) {
                $byYear[$year] = ['month' => $month, 'value' => (float)$value];
                continue;
            }
            $prevMonth = (int)($byYear[$year]['month'] ?? 0);
            if ($month === 12 || ($prevMonth !== 12 && $month > $prevMonth)) {
                $byYear[$year] = ['month' => $month, 'value' => (float)$value];
            }
        }
        if (count($byYear) > 0) {
            ksort($byYear);
            $out[(string)$scopeCode] = $byYear;
        }
    }
    return $out;
}

function syncMacroIndicatorMonthlySeries(
    mysqli $db,
    int $indicatorId,
    array $points,
    string $sourceUrl,
    string $sourceDetail,
    string $obs,
    int $cutYear
): array {
    $points = array_values(array_filter(
        $points,
        static fn(array $p): bool => (int)($p['year'] ?? 0) >= $cutYear
    ));
    if (count($points) === 0) {
        throw new RuntimeException('La serie ICOCED no tiene puntos en la ventana de 5 anos.');
    }

    $existingRows = [];
    $existingMaxOrder = 0;
    $st = $db->prepare('SELECT periodo_anio,periodo_mes,valor,periodo_orden FROM macro_indicadores_valores WHERE indicador_id=?');
    if (!$st) {
        throw new RuntimeException('No se pudo consultar historico del indicador ICOCED.');
    }
    $st->bind_param('i', $indicatorId);
    $st->execute();
    $existingRows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $existingMap = [];
    foreach ($existingRows as $er) {
        $y = (int)($er['periodo_anio'] ?? 0);
        $m = (int)($er['periodo_mes'] ?? 0);
        if ($y <= 0 || $m < 1 || $m > 12) continue;
        $k = $y . '|' . $m;
        $existingMap[$k] = (float)($er['valor'] ?? 0.0);
        $existingMaxOrder = max($existingMaxOrder, (int)($er['periodo_orden'] ?? 0));
    }

    $inserted = 0;
    $updated = 0;
    $unchanged = 0;
    $latestOrder = 0;
    $latestLabel = '';
    foreach ($points as $pt) {
        $year = (int)$pt['year'];
        $month = (int)$pt['month'];
        $value = (float)$pt['value'];
        $order = periodOrder($year, $month, null, 'mensual');
        if ($order > $latestOrder) {
            $latestOrder = $order;
            $latestLabel = periodLabel($year, $month, null, 'mensual');
        }
        $key = $year . '|' . $month;
        $hasPrev = array_key_exists($key, $existingMap);
        if ($hasPrev && abs((float)$existingMap[$key] - $value) < 0.000001) {
            $unchanged++;
            continue;
        }
        upsertMacroValue(
            $db,
            $indicatorId,
            'mensual',
            $year,
            $month,
            null,
            $value,
            sprintf('%04d-%02d-01', $year, $month),
            $sourceUrl,
            $sourceDetail,
            $obs
        );
        if ($hasPrev) $updated++;
        else $inserted++;
    }
    return [
        'inserted' => $inserted,
        'updated' => $updated,
        'unchanged' => $unchanged,
        'latest_label' => $latestLabel,
        'latest_order' => $latestOrder,
        'has_new_period' => $latestOrder > $existingMaxOrder,
    ];
}

function syncDaneIcocedCityAnnualBenchmark(mysqli $db, array $indicator, array $scopeSeries, int $yearsWindow = 6): array
{
    $indicatorId = (int)($indicator['id'] ?? 0);
    if ($indicatorId <= 0 || !tableExists($db, 'macro_accesibilidad_ciudad_anual')) {
        return [
            'benchmark_rows' => 0,
            'benchmark_years' => 0,
            'benchmark_scopes' => 0,
            'benchmark_last_url' => '',
            'benchmark_errors' => '',
        ];
    }
    $scopeMap = executiveCityBenchmarkScopes();
    $annualByScope = summarizeAnnualScopeSeries($scopeSeries);
    $yearsWindow = max(4, min(10, $yearsWindow));
    $currentYear = (int)date('Y');
    $startYear = $currentYear - ($yearsWindow - 1);

    $stDel = $db->prepare('DELETE FROM macro_accesibilidad_ciudad_anual WHERE indicador_id=? AND periodo_anio>=?');
    if ($stDel) {
        $stDel->bind_param('ii', $indicatorId, $startYear);
        $stDel->execute();
        $stDel->close();
    }

    $stUpsert = $db->prepare(
        "INSERT INTO macro_accesibilidad_ciudad_anual
         (indicador_id,periodo_anio,scope_code,scope_nombre,valor,observaciones)
         VALUES (?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE
           scope_nombre=VALUES(scope_nombre),
           valor=VALUES(valor),
           observaciones=VALUES(observaciones),
           updated_at=CURRENT_TIMESTAMP"
    );
    if (!$stUpsert) {
        return [
            'benchmark_rows' => 0,
            'benchmark_years' => 0,
            'benchmark_scopes' => 0,
            'benchmark_last_url' => '',
            'benchmark_errors' => 'No se pudo preparar upsert de comparativo ICOCED.',
        ];
    }

    $rowsCount = 0;
    $yearsLoaded = [];
    $scopesLoaded = [];
    foreach ($annualByScope as $scopeCode => $yearMap) {
        if (!isset($scopeMap[$scopeCode])) continue;
        foreach ($yearMap as $year => $meta) {
            $year = (int)$year;
            $value = parseFloatLoose((string)($meta['value'] ?? ''));
            if ($year < $startYear || $year > ($currentYear + 1) || $value === null || !is_finite($value)) continue;
            $scopeName = (string)$scopeMap[$scopeCode];
            $obs = 'ICOCED variacion anual por ciudad (Anexo 1 DANE, corte diciembre o ultimo mes).';
            $stUpsert->bind_param('iissds', $indicatorId, $year, $scopeCode, $scopeName, $value, $obs);
            $stUpsert->execute();
            $rowsCount++;
            $yearsLoaded[$year] = true;
            $scopesLoaded[$scopeCode] = true;
        }
    }
    $stUpsert->close();

    return [
        'benchmark_rows' => $rowsCount,
        'benchmark_years' => count($yearsLoaded),
        'benchmark_scopes' => count($scopesLoaded),
        'benchmark_last_url' => trim((string)($indicator['fuente_url'] ?? '')),
        'benchmark_errors' => '',
    ];
}

function syncDaneIcocedIndicator(mysqli $db, array $indicator): array
{
    $resolved = resolveDaneIcocedXlsxUrl((string)($indicator['fuente_url'] ?? ''));
    $xlsxUrl = (string)$resolved['xlsx_url'];
    $xlsxRaw = remoteFetchLarge($xlsxUrl, 180);
    if (strlen($xlsxRaw) > (25 * 1024 * 1024)) {
        throw new RuntimeException('El anexo ICOCED excede el tamano permitido para sincronizacion segura.');
    }

    $code = strtoupper(trim((string)($indicator['codigo'] ?? '')));
    $indicatorId = (int)($indicator['id'] ?? 0);
    $areaId = (int)($indicator['area_id'] ?? 2);
    $cutYear = (int)date('Y') - 5;

    $parts = parseDaneIcocedWorkbook($xlsxRaw);
    $rowsAnexo1 = is_array($parts['rows_anexo1'] ?? null) ? $parts['rows_anexo1'] : null;
    $rowsAnexo72 = is_array($parts['rows_anexo72'] ?? null) ? $parts['rows_anexo72'] : null;

    if ($code === 'COSTO_TOTAL_EDIF_CART') {
        $nationalPoints = parseDaneIcocedIndicatorPointsFromSheets($rowsAnexo1, $rowsAnexo72, 'COSTO_TOTAL_EDIF_NAL');
        $mainSync = syncMacroIndicatorMonthlySeries(
            $db,
            $indicatorId,
            $nationalPoints,
            $xlsxUrl,
            'DANE ICOCED - total Nacional',
            'Variacion anual mensual ICOCED (Nacional)',
            $cutYear
        );

        $componentSpecs = [
            ['code' => 'COSTO_TOTAL_EDIF_CART_LOCAL', 'source_code' => 'COSTO_TOTAL_EDIF_CART', 'detail' => 'DANE ICOCED - total Cartagena', 'obs' => 'Variacion anual mensual ICOCED (Cartagena)'],
            ['code' => 'COSTO_MANO_OBRA_CART', 'source_code' => 'COSTO_MANO_OBRA_CART', 'detail' => 'DANE ICOCED - mano de obra Cartagena', 'obs' => 'Variacion anual mensual ICOCED (mano de obra Cartagena)'],
            ['code' => 'COSTO_MATERIALES', 'source_code' => 'COSTO_MATERIALES', 'detail' => 'DANE ICOCED - canasta materiales Cartagena', 'obs' => 'Variacion anual mensual ICOCED (materiales Cartagena)'],
            ['code' => 'COSTO_CEMENTO_CART', 'source_code' => 'COSTO_CEMENTO_CART', 'detail' => 'DANE ICOCED - insumo cemento Cartagena', 'obs' => 'Variacion anual mensual ICOCED (cemento Cartagena)'],
            ['code' => 'COSTO_ACERO_CORR_CART', 'source_code' => 'COSTO_ACERO_CORR_CART', 'detail' => 'DANE ICOCED - insumo acero corrugado Cartagena', 'obs' => 'Variacion anual mensual ICOCED (acero corrugado Cartagena)'],
            ['code' => 'COSTO_CONCRETO_CART', 'source_code' => 'COSTO_CONCRETO_CART', 'detail' => 'DANE ICOCED - insumo concreto comun Cartagena', 'obs' => 'Variacion anual mensual ICOCED (concreto comun Cartagena)'],
        ];
        $componentMessages = [];
        foreach ($componentSpecs as $spec) {
            $target = findMacroIndicatorByAreaAndCode($db, $areaId, (string)$spec['code']);
            if (!is_array($target)) continue;
            $points = parseDaneIcocedIndicatorPointsFromSheets($rowsAnexo1, $rowsAnexo72, (string)$spec['source_code']);
            $subSync = syncMacroIndicatorMonthlySeries(
                $db,
                (int)($target['id'] ?? 0),
                $points,
                $xlsxUrl,
                (string)$spec['detail'],
                (string)$spec['obs'],
                $cutYear
            );
            $componentMessages[] = (string)$spec['code'] . ': N ' . (int)($subSync['inserted'] ?? 0)
                . ', A ' . (int)($subSync['updated'] ?? 0)
                . ', S ' . (int)($subSync['unchanged'] ?? 0);
        }

        $benchmarkSync = ['benchmark_rows' => 0, 'benchmark_years' => 0, 'benchmark_scopes' => 0, 'benchmark_last_url' => '', 'benchmark_errors' => ''];
        if (is_array($rowsAnexo1)) {
            try {
                $scopeSeries = parseDaneIcocedAnexo1ScopeSeries($rowsAnexo1);
                $benchmarkSync = syncDaneIcocedCityAnnualBenchmark($db, $indicator, $scopeSeries, 6);
                $benchmarkSync['benchmark_last_url'] = $xlsxUrl;
            } catch (Throwable $e) {
                $benchmarkSync['benchmark_errors'] = $e->getMessage();
            }
        } else {
            $benchmarkSync['benchmark_errors'] = 'No se encontro Anexo 1 para benchmark de ciudades.';
        }

        return array_merge([
            'xlsx_url' => $xlsxUrl,
            'source_page' => (string)$resolved['source_page'],
            'inserted' => (int)($mainSync['inserted'] ?? 0),
            'updated' => (int)($mainSync['updated'] ?? 0),
            'unchanged' => (int)($mainSync['unchanged'] ?? 0),
            'latest_label' => (string)($mainSync['latest_label'] ?? ''),
            'has_new_period' => (bool)($mainSync['has_new_period'] ?? false),
            'latest_order' => (int)($mainSync['latest_order'] ?? 0),
            'component_sync_text' => implode(' | ', $componentMessages),
        ], $benchmarkSync);
    }

    $points = parseDaneIcocedIndicatorPointsFromSheets($rowsAnexo1, $rowsAnexo72, $code);
    $sourceDetail = 'DANE ICOCED - variacion anual';
    if ($code === 'COSTO_MATERIALES') $sourceDetail = 'DANE ICOCED - canasta materiales Cartagena';
    if ($code === 'COSTO_TOTAL_EDIF_CART') $sourceDetail = 'DANE ICOCED - total Cartagena';
    if ($code === 'COSTO_CEMENTO_CART') $sourceDetail = 'DANE ICOCED - insumo cemento Cartagena';
    if ($code === 'COSTO_ACERO_CORR_CART') $sourceDetail = 'DANE ICOCED - insumo acero corrugado Cartagena';
    if ($code === 'COSTO_CONCRETO_CART') $sourceDetail = 'DANE ICOCED - insumo concreto comun Cartagena';
    if ($code === 'COSTO_MANO_OBRA_CART') $sourceDetail = 'DANE ICOCED - mano de obra Cartagena';

    $baseSync = syncMacroIndicatorMonthlySeries(
        $db,
        $indicatorId,
        $points,
        $xlsxUrl,
        $sourceDetail,
        'Variacion anual mensual ICOCED',
        $cutYear
    );
    return [
        'xlsx_url' => $xlsxUrl,
        'source_page' => (string)$resolved['source_page'],
        'inserted' => (int)($baseSync['inserted'] ?? 0),
        'updated' => (int)($baseSync['updated'] ?? 0),
        'unchanged' => (int)($baseSync['unchanged'] ?? 0),
        'latest_label' => (string)($baseSync['latest_label'] ?? ''),
        'has_new_period' => (bool)($baseSync['has_new_period'] ?? false),
        'latest_order' => (int)($baseSync['latest_order'] ?? 0),
    ];
}

function detectDaneYearQuarterMap(array $sheetRows): array
{
    $yearRow = 0;
    $bestMaxYear = 0;
    $bestCountYears = 0;
    for ($r = 1; $r <= 80; $r++) {
        if (!isset($sheetRows[$r]) || !is_array($sheetRows[$r])) continue;
        $countYears = 0;
        $maxYearInRow = 0;
        foreach ($sheetRows[$r] as $c => $v) {
            if ((int)$c < 4) continue;
            $txt = trim((string)$v);
            if (preg_match('/^((?:19|20)\d{2})(?:\s*[a-z]{0,3})?$/i', $txt, $my) === 1) {
                $countYears++;
                $maxYearInRow = max($maxYearInRow, (int)$my[1]);
            }
        }
        if ($countYears >= 5 && ($maxYearInRow > $bestMaxYear || ($maxYearInRow === $bestMaxYear && $countYears > $bestCountYears))) {
            $bestMaxYear = $maxYearInRow;
            $bestCountYears = $countYears;
            $yearRow = $r;
        }
    }
    if ($yearRow <= 0) {
        throw new RuntimeException('No se detecto fila de anos en anexo DANE.');
    }
    $quarterRow = $yearRow + 1;
    $yearStarts = [];
    foreach ($sheetRows[$yearRow] as $c => $v) {
        $c = (int)$c;
        if ($c < 4) continue;
        $txt = trim((string)$v);
        if (preg_match('/^((?:19|20)\d{2})(?:\s*[a-z]{0,3})?$/i', $txt, $my) === 1) {
            $yearStarts[$c] = (int)$my[1];
        }
    }
    ksort($yearStarts);
    $map = [];
    foreach ($yearStarts as $startCol => $year) {
        for ($i = 0; $i < 4; $i++) {
            $col = $startCol + $i;
            $qToken = trim((string)($sheetRows[$quarterRow][$col] ?? ''));
            $q = daneQuarterFromToken($qToken);
            if ($q <= 0) $q = $i + 1;
            if ($q >= 1 && $q <= 4) {
                $map[$col] = ['year' => $year, 'quarter' => $q];
            }
        }
    }
    if (count($map) < 20) {
        throw new RuntimeException('No se pudo construir el mapa trimestral del anexo DANE.');
    }
    return $map;
}

function chooseDaneConceptRow(array $sheetRows, string $targetConcept): ?array
{
    $targetConcept = normalizeKey($targetConcept);
    $best = null;
    $bestScore = -INF;
    foreach ($sheetRows as $row) {
        if (!is_array($row)) continue;
        $concept = normalizeKey((string)($row[3] ?? ''));
        if ($concept !== $targetConcept) continue;
        $score = 0.0;
        $n = 0;
        for ($c = 4; $c <= 24; $c++) {
            if (!isset($row[$c])) continue;
            $num = parseFloatLoose((string)$row[$c]);
            if ($num === null) continue;
            $score += abs($num);
            $n++;
        }
        if ($n > 0) $score = $score / $n;
        // Privilegia filas de niveles (miles de millones), no porcentajes.
        if ($score < 100) continue;
        if ($score > $bestScore) {
            $bestScore = $score;
            $best = $row;
        }
    }
    return $best;
}

function parseDanePibConstructionInmoYoY(string $xlsxBinary): array
{
    loadXlsxParserLib();
    $tmpFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dane_pib_' . bin2hex(random_bytes(8)) . '.xlsx';
    file_put_contents($tmpFile, $xlsxBinary);
    try {
        $book = xlsxReadSheets($tmpFile);
    } finally {
        @unlink($tmpFile);
    }
    if (!isset($book['Cuadro 1']) || !is_array($book['Cuadro 1'])) {
        throw new RuntimeException('El anexo DANE no contiene la hoja esperada "Cuadro 1".');
    }
    $rows = $book['Cuadro 1'];
    $periodMap = detectDaneYearQuarterMap($rows);
    $rowCons = chooseDaneConceptRow($rows, 'Construcción');
    $rowInmo = chooseDaneConceptRow($rows, 'Actividades inmobiliarias');
    if ($rowCons === null || $rowInmo === null) {
        throw new RuntimeException('No se encontraron filas de Construccion/Inmobiliarias en Cuadro 1.');
    }

    $levels = [];
    foreach ($periodMap as $col => $meta) {
        $v1 = parseFloatLoose((string)($rowCons[$col] ?? ''));
        $v2 = parseFloatLoose((string)($rowInmo[$col] ?? ''));
        if ($v1 === null || $v2 === null) continue;
        $year = (int)$meta['year'];
        $quarter = (int)$meta['quarter'];
        $key = $year . '|' . $quarter;
        $levels[$key] = [
            'year' => $year,
            'quarter' => $quarter,
            'level' => $v1 + $v2,
        ];
    }

    usort($levels, static function (array $a, array $b): int {
        $oa = ($a['year'] * 10) + $a['quarter'];
        $ob = ($b['year'] * 10) + $b['quarter'];
        return $oa <=> $ob;
    });
    $levelMap = [];
    foreach ($levels as $it) {
        $levelMap[$it['year'] . '|' . $it['quarter']] = $it['level'];
    }

    $points = [];
    foreach ($levels as $it) {
        $prevKey = ($it['year'] - 1) . '|' . $it['quarter'];
        if (!isset($levelMap[$prevKey]) || abs((float)$levelMap[$prevKey]) < 0.0000001) continue;
        $yoy = (($it['level'] / (float)$levelMap[$prevKey]) - 1.0) * 100.0;
        $points[] = [
            'year' => (int)$it['year'],
            'quarter' => (int)$it['quarter'],
            'value' => (float)$yoy,
            'level' => (float)$it['level'],
        ];
    }
    if (count($points) === 0) {
        throw new RuntimeException('No se pudo construir la serie YoY de Construccion + Inmobiliarias.');
    }
    return $points;
}

function syncDanePibSectorIndicator(mysqli $db, array $indicator): array
{
    $resolved = resolveDanePibXlsxUrl((string)($indicator['fuente_url'] ?? ''));
    $xlsxUrl = (string)$resolved['xlsx_url'];
    $xlsxRaw = remoteFetch($xlsxUrl);
    $points = parseDanePibConstructionInmoYoY($xlsxRaw);
    $points = array_values(array_filter($points, static function (array $p): bool {
        $v = (float)($p['value'] ?? 0.0);
        return is_finite($v) && abs($v) <= 60.0;
    }));
    if (count($points) === 0) {
        throw new RuntimeException('La serie DANE calculada contiene valores fuera de rango esperable.');
    }

    $cutYear = (int)date('Y') - 10;
    $points = array_values(array_filter(
        $points,
        static fn(array $p): bool => (int)($p['year'] ?? 0) >= $cutYear
    ));
    if (count($points) === 0) {
        throw new RuntimeException('La serie calculada no tiene puntos para los ultimos 10 anos.');
    }

    $indicatorId = (int)($indicator['id'] ?? 0);
    $existingMaxOrder = 0;
    $existingRows = [];
    $st = $db->prepare('SELECT periodo_anio,periodo_trimestre,valor,periodo_orden FROM macro_indicadores_valores WHERE indicador_id=?');
    $st->bind_param('i', $indicatorId);
    $st->execute();
    $existingRows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $existingMap = [];
    foreach ($existingRows as $er) {
        $y = (int)($er['periodo_anio'] ?? 0);
        $q = (int)($er['periodo_trimestre'] ?? 0);
        if ($y <= 0 || $q < 1 || $q > 4) continue;
        $k = $y . '|' . $q;
        $existingMap[$k] = (float)($er['valor'] ?? 0.0);
        $existingMaxOrder = max($existingMaxOrder, (int)($er['periodo_orden'] ?? 0));
    }

    $inserted = 0;
    $updated = 0;
    $unchanged = 0;
    $latestOrder = 0;
    $latestLabel = '';
    foreach ($points as $pt) {
        $year = (int)$pt['year'];
        $quarter = (int)$pt['quarter'];
        $value = (float)$pt['value'];
        $order = ($year * 10) + $quarter;
        if ($order > $latestOrder) {
            $latestOrder = $order;
            $latestLabel = sprintf('%04d T%d', $year, $quarter);
        }
        $key = $year . '|' . $quarter;
        $hasPrev = array_key_exists($key, $existingMap);
        if ($hasPrev && abs((float)$existingMap[$key] - $value) < 0.000001) {
            $unchanged++;
            continue;
        }
        upsertMacroValue(
            $db,
            $indicatorId,
            'trimestral',
            $year,
            null,
            $quarter,
            $value,
            sprintf('%04d-%02d-01', $year, (($quarter - 1) * 3) + 1),
            $xlsxUrl,
            'DANE cuentas nacionales trimestrales',
            'Variacion anual % (Construccion + Actividades inmobiliarias)'
        );
        if ($hasPrev) $updated++;
        else $inserted++;
    }

    return [
        'xlsx_url' => $xlsxUrl,
        'source_page' => (string)$resolved['source_page'],
        'inserted' => $inserted,
        'updated' => $updated,
        'unchanged' => $unchanged,
        'latest_label' => $latestLabel,
        'has_new_period' => $latestOrder > $existingMaxOrder,
        'latest_order' => $latestOrder,
    ];
}

function syncAccessibilityHousingIndicator(mysqli $db, array $indicator): array
{
    $indicatorId = (int)($indicator['id'] ?? 0);
    $areaId = (int)($indicator['area_id'] ?? 0);
    if ($indicatorId <= 0 || $areaId <= 0) {
        throw new RuntimeException('Indicador de accesibilidad invalido.');
    }

    $stSrc = $db->prepare(
        "SELECT id,codigo
         FROM macro_indicadores
         WHERE area_id=?
           AND codigo IN ('IPVN','PIB_TOTAL_REAL','TASA_BANREP')"
    );
    $stSrc->bind_param('i', $areaId);
    $stSrc->execute();
    $srcRows = $stSrc->get_result()->fetch_all(MYSQLI_ASSOC);
    $stSrc->close();

    $sourceIds = [];
    foreach ($srcRows as $r) {
        $c = strtoupper(trim((string)($r['codigo'] ?? '')));
        $id = (int)($r['id'] ?? 0);
        if ($c !== '' && $id > 0) $sourceIds[$c] = $id;
    }
    foreach (['IPVN', 'PIB_TOTAL_REAL', 'TASA_BANREP'] as $reqCode) {
        if (!isset($sourceIds[$reqCode])) {
            throw new RuntimeException('Falta el indicador base requerido: ' . $reqCode . '.');
        }
    }

    $fetchRows = static function (mysqli $db, int $id): array {
        $st = $db->prepare(
            'SELECT periodo_anio,periodo_mes,periodo_trimestre,periodo_orden,valor
             FROM macro_indicadores_valores
             WHERE indicador_id=?
             ORDER BY periodo_orden ASC, id ASC'
        );
        $st->bind_param('i', $id);
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        return $rows;
    };

    $ipvnRows = $fetchRows($db, (int)$sourceIds['IPVN']);
    $pibRows = $fetchRows($db, (int)$sourceIds['PIB_TOTAL_REAL']);
    $banrepRows = $fetchRows($db, (int)$sourceIds['TASA_BANREP']);

    $ipvnQuarterMap = [];
    foreach ($ipvnRows as $r) {
        $y = (int)($r['periodo_anio'] ?? 0);
        $q = (int)($r['periodo_trimestre'] ?? 0);
        $v = parseFloatLoose((string)($r['valor'] ?? ''));
        if ($y < 2000 || $q < 1 || $q > 4 || $v === null || !is_finite($v)) continue;
        if ($v <= -50.0 || $v >= 50.0) continue;
        $key = $y . '|' . $q;
        $ipvnQuarterMap[$key] = [
            'year' => $y,
            'quarter' => $q,
            'order' => ($y * 10) + $q,
            'ipvn_rate' => (float)$v,
        ];
    }
    $quarterTimeline = array_values($ipvnQuarterMap);
    usort($quarterTimeline, static function (array $a, array $b): int {
        return ((int)$a['order']) <=> ((int)$b['order']);
    });
    if (count($quarterTimeline) < 4) {
        throw new RuntimeException('No hay historico trimestral suficiente en IPVN para calcular accesibilidad.');
    }
    $cutYear = (int)date('Y') - 10;
    $recentQuarterTimeline = array_values(array_filter(
        $quarterTimeline,
        static fn(array $p): bool => (int)($p['year'] ?? 0) >= $cutYear
    ));
    if (count($recentQuarterTimeline) >= 8) $quarterTimeline = $recentQuarterTimeline;

    $pibGrowthMap = [];
    foreach ($pibRows as $r) {
        $y = (int)($r['periodo_anio'] ?? 0);
        $v = parseFloatLoose((string)($r['valor'] ?? ''));
        if ($y < 2000 || $v === null || !is_finite($v)) continue;
        if ($v <= -90.0 || $v >= 90.0) continue;
        $pibGrowthMap[$y] = (float)$v;
    }
    ksort($pibGrowthMap);
    if (count($pibGrowthMap) === 0) {
        throw new RuntimeException('No hay historico anual suficiente en PIB_TOTAL_REAL para calcular accesibilidad.');
    }
    $pibYears = array_keys($pibGrowthMap);
    $pibFirstYear = (int)$pibYears[0];
    $pibFirstRate = (float)$pibGrowthMap[$pibFirstYear];
    $pibCarryRate = null;

    $banrepMonthly = [];
    foreach ($banrepRows as $r) {
        $y = (int)($r['periodo_anio'] ?? 0);
        $m = (int)($r['periodo_mes'] ?? 0);
        $v = parseFloatLoose((string)($r['valor'] ?? ''));
        if ($y < 2000 || $m < 1 || $m > 12 || $v === null || !is_finite($v)) continue;
        if ($v <= -5.0 || $v >= 70.0) continue;
        $banrepMonthly[] = [
            'order' => ($y * 100) + $m,
            'value' => (float)$v,
        ];
    }
    usort($banrepMonthly, static function (array $a, array $b): int {
        return ((int)$a['order']) <=> ((int)$b['order']);
    });
    if (count($banrepMonthly) === 0) {
        throw new RuntimeException('No hay historico mensual suficiente en TASA_BANREP para calcular accesibilidad.');
    }
    $banrepQuarterRate = [];
    $banrepPointer = 0;
    $banrepCarry = null;
    $banrepFirstRate = (float)$banrepMonthly[0]['value'];
    $banrepCount = count($banrepMonthly);
    foreach ($quarterTimeline as $pt) {
        $y = (int)$pt['year'];
        $q = (int)$pt['quarter'];
        $qEndOrder = ($y * 100) + ($q * 3);
        while ($banrepPointer < $banrepCount && (int)$banrepMonthly[$banrepPointer]['order'] <= $qEndOrder) {
            $banrepCarry = (float)$banrepMonthly[$banrepPointer]['value'];
            $banrepPointer++;
        }
        if ($banrepCarry === null) $banrepCarry = $banrepFirstRate;
        $banrepQuarterRate[$y . '|' . $q] = (float)$banrepCarry;
    }

    $existingRows = [];
    $existingMaxOrder = 0;
    $st = $db->prepare(
        'SELECT periodo_anio,periodo_trimestre,periodo_orden,valor
         FROM macro_indicadores_valores
         WHERE indicador_id=?'
    );
    $st->bind_param('i', $indicatorId);
    $st->execute();
    $existingRows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    $existingMap = [];
    foreach ($existingRows as $er) {
        $y = (int)($er['periodo_anio'] ?? 0);
        $q = (int)($er['periodo_trimestre'] ?? 0);
        if ($y < 2000 || $q < 1 || $q > 4) continue;
        $existingMap[$y . '|' . $q] = (float)($er['valor'] ?? 0.0);
        $existingMaxOrder = max($existingMaxOrder, (int)($er['periodo_orden'] ?? 0));
    }

    $inserted = 0;
    $updated = 0;
    $unchanged = 0;
    $latestOrder = 0;
    $latestLabel = '';

    $priceFactor = 1.0;
    $incomeFactor = 1.0;
    $baseRate = null;
    foreach ($quarterTimeline as $idx => $pt) {
        $year = (int)$pt['year'];
        $quarter = (int)$pt['quarter'];
        $order = (int)$pt['order'];
        $key = $year . '|' . $quarter;
        if ($order > $latestOrder) {
            $latestOrder = $order;
            $latestLabel = periodLabel($year, null, $quarter, 'trimestral');
        }

        if ($idx > 0) {
            $ipvnRate = (float)($pt['ipvn_rate'] ?? 0.0);
            $priceStep = 1.0 + ($ipvnRate / 100.0);
            if (!is_finite($priceStep)) $priceStep = 1.0;
            $priceStep = max(0.5, min(1.5, $priceStep));
            $priceFactor *= $priceStep;

            if (isset($pibGrowthMap[$year])) {
                $pibCarryRate = (float)$pibGrowthMap[$year];
            } elseif ($pibCarryRate === null) {
                $pibCarryRate = $pibFirstRate;
            }
            $incomeBase = 1.0 + ((float)$pibCarryRate / 100.0);
            $incomeStep = pow(max(0.1, $incomeBase), 0.25);
            if (!is_finite($incomeStep) || $incomeStep <= 0.0) $incomeStep = 1.0;
            $incomeFactor *= $incomeStep;
        } elseif (isset($pibGrowthMap[$year])) {
            $pibCarryRate = (float)$pibGrowthMap[$year];
        }

        $rate = (float)($banrepQuarterRate[$key] ?? $banrepFirstRate);
        if ($baseRate === null) $baseRate = $rate;
        $baseRateFactor = max(0.0001, 1.0 + ((float)$baseRate / 100.0));
        $rateFactor = max(0.0001, 1.0 + ($rate / 100.0));
        $rateRelative = $rateFactor / $baseRateFactor;

        $rawIndex = 100.0 * (($incomeFactor / max(0.0001, $priceFactor)) / max(0.0001, $rateRelative));
        if (!is_finite($rawIndex)) continue;
        $value = max(40.0, min(180.0, $rawIndex));

        $hasPrev = array_key_exists($key, $existingMap);
        if ($hasPrev && abs((float)$existingMap[$key] - $value) < 0.000001) {
            $unchanged++;
            continue;
        }

        upsertMacroValue(
            $db,
            $indicatorId,
            'trimestral',
            $year,
            null,
            $quarter,
            $value,
            sprintf('%04d-%02d-01', $year, (($quarter - 1) * 3) + 1),
            trim((string)($indicator['fuente_url'] ?? '')),
            'Indice derivado automatico (IPVN + PIB real + tasa BanRep)',
            'Formula: 100 x (Ingreso relativo / Precio relativo) / Costo financiero relativo.'
        );
        if ($hasPrev) $updated++;
        else $inserted++;
    }

    return [
        'source_url_direct' => trim((string)($indicator['fuente_url'] ?? '')),
        'inserted' => $inserted,
        'updated' => $updated,
        'unchanged' => $unchanged,
        'latest_label' => $latestLabel,
        'latest_order' => $latestOrder,
        'has_new_period' => $latestOrder > $existingMaxOrder,
    ];
}

function fetchIndicatorById(mysqli $db, int $id, int $areaId): ?array
{
    $st = $db->prepare('SELECT * FROM macro_indicadores WHERE id=? AND area_id=? LIMIT 1');
    $st->bind_param('ii', $id, $areaId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    return is_array($row) ? $row : null;
}

function fetchIndicatorByCode(mysqli $db, int $areaId, string $code): ?array
{
    $code = strtoupper(trim($code));
    if ($code === '') return null;
    $st = $db->prepare('SELECT * FROM macro_indicadores WHERE area_id=? AND codigo=? LIMIT 1');
    $st->bind_param('is', $areaId, $code);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    return is_array($row) ? $row : null;
}

function syncDerivedIndicatorFromBase(mysqli $db, int $areaId, array $targetIndicator, string $baseCode, string $mode): array
{
    $targetId = (int)($targetIndicator['id'] ?? 0);
    if ($targetId <= 0) throw new RuntimeException('Indicador derivado invalido.');
    $baseIndicator = fetchIndicatorByCode($db, $areaId, $baseCode);
    if ($baseIndicator === null) {
        throw new RuntimeException('No existe el indicador base requerido: ' . $baseCode . '.');
    }
    $baseId = (int)($baseIndicator['id'] ?? 0);
    $basePeriodicity = (string)($baseIndicator['periodicidad'] ?? 'mensual');
    $targetPeriodicity = (string)($targetIndicator['periodicidad'] ?? $basePeriodicity);
    if ($basePeriodicity !== $targetPeriodicity) {
        throw new RuntimeException('Periodicidad incompatible entre indicador base y derivado.');
    }

    $baseRows = [];
    $stBase = $db->prepare(
        'SELECT periodo_anio,periodo_mes,periodo_trimestre,valor
         FROM macro_indicadores_valores
         WHERE indicador_id=?
         ORDER BY periodo_orden ASC, id ASC'
    );
    $stBase->bind_param('i', $baseId);
    $stBase->execute();
    $baseRows = $stBase->get_result()->fetch_all(MYSQLI_ASSOC);
    $stBase->close();
    if (count($baseRows) < 2) {
        throw new RuntimeException('No hay datos suficientes en el indicador base para derivar la serie. ' . derivedIndicatorRequirementHint($mode));
    }

    $toKey = static function (int $y, ?int $m, ?int $q, string $per): string {
        if ($per === 'mensual') return $y . '|' . (int)$m;
        if ($per === 'trimestral') return $y . '|T' . (int)$q;
        return (string)$y;
    };
    $baseMap = [];
    $baseAsc = [];
    foreach ($baseRows as $row) {
        $y = (int)($row['periodo_anio'] ?? 0);
        $m = (int)($row['periodo_mes'] ?? 0);
        $q = (int)($row['periodo_trimestre'] ?? 0);
        $v = parseFloatLoose((string)($row['valor'] ?? ''));
        if ($y < 2000 || $y > ((int)date('Y') + 2) || $v === null || !is_finite($v)) continue;
        if ($basePeriodicity === 'mensual' && ($m < 1 || $m > 12)) continue;
        if ($basePeriodicity === 'trimestral' && ($q < 1 || $q > 4)) continue;
        $key = $toKey($y, $m > 0 ? $m : null, $q > 0 ? $q : null, $basePeriodicity);
        $baseMap[$key] = [
            'year' => $y,
            'month' => $m > 0 ? $m : null,
            'quarter' => $q > 0 ? $q : null,
            'value' => (float)$v,
        ];
        $baseAsc[] = [
            'year' => $y,
            'month' => $m > 0 ? $m : null,
            'quarter' => $q > 0 ? $q : null,
            'value' => (float)$v,
            'order' => periodOrder($y, $m > 0 ? $m : null, $q > 0 ? $q : null, $basePeriodicity),
        ];
    }
    if (count($baseAsc) < 2) {
        throw new RuntimeException('No hay puntos validos suficientes en la serie base. ' . derivedIndicatorRequirementHint($mode));
    }
    usort($baseAsc, static fn(array $a, array $b): int => ((int)$a['order']) <=> ((int)$b['order']));

    $derived = [];
    $prev = null;
    foreach ($baseAsc as $pt) {
        $year = (int)$pt['year'];
        $month = isset($pt['month']) ? (int)$pt['month'] : null;
        $quarter = isset($pt['quarter']) ? (int)$pt['quarter'] : null;
        $value = (float)$pt['value'];
        $derivedValue = null;

        if ($mode === 'yoy_pct') {
            $prevYear = $year - 1;
            $prevKey = $toKey($prevYear, $month, $quarter, $basePeriodicity);
            if (isset($baseMap[$prevKey])) {
                $basePrev = (float)$baseMap[$prevKey]['value'];
                if (abs($basePrev) > 0.000001) {
                    $derivedValue = (($value / $basePrev) - 1.0) * 100.0;
                }
            }
        } elseif ($mode === 'delta_pp') {
            if (is_array($prev)) $derivedValue = $value - (float)$prev['value'];
        } elseif ($mode === 'reduction_pp') {
            if (is_array($prev)) $derivedValue = (float)$prev['value'] - $value;
        } else {
            throw new RuntimeException('Modo derivado no soportado: ' . $mode);
        }
        $prev = $pt;
        if ($derivedValue === null || !is_finite($derivedValue)) continue;
        if (abs((float)$derivedValue) > 1000.0) continue;

        $derived[] = [
            'year' => $year,
            'month' => $month,
            'quarter' => $quarter,
            'value' => (float)$derivedValue,
            'order' => (int)$pt['order'],
        ];
    }
    if (count($derived) === 0) {
        throw new RuntimeException('No se pudo construir la serie derivada con los datos actuales. ' . derivedIndicatorRequirementHint($mode));
    }

    $existingRows = [];
    $stTarget = $db->prepare('SELECT periodo_anio,periodo_mes,periodo_trimestre,valor,periodo_orden FROM macro_indicadores_valores WHERE indicador_id=?');
    $stTarget->bind_param('i', $targetId);
    $stTarget->execute();
    $existingRows = $stTarget->get_result()->fetch_all(MYSQLI_ASSOC);
    $stTarget->close();
    $existingMap = [];
    $existingMaxOrder = 0;
    foreach ($existingRows as $er) {
        $y = (int)($er['periodo_anio'] ?? 0);
        $m = (int)($er['periodo_mes'] ?? 0);
        $q = (int)($er['periodo_trimestre'] ?? 0);
        $k = $toKey($y, $m > 0 ? $m : null, $q > 0 ? $q : null, $targetPeriodicity);
        $existingMap[$k] = (float)($er['valor'] ?? 0.0);
        $existingMaxOrder = max($existingMaxOrder, (int)($er['periodo_orden'] ?? 0));
    }

    $inserted = 0;
    $updated = 0;
    $unchanged = 0;
    $latestOrder = 0;
    $latestLabel = 'N/D';
    foreach ($derived as $pt) {
        $y = (int)$pt['year'];
        $m = isset($pt['month']) ? (int)$pt['month'] : null;
        $q = isset($pt['quarter']) ? (int)$pt['quarter'] : null;
        $v = (float)$pt['value'];
        $k = $toKey($y, $m, $q, $targetPeriodicity);
        $hasPrev = array_key_exists($k, $existingMap);
        if ($hasPrev && abs((float)$existingMap[$k] - $v) < 0.000001) {
            $unchanged++;
        } else {
            upsertMacroValue(
                $db,
                $targetId,
                $targetPeriodicity,
                $y,
                $targetPeriodicity === 'mensual' ? $m : null,
                $targetPeriodicity === 'trimestral' ? $q : null,
                $v,
                null,
                trim((string)($baseIndicator['fuente_url'] ?? '')),
                'Serie derivada automatica',
                'Derivado desde ' . strtoupper(trim((string)($baseIndicator['codigo'] ?? ''))) . ' (' . $mode . ').'
            );
            if ($hasPrev) $updated++;
            else $inserted++;
        }
        $ord = (int)($pt['order'] ?? 0);
        if ($ord > $latestOrder) {
            $latestOrder = $ord;
            $latestLabel = periodLabel($y, $m, $q, $targetPeriodicity);
        }
    }

    return [
        'source_url_direct' => trim((string)($baseIndicator['fuente_url'] ?? '')),
        'inserted' => $inserted,
        'updated' => $updated,
        'unchanged' => $unchanged,
        'latest_label' => $latestLabel,
        'latest_order' => $latestOrder,
        'has_new_period' => $latestOrder > $existingMaxOrder,
        'base_code' => strtoupper(trim((string)($baseIndicator['codigo'] ?? ''))),
    ];
}

function getDerivedIndicatorSyncSpec(string $indicatorCode): ?array
{
    $code = strtoupper(trim($indicatorCode));
    if ($code === 'CRECIMIENTO_CARTERA_HIPOTECARIA') {
        return ['base_code' => 'CARTERA_CREDITO_HIPOTECARIO', 'mode' => 'yoy_pct'];
    }
    if ($code === 'INCREMENTO_MOROSIDAD_HIPOTECARIA') {
        return ['base_code' => 'MOROSIDAD_HIPOTECARIA', 'mode' => 'delta_pp'];
    }
    if ($code === 'REDUCCION_TASAS_HIPOTECARIAS') {
        return ['base_code' => 'TASA_INTERES_HIPOTECARIA', 'mode' => 'reduction_pp'];
    }
    return null;
}

function derivedIndicatorRequirementHint(string $mode): string
{
    $mode = strtolower(trim($mode));
    if ($mode === 'yoy_pct') return 'Requiere al menos 13 meses con correspondencia interanual.';
    if ($mode === 'delta_pp' || $mode === 'reduction_pp') return 'Requiere al menos 2 periodos consecutivos en la serie base.';
    return 'Requiere historico suficiente en el indicador base.';
}

function isDerivedInsufficientDataMessage(string $message): bool
{
    $m = strtolower(trim($message));
    if ($m === '') return false;
    return str_contains($m, 'no hay datos suficientes')
        || str_contains($m, 'no hay puntos validos suficientes')
        || str_contains($m, 'no se pudo construir la serie derivada')
        || str_contains($m, 'serie base');
}

function parseMaybeDate(?string $raw): ?string
{
    $raw = trim((string)$raw);
    if ($raw === '') return null;
    $ts = strtotime($raw);
    if ($ts === false) return null;
    return date('Y-m-d', $ts);
}

function nextPeriodPoint(int $year, ?int $month, ?int $quarter, string $periodicity): array
{
    if ($periodicity === 'mensual') {
        $month = max(1, min(12, (int)$month));
        $month++;
        if ($month > 12) {
            $month = 1;
            $year++;
        }
        return [$year, $month, null];
    }
    if ($periodicity === 'trimestral') {
        $quarter = max(1, min(4, (int)$quarter));
        $quarter++;
        if ($quarter > 4) {
            $quarter = 1;
            $year++;
        }
        return [$year, null, $quarter];
    }
    return [$year + 1, null, null];
}

function buildProjection(array $seriesAsc, string $periodicity, int $steps = 4, string $unit = ''): array
{
    $n = count($seriesAsc);
    if ($n < 2) return [];

    $slice = array_slice($seriesAsc, -8);
    $deltas = [];
    for ($i = 1; $i < count($slice); $i++) {
        $prev = (float)($slice[$i - 1]['valor'] ?? 0.0);
        $curr = (float)($slice[$i]['valor'] ?? 0.0);
        if (str_contains($unit, '%') && (abs($prev) > 100.0 || abs($curr) > 100.0)) continue;
        $deltas[] = $curr - $prev;
    }
    $avgDelta = count($deltas) > 0 ? (array_sum($deltas) / count($deltas)) : 0.0;
    if (str_contains($unit, '%')) {
        $avgDelta = max(-6.0, min(6.0, $avgDelta));
    }

    $last = $seriesAsc[$n - 1];
    $year = (int)($last['periodo_anio'] ?? (int)date('Y'));
    $month = isset($last['periodo_mes']) && $last['periodo_mes'] !== null ? (int)$last['periodo_mes'] : null;
    $quarter = isset($last['periodo_trimestre']) && $last['periodo_trimestre'] !== null ? (int)$last['periodo_trimestre'] : null;
    $current = (float)($last['valor'] ?? 0.0);

    $projection = [];
    for ($i = 0; $i < $steps; $i++) {
        [$year, $month, $quarter] = nextPeriodPoint($year, $month, $quarter, $periodicity);
        $current = $current + $avgDelta;
        if (str_contains($unit, '%')) {
            $current = max(-100.0, min(100.0, $current));
        }
        $projection[] = [
            'periodo_anio' => $year,
            'periodo_mes' => $month,
            'periodo_trimestre' => $quarter,
            'periodo_label' => periodLabel($year, $month, $quarter, $periodicity),
            'valor' => $current,
            'proyeccion' => true,
        ];
    }
    return $projection;
}

function indicatorExecutiveTexts(string $code, string $name): array
{
    $code = strtoupper(trim($code));
    if ($code === 'PIB_CONS_INMO') {
        return [
            'definicion' => 'Variacion anual trimestral del PIB combinado de construccion y actividades inmobiliarias.',
            'incidencia' => 'Cuando sube, normalmente hay mas dinamica en obra nueva, comercializacion y valorizacion; cuando cae, aumenta la cautela en ventas, arriendos y nuevos proyectos.',
        ];
    }
    if ($code === 'PIB_TOTAL_REAL') {
        return [
            'definicion' => 'Crecimiento anual del PIB real del pais.',
            'incidencia' => 'Un PIB en expansion mejora ingreso, empleo y demanda de vivienda/comercio; una desaceleracion suele reducir cierres y alargar tiempos de colocacion.',
        ];
    }
    if ($code === 'INFLACION_IPC') {
        return [
            'definicion' => 'Variacion anual del nivel general de precios (IPC).',
            'incidencia' => 'Inflacion alta eleva costos de construccion, presiona canon de arriendo y reduce capacidad de compra; inflacion controlada favorece estabilidad comercial.',
        ];
    }
    if ($code === 'INFLACION_IPC_TRIM') {
        return [
            'definicion' => 'Inflacion anual trimestral: compara el nivel de precios de cada trimestre frente al mismo trimestre del ano anterior.',
            'incidencia' => 'Sirve para estimar presion de costos y poder de compra en decisiones de arriendo, venta y presupuesto comercial inmobiliario.',
        ];
    }
    if ($code === 'IPC_INDICE_TRIM') {
        return [
            'definicion' => 'IPC nivel (indice): refleja el nivel acumulado de precios; no es una tasa por si sola.',
            'incidencia' => 'Permite separar nivel de precios (IPC) vs ritmo de cambio (inflacion), mejorando analisis de canon real, costos y proyecciones de flujo.',
        ];
    }
    if ($code === 'TASA_BANREP') {
        return [
            'definicion' => 'Tasa de politica monetaria de referencia del Banco de la Republica.',
            'incidencia' => 'Cuando la tasa sube, el credito hipotecario tiende a encarecerse y la demanda se enfria; cuando baja, mejora accesibilidad y ritmo de negocio.',
        ];
    }
    if ($code === 'REMESAS_RECIBIDAS_COL') {
        return [
            'definicion' => 'Participacion anual de las remesas recibidas por hogares colombianos frente al PIB nacional (% del PIB).',
            'incidencia' => 'Cuando crecen sostenidamente, suele mejorar la liquidez de hogares y la capacidad de pago para compra/mejora de vivienda; cuando caen, se reduce ese soporte de demanda.',
        ];
    }
    if ($code === 'REMESAS_VALOR_USD_COL') {
        return [
            'definicion' => 'Valor absoluto anual de remesas recibidas en Colombia (USD corrientes).',
            'incidencia' => 'Permite dimensionar el tamano real del flujo externo que llega a hogares; cuando sube de forma sostenida, suele reforzar capacidad de compra y remodelacion de vivienda.',
        ];
    }
    if ($code === 'IED_NETA_COL') {
        return [
            'definicion' => 'Flujo anual neto de inversion extranjera directa en Colombia como porcentaje del PIB.',
            'incidencia' => 'Mayor IED suele reforzar confianza macro y dinamica de inversion; una caida sostenida tiende a elevar cautela y enfriar decisiones de expansion inmobiliaria.',
        ];
    }
    if ($code === 'ACCESIBILIDAD_VIVIENDA') {
        return [
            'definicion' => 'Relacion entre ingreso de los hogares y precio/cuota estimada de vivienda: mide que tan viable es comprar con el ingreso corriente.',
            'incidencia' => 'Cuando mejora, aumenta el universo de compradores solventes y la velocidad comercial; cuando empeora, sube la friccion de cierre, el tiempo de venta y el riesgo de sobreprecio.',
        ];
    }
    if ($code === 'DESIGUALDAD_INGRESOS_CART') {
        return [
            'definicion' => 'Indicador anual de desigualdad de ingresos a nivel nacional (Gini en escala 0-100).',
            'incidencia' => 'Desigualdad alta reduce la profundidad de demanda solvente y amplifica brechas territoriales; menor desigualdad fortalece base potencial de compradores.',
        ];
    }
    if ($code === 'DEFICIT_HABITACIONAL_CART') {
        return [
            'definicion' => 'Porcentaje de hogares en deficit habitacional (nacional), con comparativo territorial benchmark.',
            'incidencia' => 'Un deficit alto sugiere presion estructural de vivienda; para decision comercial debe cruzarse con ingreso, credito y capacidad real de pago por territorio.',
        ];
    }
    if ($code === 'SATISFACCION_VIVIENDA_CART') {
        return [
            'definicion' => 'Proxy anual de satisfaccion residencial con serie principal nacional y benchmark territorial (ECV Cuadro 34).',
            'incidencia' => 'Caidas del proxy de satisfaccion/residencia suelen anticipar mayor movilidad y rotacion de demanda; mejoras sostienen permanencia.',
        ];
    }
    if ($code === 'VENTAS_VIVIENDAS_CART') {
        return [
            'definicion' => 'Proxy anual de ventas financiadas con serie principal nacional y benchmark territorial (FIVI municipal).',
            'incidencia' => 'Mayor volumen del proxy confirma traccion financiera/comercial; desaceleracion sostenida exige revisar precios, producto y estrategia.',
        ];
    }
    if ($code === 'CREDITOS_HIPOTECARIOS') {
        return [
            'definicion' => 'Panel maestro del credito hipotecario: integra desembolsos, cartera, crecimiento, morosidad y tasas para lectura ejecutiva en una sola vista.',
            'incidencia' => 'Permite detectar temprano deterioro de cartera o encarecimiento financiero para ajustar captacion, precio y ritmo comercial antes de que se afecte el cierre.',
        ];
    }
    if ($code === 'CARTERA_CREDITO_HIPOTECARIO') {
        return [
            'definicion' => 'Saldo total vigente de cartera hipotecaria; refleja el tamano del portafolio financiado de vivienda.',
            'incidencia' => 'Una cartera creciente sugiere mayor profundidad financiera y capacidad de absorcion; estancamiento o caida anticipa demanda crediticia mas fragil.',
        ];
    }
    if ($code === 'CRECIMIENTO_CARTERA_HIPOTECARIA') {
        return [
            'definicion' => 'Variacion anual de la cartera hipotecaria (porcentaje de crecimiento sobre el mismo periodo del ano previo).',
            'incidencia' => 'Aceleraciones sostienen expansion del negocio; desaceleraciones alertan ajuste de metas comerciales y politica de riesgo.',
        ];
    }
    if ($code === 'MOROSIDAD_HIPOTECARIA') {
        return [
            'definicion' => 'Porcentaje de cartera hipotecaria vencida sobre cartera total hipotecaria.',
            'incidencia' => 'Cuando sube la morosidad, aumenta riesgo de cobranza y se endurecen originaciones; cuando baja, mejora calidad de cartera y apetito crediticio.',
        ];
    }
    if ($code === 'INCREMENTO_MOROSIDAD_HIPOTECARIA') {
        return [
            'definicion' => 'Cambio mensual de la morosidad hipotecaria medido en puntos porcentuales.',
            'incidencia' => 'Picos de incremento muestran deterioro temprano de riesgo; caidas sostenidas indican normalizacion de cartera.',
        ];
    }
    if ($code === 'TASA_INTERES_HIPOTECARIA') {
        return [
            'definicion' => 'Costo financiero de referencia para credito de vivienda (% efectivo anual).',
            'incidencia' => 'Tasas altas reducen accesibilidad y alargan ciclos de cierre; tasas bajas facilitan colocacion y mejoran conversion comercial.',
        ];
    }
    if ($code === 'REDUCCION_TASAS_HIPOTECARIAS') {
        return [
            'definicion' => 'Magnitud del recorte de tasas hipotecarias entre periodos, medida en puntos porcentuales.',
            'incidencia' => 'Mayor reduccion de tasas suele abrir ventanas de compra y refinanciacion, dinamizando demanda efectiva.',
        ];
    }
    if ($code === 'MEDIDAS_GUB_VIVIENDA') {
        return [
            'definicion' => 'Indice interno de intensidad de medidas gubernamentales (subsidios, garantias, alivios o incentivos) que impactan vivienda.',
            'incidencia' => 'Cuando el indice sube, suele aumentar traccion de demanda en segmentos objetivo; cuando baja, se reduce soporte exogeno al mercado.',
        ];
    }
    if ($code === 'IPVN') {
        return [
            'definicion' => 'Indicador que mide la variacion trimestral del precio de la vivienda nueva en Colombia.',
            'incidencia' => 'Permite anticipar presiones de precio en vivienda nueva: cuando acelera, suele mejorar valorizacion pero sube barrera de entrada; cuando desacelera, puede abrir ventanas comerciales de absorcion.',
        ];
    }
    if ($code === 'IPVU') {
        return [
            'definicion' => 'Variacion trimestral del precio de la vivienda usada (segunda mano), calculada desde el indice nominal IPVU oficial.',
            'incidencia' => 'Permite leer la dinamica del mercado de vivienda usada: aceleraciones suelen reflejar mayor traccion de demanda; desaceleraciones indican ajuste de precios y negociacion mas exigente.',
        ];
    }
    if ($code === 'LICENCIAS') {
        return [
            'definicion' => 'Area aprobada mensual (m2) de licencias de construccion a nivel nacional (ELIC DANE), complementada con capa anual de ciclo 41/42/43 y proxy Cartagena con calidad metodologica.',
            'incidencia' => 'Mayor m2 licenciado nacional anticipa presion de oferta futura; al contrastarlo con Cartagena y con el semaforo de alineacion de ciclo se identifica convergencia o divergencia territorial para decisiones comerciales y tecnicas.',
        ];
    }
    if ($code === 'COSTO_MATERIALES') {
        return [
            'definicion' => 'Canasta de materiales ICOCED para Cartagena (promedio ponderado de acero corrugado, cemento, concreto comun, arena y grava) en variacion anual.',
            'incidencia' => 'Cuando acelera, sube la presion de costos de construccion y suele trasladarse parcialmente al precio de vivienda nueva; cuando desacelera, mejora el margen potencial de nuevos proyectos.',
        ];
    }
    if ($code === 'COSTO_TOTAL_EDIF_CART') {
        return [
            'definicion' => 'Indicador integral ICOCED: base nacional en el primer cuadro, con capas de Cartagena (total, materiales, mano de obra e insumos clave) para lectura operativa.',
            'incidencia' => 'Permite estimar brecha costo-pais vs costo-local y descomponer presion de margen por mano de obra y materiales antes de ajustar precio, presupuesto o politica comercial.',
        ];
    }
    if ($code === 'COSTO_CEMENTO_CART' || $code === 'COSTO_ACERO_CORR_CART' || $code === 'COSTO_CONCRETO_CART') {
        return [
            'definicion' => 'Variacion anual mensual de un insumo material clave de construccion en Cartagena (ICOCED Anexo 7.2).',
            'incidencia' => 'Permite detectar choques puntuales de insumos que no siempre se ven en el indice agregado, utiles para avaluos, presupuestos y soporte tecnico de informes.',
        ];
    }
    if ($code === 'COSTO_MANO_OBRA_CART') {
        return [
            'definicion' => 'Variacion anual mensual del componente mano de obra en Cartagena (ICOCED Anexo 7.2).',
            'incidencia' => 'Sirve para medir impacto salarial y contractual sobre costos de obra, especialmente en anos de ajustes relevantes de salario minimo.',
        ];
    }
    if ($code === 'VACANCIA') {
        return [
            'definicion' => 'Porcentaje de inmuebles arrendables desocupados en la cartera tradicional de la empresa.',
            'incidencia' => 'Cuando sube, hay menor absorcion y mayor presion comercial sobre precio/plazo de colocacion; cuando baja, mejora ocupacion efectiva y estabilidad de flujo operativo.',
        ];
    }
    if ($code === 'TIEMPO_PROM_ARRIENDO') {
        return [
            'definicion' => 'Dias promedio de colocacion en arriendo desde publicacion activa hasta firma de contrato.',
            'incidencia' => 'Cuando sube, hay friccion comercial (precio, producto o canal); cuando baja, mejora la absorcion y se estabiliza el flujo de canon en menor tiempo.',
        ];
    }
    if ($code === 'TIEMPO_PROM_VENTA') {
        return [
            'definicion' => 'Dias promedio de comercializacion en venta desde publicacion activa hasta cierre (promesa/escritura).',
            'incidencia' => 'Cuando sube, aumenta el costo de mantener inventario y la presion de descuento; cuando baja, mejora velocidad de caja y rotacion de negocio.',
        ];
    }
    if ($code === 'VACANCIA_TUR_CART') {
        return [
            'definicion' => 'Porcentaje de capacidad de alojamiento turistico no ocupada en Cartagena (vacancia = 100 - ocupacion).',
            'incidencia' => 'Vacancia turistica alta sugiere menor absorcion de demanda de corta estancia y mayor presion comercial en tarifas/rendimientos; vacancia baja refleja mayor traccion del mercado turistico.',
        ];
    }
    if ($code === 'COMP_VIV_TUR_CART') {
        return [
            'definicion' => 'Indice base 100 del comportamiento de vivienda turistica (proxy), construido con la serie oficial de pernoctaciones turisticas de Cartagena.',
            'incidencia' => 'Cuando el indice acelera, suele mejorar ocupacion e ingresos potenciales del segmento de corta estancia; cuando desacelera, aumenta la cautela en expansion y pricing de inventario turistico.',
        ];
    }
    return [
        'definicion' => trim($name) !== '' ? trim($name) : 'Indicador macroeconomico.',
        'incidencia' => 'Este indicador afecta expectativas, costo de capital y velocidad de absorcion del mercado inmobiliario.',
    ];
}

function indicatorAcademicExecutiveSummary(
    string $code,
    string $periodicity,
    string $unit,
    ?float $latestValue,
    ?float $changeVsPrev,
    ?float $avgRecent
): array {
    $code = strtoupper(trim($code));
    $periodicity = strtolower(trim($periodicity));
    $unit = trim($unit);
    $unitLabel = $unit !== '' ? $unit : 'unidades';

    $queMide = 'Mide el comportamiento de la variable en su serie oficial y permite compararla contra su propio historial.';
    $lectura = 'Sin dato cargado aun para lectura academica.';
    $regla = 'Regla practica: interpreta el ultimo dato junto con el cambio reciente y la tendencia, no de forma aislada.';
    $unidadNota = '';

    if (str_contains($unitLabel, '%')) {
        $unidadNota = 'En porcentaje, cada punto equivale a 1 punto porcentual.';
    } elseif (str_contains(strtolower($unitLabel), 'pb')) {
        $unidadNota = 'En puntos basicos (pb): 100 pb = 1 punto porcentual.';
    } elseif (str_contains(strtolower($unitLabel), 'indice')) {
        $unidadNota = 'En indice, importa mas la direccion y la distancia relativa que el valor aislado.';
    }

    if ($code === 'RIESGO_PAIS') {
        $queMide = 'Mide la prima de riesgo pais como spread soberano Colombia vs USA 10Y, expresado en puntos basicos (pb).';
        if ($latestValue !== null) {
            $spreadPp = (float)$latestValue / 100.0;
            $nivel = 'medio';
            if ($latestValue >= 700.0) $nivel = 'alto';
            if ($latestValue < 400.0) $nivel = 'bajo';
            $lectura = 'Valor actual: ' . number_format((float)$latestValue, 2, ',', '.')
                . ' pb (equivale a ' . number_format($spreadPp, 2, ',', '.')
                . ' puntos porcentuales sobre USA). Lectura: nivel ' . $nivel . ' de prima de riesgo.';
        } else {
            $lectura = 'Sin dato de spread cargado aun.';
        }
        $regla = 'Si el spread sube de forma sostenida, sube el costo de capital y conviene mayor prudencia en precio/plazo; si baja, mejora el contexto financiero.';
    } elseif ($code === 'TASA_DESEMPLEO') {
        $queMide = 'Mide el porcentaje de la fuerza laboral desocupada (serie mensual oficial OECD/FRED para Colombia).';
        if ($latestValue !== null) {
            $nivel = 'medio';
            if ($latestValue >= 12.0) $nivel = 'alto';
            if ($latestValue <= 9.0) $nivel = 'bajo';
            $lectura = 'Valor actual: ' . number_format((float)$latestValue, 2, ',', '.')
                . '%. Lectura: desempleo ' . $nivel . ' para el contexto local de demanda.';
        } else {
            $lectura = 'Sin dato de desempleo cargado aun.';
        }
        $regla = 'Desempleo al alza suele enfriar demanda efectiva y aumentar sensibilidad a precio; desempleo a la baja suele mejorar absorcion.';
    } elseif ($code === 'ICC_CONSUMIDOR') {
        $queMide = 'Mide confianza del consumidor (expectativas y percepcion del hogar) en indice de referencia internacional.';
        if ($latestValue !== null) {
            $zona = 'neutral';
            if ($latestValue > 100.0) $zona = 'optimista';
            if ($latestValue < 100.0) $zona = 'pesimista';
            $lectura = 'Valor actual: ' . number_format((float)$latestValue, 2, ',', '.')
                . ' (indice). Lectura: confianza en zona ' . $zona . '.';
        } else {
            $lectura = 'Sin dato de confianza cargado aun.';
        }
        $regla = 'Cuando la confianza mejora de forma persistente, suele mejorar intencion de compra e inversion; cuando cae, aumenta cautela de hogares.';
    } elseif ($code === 'REMESAS_RECIBIDAS_COL') {
        $queMide = 'Mide el peso de las remesas recibidas en Colombia como porcentaje del PIB (serie anual Banco Mundial).';
        if ($latestValue !== null) {
            $lectura = 'Valor actual: ' . number_format((float)$latestValue, 2, ',', '.')
                . '% del PIB en remesas recibidas.';
        } else {
            $lectura = 'Sin dato anual de remesas cargado aun.';
        }
        $regla = 'Si las remesas muestran crecimiento sostenido, suele mejorar liquidez de hogares y soporte de demanda inmobiliaria; si decrecen, conviene prudencia en metas de absorcion.';
    } elseif ($code === 'REMESAS_VALOR_USD_COL') {
        $queMide = 'Mide el valor absoluto anual de remesas recibidas en Colombia en dolares corrientes (Banco Mundial).';
        if ($latestValue !== null) {
            $billions = (float)$latestValue / 1000000000.0;
            $lectura = 'Valor actual: ' . number_format((float)$latestValue, 0, ',', '.')
                . ' USD (aprox. ' . number_format($billions, 2, ',', '.') . ' mil millones USD).';
        } else {
            $lectura = 'Sin dato anual de remesas en valor absoluto cargado aun.';
        }
        $regla = 'Usa esta serie para tamano de flujo: alza sostenida = mayor caja externa en hogares; caidas consecutivas = menor soporte financiero de demanda.';
    } elseif ($code === 'IED_NETA_COL') {
        $queMide = 'Mide la inversion extranjera directa neta que entra al pais, expresada como porcentaje del PIB (serie anual Banco Mundial).';
        if ($latestValue !== null) {
            $lectura = 'Valor actual: ' . number_format((float)$latestValue, 2, ',', '.')
                . '% del PIB en IED neta.';
        } else {
            $lectura = 'Sin dato anual de IED cargado aun.';
        }
        $regla = 'Una IED creciente suele acompanar mayor confianza de inversion y actividad economica; una IED decreciente exige lectura de riesgo y ajustes de expansion.';
    }

    if ($latestValue !== null && $changeVsPrev !== null) {
        $dir = 'sin cambio';
        if ($changeVsPrev > 0.000001) $dir = 'subio';
        if ($changeVsPrev < -0.000001) $dir = 'bajo';
        if ($dir === 'sin cambio') {
            $lectura .= ' Vs periodo anterior: sin cambio relevante.';
        } else {
            $lectura .= ' Vs periodo anterior: ' . $dir . ' '
                . number_format(abs((float)$changeVsPrev), 2, ',', '.') . ' ' . $unitLabel . '.';
        }
    }

    if ($latestValue !== null && $avgRecent !== null) {
        $deltaAvg = (float)$latestValue - (float)$avgRecent;
        if (abs($deltaAvg) > 0.000001) {
            $lectura .= ' Frente al promedio reciente, esta '
                . ($deltaAvg > 0 ? 'por encima' : 'por debajo')
                . ' en ' . number_format(abs($deltaAvg), 2, ',', '.') . ' ' . $unitLabel . '.';
        }
    }

    if ($unidadNota !== '') {
        $regla .= ' ' . $unidadNota;
    }
    if ($periodicity === 'mensual') {
        $regla .= ' En serie mensual, confirma direccion al menos en 3 cortes consecutivos.';
    } elseif ($periodicity === 'trimestral') {
        $regla .= ' En serie trimestral, valida contra el mismo trimestre del ano previo.';
    } else {
        $regla .= ' En serie anual, usa lectura estructural y evita sobre reaccion a un solo dato.';
    }

    $alert = indicatorOperationalAlert($code, $latestValue, $changeVsPrev, $avgRecent);
    return [
        'que_mide' => $queMide,
        'lectura' => $lectura,
        'regla' => $regla,
        'alert_tone' => (string)($alert['tone'] ?? 'secondary'),
        'alert_title' => (string)($alert['title'] ?? 'Vigilancia'),
        'alert_text' => (string)($alert['text'] ?? ''),
    ];
}

function indicatorOperationalAlert(
    string $code,
    ?float $latestValue,
    ?float $changeVsPrev,
    ?float $avgRecent = null
): array {
    $code = strtoupper(trim($code));
    if ($latestValue === null) {
        return [
            'tone' => 'secondary',
            'title' => 'Sin dato',
            'text' => 'Aun no hay informacion suficiente para generar alerta automatica.',
        ];
    }

    $tone = 'secondary';
    $title = 'Vigilancia';
    $text = 'Revisar junto con tendencia y contexto de mercado.';

    if ($code === 'RIESGO_PAIS') {
        if ($latestValue >= 700.0) {
            $tone = 'danger';
            $title = 'Alerta';
        } elseif ($latestValue >= 400.0) {
            $tone = 'warning';
            $title = 'Vigilancia';
        } else {
            $tone = 'success';
            $title = 'Saludable';
        }
        $text = 'Regla: <400 pb saludable, 400-700 pb vigilancia, >700 pb alerta.';
        if ($changeVsPrev !== null) {
            $text .= $changeVsPrev > 0
                ? ' El spread viene subiendo; mayor prudencia comercial/financiera.'
                : ($changeVsPrev < 0 ? ' El spread viene bajando; mejora relativa del entorno.' : ' Sin cambio relevante vs periodo anterior.');
        }
        return ['tone' => $tone, 'title' => $title, 'text' => $text];
    }

    if ($code === 'REMESAS_RECIBIDAS_COL') {
        if ($latestValue >= 3.0) {
            $tone = 'success';
            $title = 'Saludable';
        } elseif ($latestValue >= 2.0) {
            $tone = 'warning';
            $title = 'Vigilancia';
        } else {
            $tone = 'danger';
            $title = 'Alerta';
        }
        $text = 'Regla: >=3,0% PIB saludable, 2,0%-3,0% vigilancia, <2,0% alerta.';
        if ($changeVsPrev !== null) {
            $text .= $changeVsPrev >= 0
                ? ' Va creciendo o estable: soporte relativo de liquidez de hogares.'
                : ' Va cayendo: menor soporte externo para demanda de vivienda.';
        }
        return ['tone' => $tone, 'title' => $title, 'text' => $text];
    }

    if ($code === 'REMESAS_VALOR_USD_COL') {
        $tone = 'warning';
        $title = 'Vigilancia';
        $text = 'En valor absoluto, prioriza la trayectoria (crece/decrece) mas que el nivel aislado.';
        if ($changeVsPrev !== null) {
            if ($changeVsPrev > 0.0) {
                $tone = 'success';
                $title = 'Saludable';
                $text .= ' Viene creciendo frente al periodo anterior.';
            } elseif ($changeVsPrev < 0.0) {
                $tone = 'danger';
                $title = 'Alerta';
                $text .= ' Viene cayendo frente al periodo anterior.';
            }
        }
        return ['tone' => $tone, 'title' => $title, 'text' => $text];
    }

    if ($code === 'IED_NETA_COL') {
        if ($latestValue < 0.0) {
            $tone = 'danger';
            $title = 'Alerta';
        } elseif ($latestValue >= 4.0) {
            $tone = 'success';
            $title = 'Saludable';
        } elseif ($latestValue >= 1.0) {
            $tone = 'warning';
            $title = 'Vigilancia';
        } else {
            $tone = 'danger';
            $title = 'Alerta';
        }
        $text = 'Regla: >=4,0% PIB saludable, 1,0%-4,0% vigilancia, <1,0% alerta (negativo = alerta alta).';
        if ($changeVsPrev !== null) {
            $text .= $changeVsPrev >= 0
                ? ' Trayectoria creciente: mejora de apetito de inversion.'
                : ' Trayectoria decreciente: mantener prudencia en expansion.';
        }
        return ['tone' => $tone, 'title' => $title, 'text' => $text];
    }

    if ($code === 'TASA_DESEMPLEO') {
        if ($latestValue <= 9.0) {
            $tone = 'success';
            $title = 'Saludable';
        } elseif ($latestValue <= 12.0) {
            $tone = 'warning';
            $title = 'Vigilancia';
        } else {
            $tone = 'danger';
            $title = 'Alerta';
        }
        $text = 'Regla: <=9% saludable, 9%-12% vigilancia, >12% alerta.';
        return ['tone' => $tone, 'title' => $title, 'text' => $text];
    }

    if ($code === 'TASA_BANREP') {
        if ($latestValue <= 9.0 && ($changeVsPrev === null || $changeVsPrev <= 0.0)) {
            $tone = 'success';
            $title = 'Saludable';
        } elseif ($latestValue >= 11.0 && ($changeVsPrev !== null && $changeVsPrev > 0.0)) {
            $tone = 'danger';
            $title = 'Alerta';
        } else {
            $tone = 'warning';
            $title = 'Vigilancia';
        }
        $text = 'Regla: <=9% estable/bajando favorable; >=11% y subiendo alerta.';
        return ['tone' => $tone, 'title' => $title, 'text' => $text];
    }

    if ($code === 'INFLACION_IPC_TRIM' || $code === 'INFLACION_IPC') {
        if ($latestValue <= 5.0) {
            $tone = 'success';
            $title = 'Saludable';
        } elseif ($latestValue > 7.0) {
            $tone = 'danger';
            $title = 'Alerta';
        } else {
            $tone = 'warning';
            $title = 'Vigilancia';
        }
        $text = 'Regla: <=5% saludable, 5%-7% vigilancia, >7% alerta.';
        return ['tone' => $tone, 'title' => $title, 'text' => $text];
    }

    if ($code === 'ACCESIBILIDAD_VIVIENDA') {
        if ($latestValue >= 105.0 && ($changeVsPrev === null || $changeVsPrev >= 0.0)) {
            $tone = 'success';
            $title = 'Saludable';
        } elseif ($latestValue < 95.0 || ($changeVsPrev !== null && $changeVsPrev <= -2.0)) {
            $tone = 'danger';
            $title = 'Alerta';
        } else {
            $tone = 'warning';
            $title = 'Vigilancia';
        }
        $text = 'Regla: >=105 y sin deterioro favorable; <95 o caida >2 puntos alerta.';
        return ['tone' => $tone, 'title' => $title, 'text' => $text];
    }

    if ($avgRecent !== null && abs($latestValue - $avgRecent) >= 0.000001) {
        $delta = $latestValue - $avgRecent;
        $text = $delta > 0
            ? 'El dato actual esta por encima del promedio reciente; confirmar si es mejora o riesgo segun la naturaleza del indicador.'
            : 'El dato actual esta por debajo del promedio reciente; revisar si implica oportunidad o deterioro segun el indicador.';
    } else {
        $text = 'Sin umbral especifico para este indicador; use tendencia y comparativo historico para decidir.';
    }
    return ['tone' => $tone, 'title' => $title, 'text' => $text];
}

function buildAccessibilityConstructionData(mysqli $db, int $areaId): ?array
{
    $stSrc = $db->prepare(
        "SELECT id,codigo,nombre,unidad,fuente_url,fuente_nombre
         FROM macro_indicadores
         WHERE area_id=?
           AND codigo IN ('IPVN','PIB_TOTAL_REAL','TASA_BANREP')"
    );
    $stSrc->bind_param('i', $areaId);
    $stSrc->execute();
    $srcRows = $stSrc->get_result()->fetch_all(MYSQLI_ASSOC);
    $stSrc->close();

    $sources = [];
    foreach ($srcRows as $row) {
        $code = strtoupper(trim((string)($row['codigo'] ?? '')));
        $id = (int)($row['id'] ?? 0);
        if ($code === '' || $id <= 0) continue;
        $sources[$code] = [
            'id' => $id,
            'code' => $code,
            'name' => trim((string)($row['nombre'] ?? $code)),
            'unit' => trim((string)($row['unidad'] ?? '')),
            'url' => trim((string)($row['fuente_url'] ?? '')),
            'source_name' => trim((string)($row['fuente_nombre'] ?? '')),
        ];
    }
    foreach (['IPVN', 'PIB_TOTAL_REAL', 'TASA_BANREP'] as $req) {
        if (!isset($sources[$req])) return null;
    }

    $fetchRows = static function (mysqli $db, int $indicatorId): array {
        $st = $db->prepare(
            'SELECT periodo_anio,periodo_mes,periodo_trimestre,periodo_orden,valor,fecha_referencia,observado_en,fuente_url,fuente_detalle
             FROM macro_indicadores_valores
             WHERE indicador_id=?
             ORDER BY periodo_orden ASC, id ASC'
        );
        $st->bind_param('i', $indicatorId);
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        return $rows;
    };

    $ipvnRows = $fetchRows($db, (int)$sources['IPVN']['id']);
    $pibRows = $fetchRows($db, (int)$sources['PIB_TOTAL_REAL']['id']);
    $banrepRows = $fetchRows($db, (int)$sources['TASA_BANREP']['id']);

    $ipvnQuarterMap = [];
    foreach ($ipvnRows as $r) {
        $y = (int)($r['periodo_anio'] ?? 0);
        $q = (int)($r['periodo_trimestre'] ?? 0);
        $v = parseFloatLoose((string)($r['valor'] ?? ''));
        if ($y < 2000 || $q < 1 || $q > 4 || $v === null || !is_finite($v)) continue;
        if ($v <= -50.0 || $v >= 50.0) continue;
        $ipvnQuarterMap[$y . '|' . $q] = [
            'year' => $y,
            'quarter' => $q,
            'order' => ($y * 10) + $q,
            'ipvn_rate' => (float)$v,
            'source_url' => trim((string)($r['fuente_url'] ?? '')),
            'source_detail' => trim((string)($r['fuente_detalle'] ?? '')),
            'observado_en' => trim((string)($r['observado_en'] ?? '')),
            'fecha_ref' => trim((string)($r['fecha_referencia'] ?? '')),
        ];
    }
    $quarterTimeline = array_values($ipvnQuarterMap);
    usort($quarterTimeline, static function (array $a, array $b): int {
        return ((int)$a['order']) <=> ((int)$b['order']);
    });
    if (count($quarterTimeline) < 4) return null;

    $cutYear = (int)date('Y') - 10;
    $recentQuarterTimeline = array_values(array_filter(
        $quarterTimeline,
        static fn(array $p): bool => (int)($p['year'] ?? 0) >= $cutYear
    ));
    if (count($recentQuarterTimeline) >= 8) $quarterTimeline = $recentQuarterTimeline;

    $pibGrowthMap = [];
    foreach ($pibRows as $r) {
        $y = (int)($r['periodo_anio'] ?? 0);
        $v = parseFloatLoose((string)($r['valor'] ?? ''));
        if ($y < 2000 || $v === null || !is_finite($v)) continue;
        if ($v <= -90.0 || $v >= 90.0) continue;
        $pibGrowthMap[$y] = [
            'year' => $y,
            'value' => (float)$v,
            'source_url' => trim((string)($r['fuente_url'] ?? '')),
            'source_detail' => trim((string)($r['fuente_detalle'] ?? '')),
            'observado_en' => trim((string)($r['observado_en'] ?? '')),
            'fecha_ref' => trim((string)($r['fecha_referencia'] ?? '')),
        ];
    }
    if (count($pibGrowthMap) === 0) return null;
    ksort($pibGrowthMap);
    $pibYears = array_keys($pibGrowthMap);
    $pibFirstYear = (int)$pibYears[0];
    $pibFirstRate = (float)($pibGrowthMap[$pibFirstYear]['value'] ?? 0.0);

    $banrepMonthly = [];
    foreach ($banrepRows as $r) {
        $y = (int)($r['periodo_anio'] ?? 0);
        $m = (int)($r['periodo_mes'] ?? 0);
        $v = parseFloatLoose((string)($r['valor'] ?? ''));
        if ($y < 2000 || $m < 1 || $m > 12 || $v === null || !is_finite($v)) continue;
        if ($v <= -5.0 || $v >= 70.0) continue;
        $banrepMonthly[] = [
            'order' => ($y * 100) + $m,
            'value' => (float)$v,
            'year' => $y,
            'month' => $m,
            'source_url' => trim((string)($r['fuente_url'] ?? '')),
            'source_detail' => trim((string)($r['fuente_detalle'] ?? '')),
            'observado_en' => trim((string)($r['observado_en'] ?? '')),
            'fecha_ref' => trim((string)($r['fecha_referencia'] ?? '')),
        ];
    }
    usort($banrepMonthly, static function (array $a, array $b): int {
        return ((int)$a['order']) <=> ((int)$b['order']);
    });
    if (count($banrepMonthly) === 0) return null;

    $banrepQuarterRate = [];
    $banrepPointer = 0;
    $banrepCarry = null;
    $banrepFirstRate = (float)$banrepMonthly[0]['value'];
    $banrepCount = count($banrepMonthly);
    foreach ($quarterTimeline as $pt) {
        $y = (int)$pt['year'];
        $q = (int)$pt['quarter'];
        $qEndOrder = ($y * 100) + ($q * 3);
        while ($banrepPointer < $banrepCount && (int)$banrepMonthly[$banrepPointer]['order'] <= $qEndOrder) {
            $banrepCarry = $banrepMonthly[$banrepPointer];
            $banrepPointer++;
        }
        if (!is_array($banrepCarry)) {
            $banrepCarry = [
                'value' => $banrepFirstRate,
                'source_url' => '',
                'source_detail' => '',
                'observado_en' => '',
                'fecha_ref' => '',
            ];
        }
        $banrepQuarterRate[$y . '|' . $q] = [
            'value' => (float)($banrepCarry['value'] ?? $banrepFirstRate),
            'source_url' => trim((string)($banrepCarry['source_url'] ?? '')),
            'source_detail' => trim((string)($banrepCarry['source_detail'] ?? '')),
            'observado_en' => trim((string)($banrepCarry['observado_en'] ?? '')),
            'fecha_ref' => trim((string)($banrepCarry['fecha_ref'] ?? '')),
        ];
    }

    $priceFactor = 1.0;
    $incomeFactor = 1.0;
    $baseRate = null;
    $pibCarryRate = null;
    $pibCarryYear = null;
    $pibCarryMeta = null;
    $calcRows = [];
    foreach ($quarterTimeline as $idx => $pt) {
        $year = (int)$pt['year'];
        $quarter = (int)$pt['quarter'];
        $key = $year . '|' . $quarter;
        $priceStep = 1.0;
        $incomeStep = 1.0;

        if ($idx > 0) {
            $ipvnRate = (float)($pt['ipvn_rate'] ?? 0.0);
            $priceStep = 1.0 + ($ipvnRate / 100.0);
            if (!is_finite($priceStep)) $priceStep = 1.0;
            $priceStep = max(0.5, min(1.5, $priceStep));
            $priceFactor *= $priceStep;

            if (isset($pibGrowthMap[$year])) {
                $pibCarryRate = (float)($pibGrowthMap[$year]['value'] ?? 0.0);
                $pibCarryYear = $year;
                $pibCarryMeta = $pibGrowthMap[$year];
            } elseif ($pibCarryRate === null) {
                $pibCarryRate = $pibFirstRate;
                $pibCarryYear = $pibFirstYear;
                $pibCarryMeta = $pibGrowthMap[$pibFirstYear] ?? null;
            }
            $incomeBase = 1.0 + ((float)$pibCarryRate / 100.0);
            $incomeStep = pow(max(0.1, $incomeBase), 0.25);
            if (!is_finite($incomeStep) || $incomeStep <= 0.0) $incomeStep = 1.0;
            $incomeFactor *= $incomeStep;
        } elseif (isset($pibGrowthMap[$year])) {
            $pibCarryRate = (float)($pibGrowthMap[$year]['value'] ?? 0.0);
            $pibCarryYear = $year;
            $pibCarryMeta = $pibGrowthMap[$year];
        } elseif ($pibCarryRate === null) {
            $pibCarryRate = $pibFirstRate;
            $pibCarryYear = $pibFirstYear;
            $pibCarryMeta = $pibGrowthMap[$pibFirstYear] ?? null;
        }

        $rateMeta = is_array($banrepQuarterRate[$key] ?? null) ? $banrepQuarterRate[$key] : null;
        $rate = is_array($rateMeta) ? (float)($rateMeta['value'] ?? $banrepFirstRate) : $banrepFirstRate;
        if ($baseRate === null) $baseRate = $rate;
        $baseRateFactor = max(0.0001, 1.0 + ((float)$baseRate / 100.0));
        $rateFactor = max(0.0001, 1.0 + ($rate / 100.0));
        $rateRelative = $rateFactor / $baseRateFactor;
        $incomeVsPrice = $incomeFactor / max(0.0001, $priceFactor);
        $rawIndex = 100.0 * ($incomeVsPrice / max(0.0001, $rateRelative));
        if (!is_finite($rawIndex)) continue;
        $indexValue = max(40.0, min(180.0, $rawIndex));

        $calcRows[] = [
            'year' => $year,
            'quarter' => $quarter,
            'label' => periodLabel($year, null, $quarter, 'trimestral'),
            'ipvn_rate' => (float)($pt['ipvn_rate'] ?? 0.0),
            'pib_rate' => (float)$pibCarryRate,
            'pib_year' => (int)$pibCarryYear,
            'banrep_rate' => $rate,
            'base_rate' => (float)$baseRate,
            'price_factor' => $priceFactor,
            'income_factor' => $incomeFactor,
            'income_vs_price' => $incomeVsPrice,
            'rate_relative' => $rateRelative,
            'price_step' => $priceStep,
            'income_step' => $incomeStep,
            'rate_factor' => $rateFactor,
            'base_rate_factor' => $baseRateFactor,
            'raw_index' => $rawIndex,
            'index' => $indexValue,
            'ipvn_source_url' => trim((string)($pt['source_url'] ?? '')),
            'ipvn_source_detail' => trim((string)($pt['source_detail'] ?? '')),
            'ipvn_observado_en' => trim((string)($pt['observado_en'] ?? '')),
            'ipvn_fecha_ref' => trim((string)($pt['fecha_ref'] ?? '')),
            'pib_source_url' => is_array($pibCarryMeta) ? trim((string)($pibCarryMeta['source_url'] ?? '')) : '',
            'pib_source_detail' => is_array($pibCarryMeta) ? trim((string)($pibCarryMeta['source_detail'] ?? '')) : '',
            'pib_observado_en' => is_array($pibCarryMeta) ? trim((string)($pibCarryMeta['observado_en'] ?? '')) : '',
            'pib_fecha_ref' => is_array($pibCarryMeta) ? trim((string)($pibCarryMeta['fecha_ref'] ?? '')) : '',
            'banrep_source_url' => is_array($rateMeta) ? trim((string)($rateMeta['source_url'] ?? '')) : '',
            'banrep_source_detail' => is_array($rateMeta) ? trim((string)($rateMeta['source_detail'] ?? '')) : '',
            'banrep_observado_en' => is_array($rateMeta) ? trim((string)($rateMeta['observado_en'] ?? '')) : '',
            'banrep_fecha_ref' => is_array($rateMeta) ? trim((string)($rateMeta['fecha_ref'] ?? '')) : '',
        ];
    }
    if (count($calcRows) === 0) return null;

    $latest = $calcRows[count($calcRows) - 1];
    $previous = count($calcRows) >= 2 ? $calcRows[count($calcRows) - 2] : null;
    $base = $calcRows[0];

    $formatUpdate = static function (string $observado, string $fechaRef): string {
        $obs = trim($observado);
        if ($obs !== '') {
            $ts = strtotime($obs);
            return $ts !== false ? date('Y-m-d H:i', $ts) : $obs;
        }
        $ref = trim($fechaRef);
        if ($ref !== '') {
            $ts = strtotime($ref);
            return $ts !== false ? date('Y-m-d', $ts) : substr($ref, 0, 10);
        }
        return 'N/D';
    };

    $sourceRows = [];
    $sourceRows[] = [
        'code' => 'IPVN',
        'name' => (string)$sources['IPVN']['name'],
        'period' => (string)($latest['label'] ?? 'N/D'),
        'value' => (float)($latest['ipvn_rate'] ?? 0.0),
        'unit' => (string)$sources['IPVN']['unit'],
        'url' => trim((string)($latest['ipvn_source_url'] ?? '')) !== '' ? (string)$latest['ipvn_source_url'] : (string)$sources['IPVN']['url'],
        'last_update' => $formatUpdate((string)($latest['ipvn_observado_en'] ?? ''), (string)($latest['ipvn_fecha_ref'] ?? '')),
        'role' => 'Actualiza FactorPrecio.',
        'operation' => 'FactorPrecio_t = FactorPrecio_(t-1) x (1 + IPVN_t/100) = x ' . number_format((float)($latest['price_step'] ?? 1.0), 6, ',', '.'),
        'detail' => trim((string)($latest['ipvn_source_detail'] ?? '')) !== '' ? (string)$latest['ipvn_source_detail'] : (string)($sources['IPVN']['source_name'] ?? ''),
    ];
    $sourceRows[] = [
        'code' => 'PIB_TOTAL_REAL',
        'name' => (string)$sources['PIB_TOTAL_REAL']['name'],
        'period' => (isset($latest['pib_year']) && (int)$latest['pib_year'] > 0) ? (string)((int)$latest['pib_year']) : 'N/D',
        'value' => (float)($latest['pib_rate'] ?? 0.0),
        'unit' => (string)$sources['PIB_TOTAL_REAL']['unit'],
        'url' => trim((string)($latest['pib_source_url'] ?? '')) !== '' ? (string)$latest['pib_source_url'] : (string)$sources['PIB_TOTAL_REAL']['url'],
        'last_update' => $formatUpdate((string)($latest['pib_observado_en'] ?? ''), (string)($latest['pib_fecha_ref'] ?? '')),
        'role' => 'Actualiza FactorIngreso.',
        'operation' => 'FactorIngreso_t = FactorIngreso_(t-1) x (1 + PIB/100)^(1/4) = x ' . number_format((float)($latest['income_step'] ?? 1.0), 6, ',', '.'),
        'detail' => trim((string)($latest['pib_source_detail'] ?? '')) !== '' ? (string)$latest['pib_source_detail'] : (string)($sources['PIB_TOTAL_REAL']['source_name'] ?? ''),
    ];
    $sourceRows[] = [
        'code' => 'TASA_BANREP',
        'name' => (string)$sources['TASA_BANREP']['name'],
        'period' => (string)($latest['label'] ?? 'N/D'),
        'value' => (float)($latest['banrep_rate'] ?? 0.0),
        'unit' => (string)$sources['TASA_BANREP']['unit'],
        'url' => trim((string)($latest['banrep_source_url'] ?? '')) !== '' ? (string)$latest['banrep_source_url'] : (string)$sources['TASA_BANREP']['url'],
        'last_update' => $formatUpdate((string)($latest['banrep_observado_en'] ?? ''), (string)($latest['banrep_fecha_ref'] ?? '')),
        'role' => 'Ajusta costo financiero relativo.',
        'operation' => 'CostoFinancieroRelativo_t = (1+Tasa_t/100)/(1+Tasa_base/100) = '
            . number_format((float)($latest['rate_factor'] ?? 1.0), 6, ',', '.')
            . ' / '
            . number_format((float)($latest['base_rate_factor'] ?? 1.0), 6, ',', '.')
            . ' = '
            . number_format((float)($latest['rate_relative'] ?? 1.0), 6, ',', '.'),
        'detail' => trim((string)($latest['banrep_source_detail'] ?? '')) !== '' ? (string)$latest['banrep_source_detail'] : (string)($sources['TASA_BANREP']['source_name'] ?? ''),
    ];

    $latestSourceUpdateLabel = 'N/D';
    $latestSourceUpdateTs = null;
    foreach ($sourceRows as $sr) {
        $upd = trim((string)($sr['last_update'] ?? ''));
        if ($upd === '' || strtoupper($upd) === 'N/D') continue;
        $ts = strtotime($upd);
        if ($ts === false) continue;
        if ($latestSourceUpdateTs === null || $ts > $latestSourceUpdateTs) {
            $latestSourceUpdateTs = $ts;
            $latestSourceUpdateLabel = date('Y-m-d H:i', $ts);
        }
    }

    $changeVsPrev = null;
    if (is_array($previous)) {
        $changeVsPrev = (float)$latest['index'] - (float)$previous['index'];
    }

    return [
        'base_label' => (string)($base['label'] ?? ''),
        'latest_label' => (string)($latest['label'] ?? ''),
        'latest_index' => (float)($latest['index'] ?? 0.0),
        'latest_raw_index' => (float)($latest['raw_index'] ?? 0.0),
        'latest_index_clipped' => abs((float)($latest['index'] ?? 0.0) - (float)($latest['raw_index'] ?? 0.0)) > 0.000001,
        'change_vs_prev' => $changeVsPrev,
        'ipvn_rate_latest' => (float)($latest['ipvn_rate'] ?? 0.0),
        'pib_rate_latest' => (float)($latest['pib_rate'] ?? 0.0),
        'pib_year_latest' => (int)($latest['pib_year'] ?? 0),
        'banrep_rate_latest' => (float)($latest['banrep_rate'] ?? 0.0),
        'base_rate' => (float)($latest['base_rate'] ?? 0.0),
        'price_factor' => (float)($latest['price_factor'] ?? 1.0),
        'income_factor' => (float)($latest['income_factor'] ?? 1.0),
        'income_vs_price' => (float)($latest['income_vs_price'] ?? 1.0),
        'rate_relative' => (float)($latest['rate_relative'] ?? 1.0),
        'price_step_latest' => (float)($latest['price_step'] ?? 1.0),
        'income_step_latest' => (float)($latest['income_step'] ?? 1.0),
        'rate_factor_latest' => (float)($latest['rate_factor'] ?? 1.0),
        'base_rate_factor_latest' => (float)($latest['base_rate_factor'] ?? 1.0),
        'latest_source_update_label' => $latestSourceUpdateLabel,
        'source_rows' => $sourceRows,
    ];
}

function getIndicatorSeriesAscByCode(mysqli $db, int $areaId, string $code, int $limit = 240): array
{
    $indicator = fetchIndicatorByCode($db, $areaId, $code);
    if (!is_array($indicator)) return [];
    $indicatorId = (int)($indicator['id'] ?? 0);
    if ($indicatorId <= 0) return [];
    $periodicity = (string)($indicator['periodicidad'] ?? 'mensual');

    $limit = max(24, min(1200, $limit));
    $st = $db->prepare(
        "SELECT periodo_anio,periodo_mes,periodo_trimestre,periodo_orden,valor
         FROM macro_indicadores_valores
         WHERE indicador_id=?
         ORDER BY periodo_orden DESC, id DESC
         LIMIT " . $limit
    );
    if (!$st) return [];
    $st->bind_param('i', $indicatorId);
    $st->execute();
    $rowsDesc = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $rowsAsc = array_reverse($rowsDesc);
    $out = [];
    foreach ($rowsAsc as $r) {
        $y = (int)($r['periodo_anio'] ?? 0);
        $m = isset($r['periodo_mes']) ? (int)$r['periodo_mes'] : null;
        $q = isset($r['periodo_trimestre']) ? (int)$r['periodo_trimestre'] : null;
        $v = parseFloatLoose((string)($r['valor'] ?? ''));
        if ($v === null || !is_finite($v)) continue;
        if ($y < 2000 || $y > ((int)date('Y') + 2)) continue;
        $out[] = [
            'year' => $y,
            'month' => $m,
            'quarter' => $q,
            'value' => (float)$v,
            'label' => periodLabel($y, $m, $q, $periodicity),
            'order' => (int)($r['periodo_orden'] ?? periodOrder($y, $m, $q, $periodicity)),
        ];
    }
    return $out;
}

function latestIndicatorValueByCode(mysqli $db, int $areaId, string $code): ?array
{
    $rows = getIndicatorSeriesAscByCode($db, $areaId, $code, 240);
    $n = count($rows);
    if ($n === 0) return null;
    $latest = $rows[$n - 1];
    $prev = $n >= 2 ? $rows[$n - 2] : null;
    return [
        'latest' => $latest,
        'prev' => $prev,
        'delta' => is_array($prev) ? ((float)$latest['value'] - (float)$prev['value']) : null,
    ];
}

function annualSeriesByCode(mysqli $db, int $areaId, string $code, int $maxYears = 10): array
{
    $maxYears = max(3, min(30, $maxYears));
    $rows = getIndicatorSeriesAscByCode($db, $areaId, $code, 360);
    if (count($rows) === 0) return [];

    $byYear = [];
    foreach ($rows as $r) {
        $year = (int)($r['year'] ?? 0);
        $value = parseFloatLoose((string)($r['value'] ?? ''));
        if ($year < 1900 || $year > ((int)date('Y') + 2) || $value === null || !is_finite($value)) continue;
        $order = (int)($r['order'] ?? 0);
        if (!isset($byYear[$year]) || $order >= (int)($byYear[$year]['order'] ?? -1)) {
            $byYear[$year] = [
                'year' => $year,
                'value' => (float)$value,
                'order' => $order,
                'label' => (string)($r['label'] ?? (string)$year),
            ];
        }
    }
    if (count($byYear) === 0) return [];
    ksort($byYear, SORT_NUMERIC);
    if (count($byYear) > $maxYears) {
        $byYear = array_slice($byYear, -$maxYears, null, true);
    }
    return $byYear;
}

function latestCityBenchmarkRowsByIndicatorId(mysqli $db, int $indicatorId, int $limit = 20): array
{
    $limit = max(1, min(80, $limit));
    if ($indicatorId <= 0 || !tableExists($db, 'macro_accesibilidad_ciudad_anual')) {
        return ['year' => 0, 'rows' => []];
    }

    $latestYear = 0;
    $stYear = $db->prepare(
        'SELECT MAX(periodo_anio) AS latest_year
         FROM macro_accesibilidad_ciudad_anual
         WHERE indicador_id=?'
    );
    if ($stYear) {
        $stYear->bind_param('i', $indicatorId);
        $stYear->execute();
        $yearRow = $stYear->get_result()->fetch_assoc();
        $stYear->close();
        $latestYear = (int)($yearRow['latest_year'] ?? 0);
    }
    if ($latestYear <= 0) return ['year' => 0, 'rows' => []];

    $rows = [];
    $stRows = $db->prepare(
        'SELECT scope_code,scope_nombre,valor,observaciones
         FROM macro_accesibilidad_ciudad_anual
         WHERE indicador_id=? AND periodo_anio=?
         ORDER BY valor DESC, scope_nombre ASC'
    );
    if ($stRows) {
        $stRows->bind_param('ii', $indicatorId, $latestYear);
        $stRows->execute();
        $rawRows = $stRows->get_result()->fetch_all(MYSQLI_ASSOC);
        $stRows->close();
        foreach ($rawRows as $row) {
            $value = parseFloatLoose((string)($row['valor'] ?? ''));
            if ($value === null || !is_finite($value)) continue;
            $rows[] = [
                'scope_code' => strtoupper(trim((string)($row['scope_code'] ?? ''))),
                'scope_nombre' => trim((string)($row['scope_nombre'] ?? '')),
                'valor' => (float)$value,
                'observaciones' => trim((string)($row['observaciones'] ?? '')),
            ];
        }
    }
    if (count($rows) > $limit) {
        $rows = array_slice($rows, 0, $limit);
    }

    return ['year' => $latestYear, 'rows' => $rows];
}

function quarterlyAccumulated4TByCode(mysqli $db, int $areaId, string $code): ?array
{
    $rows = getIndicatorSeriesAscByCode($db, $areaId, $code, 240);
    $qRows = [];
    foreach ($rows as $r) {
        $q = (int)($r['quarter'] ?? 0);
        $v = (float)($r['value'] ?? 0.0);
        if ($q < 1 || $q > 4) continue;
        if (!is_finite($v) || $v <= -80.0 || $v >= 80.0) continue;
        $qRows[] = $r;
    }
    $n = count($qRows);
    if ($n < 4) return null;

    $acc4 = 1.0;
    for ($i = $n - 4; $i < $n; $i++) {
        $acc4 *= (1.0 + ((float)$qRows[$i]['value'] / 100.0));
    }
    $current = ($acc4 - 1.0) * 100.0;

    $prev = null;
    if ($n >= 5) {
        $accPrev = 1.0;
        for ($i = $n - 5; $i < $n - 1; $i++) {
            $accPrev *= (1.0 + ((float)$qRows[$i]['value'] / 100.0));
        }
        $prev = ($accPrev - 1.0) * 100.0;
    }

    $last = $qRows[$n - 1];
    return [
        'value' => (float)$current,
        'prev' => $prev,
        'delta' => ($prev !== null) ? ((float)$current - (float)$prev) : null,
        'label' => (string)($last['label'] ?? 'N/D'),
    ];
}

function buildMacroActionSemaforo(mysqli $db, int $areaId): ?array
{
    if ($areaId !== 2) return null;
    $signals = [];
    $score = 0;

    $acc = latestIndicatorValueByCode($db, $areaId, 'ACCESIBILIDAD_VIVIENDA');
    if (is_array($acc) && is_array($acc['latest'] ?? null)) {
        $v = (float)($acc['latest']['value'] ?? 0.0);
        $d = isset($acc['delta']) && $acc['delta'] !== null ? (float)$acc['delta'] : null;
        $pts = 0;
        $state = 'Neutro';
        $rule = 'Favorable si >=105 y sin deterioro; alerta si <95 o cae >2 puntos.';
        if ($v >= 105.0 && ($d === null || $d >= 0.0)) {
            $pts = 1;
            $state = 'Favorable';
        } elseif ($v < 95.0 || ($d !== null && $d <= -2.0)) {
            $pts = -1;
            $state = 'Alerta';
        }
        $signals[] = [
            'name' => 'Accesibilidad',
            'value_text' => number_format($v, 2, ',', '.') . ' (' . (string)($acc['latest']['label'] ?? 'N/D') . ')'
                . ($d !== null ? ' | Delta: ' . number_format($d, 2, ',', '.') : ''),
            'rule' => $rule,
            'state' => $state,
            'points' => $pts,
        ];
        $score += $pts;
    }

    $ipc = latestIndicatorValueByCode($db, $areaId, 'INFLACION_IPC_TRIM');
    if (is_array($ipc) && is_array($ipc['latest'] ?? null)) {
        $v = (float)($ipc['latest']['value'] ?? 0.0);
        $pts = 0;
        $state = 'Neutro';
        $rule = 'Favorable <=5%; neutro 5%-7%; alerta >7%.';
        if ($v <= 5.0) {
            $pts = 1;
            $state = 'Favorable';
        } elseif ($v > 7.0) {
            $pts = -1;
            $state = 'Alerta';
        }
        $signals[] = [
            'name' => 'Inflacion IPC (YoY)',
            'value_text' => number_format($v, 2, ',', '.') . '% (' . (string)($ipc['latest']['label'] ?? 'N/D') . ')',
            'rule' => $rule,
            'state' => $state,
            'points' => $pts,
        ];
        $score += $pts;
    }

    $ipvn4 = quarterlyAccumulated4TByCode($db, $areaId, 'IPVN');
    if (is_array($ipvn4)) {
        $v = (float)($ipvn4['value'] ?? 0.0);
        $pts = 0;
        $state = 'Neutro';
        $rule = 'Favorable >=8%; neutro 2%-8%; alerta <2% en variacion anual acumulada 4T.';
        if ($v >= 8.0) {
            $pts = 1;
            $state = 'Favorable';
        } elseif ($v < 2.0) {
            $pts = -1;
            $state = 'Alerta';
        }
        $signals[] = [
            'name' => 'IPVN anual acumulado (4T)',
            'value_text' => number_format($v, 2, ',', '.') . '% (corte ' . (string)($ipvn4['label'] ?? 'N/D') . ')',
            'rule' => $rule,
            'state' => $state,
            'points' => $pts,
        ];
        $score += $pts;
    }

    $ipvu4 = quarterlyAccumulated4TByCode($db, $areaId, 'IPVU');
    if (is_array($ipvu4)) {
        $v = (float)($ipvu4['value'] ?? 0.0);
        $pts = 0;
        $state = 'Neutro';
        $rule = 'Favorable >=6%; neutro 1%-6%; alerta <1% en variacion anual acumulada 4T.';
        if ($v >= 6.0) {
            $pts = 1;
            $state = 'Favorable';
        } elseif ($v < 1.0) {
            $pts = -1;
            $state = 'Alerta';
        }
        $signals[] = [
            'name' => 'IPVU anual acumulado (4T)',
            'value_text' => number_format($v, 2, ',', '.') . '% (corte ' . (string)($ipvu4['label'] ?? 'N/D') . ')',
            'rule' => $rule,
            'state' => $state,
            'points' => $pts,
        ];
        $score += $pts;
    }

    $rate = latestIndicatorValueByCode($db, $areaId, 'TASA_BANREP');
    if (is_array($rate) && is_array($rate['latest'] ?? null)) {
        $v = (float)($rate['latest']['value'] ?? 0.0);
        $d = isset($rate['delta']) && $rate['delta'] !== null ? (float)$rate['delta'] : null;
        $pts = 0;
        $state = 'Neutro';
        $rule = 'Favorable <=9% y estable/bajando; alerta >=11% y subiendo.';
        if ($v <= 9.0 && ($d === null || $d <= 0.0)) {
            $pts = 1;
            $state = 'Favorable';
        } elseif ($v >= 11.0 && ($d !== null && $d > 0.0)) {
            $pts = -1;
            $state = 'Alerta';
        }
        $signals[] = [
            'name' => 'Tasa BanRep',
            'value_text' => number_format($v, 2, ',', '.') . '% (' . (string)($rate['latest']['label'] ?? 'N/D') . ')'
                . ($d !== null ? ' | Delta: ' . number_format($d, 2, ',', '.') : ''),
            'rule' => $rule,
            'state' => $state,
            'points' => $pts,
        ];
        $score += $pts;
    }

    if (count($signals) === 0) return null;

    $action = 'MANTEN';
    $badgeClass = 'warning';
    $summary = 'Escenario mixto: conserva precio objetivo y ajusta tacticamente por zona/segmento.';
    $actionSteps = [
        'Mantener bandas de precio y revisar dispersion por microzona.',
        'Priorizar rotacion de inventario con seguimiento semanal de conversion.',
        'Actualizar supuestos de costos y demanda en comite comercial.',
    ];
    if ($score >= 2) {
        $action = 'SUBE';
        $badgeClass = 'success';
        $summary = 'Contexto favorable: hay espacio para subir precio de forma selectiva y disciplinada.';
        $actionSteps = [
            'Subir precio de lista de forma gradual por segmentos con mayor traccion.',
            'Defender margen en captacion y reducir descuentos no justificados.',
            'Acelerar comercializacion de unidades con mejor absorcion esperada.',
        ];
    } elseif ($score <= -2) {
        $action = 'AJUSTA';
        $badgeClass = 'danger';
        $summary = 'Contexto de alerta: ajustar estrategia comercial para proteger absorcion y caja.';
        $actionSteps = [
            'Ajustar precio/canon objetivo en segmentos con mayor friccion de cierre.',
            'Fortalecer filtros de riesgo y seguimiento de cartera/cobranza.',
            'Enfocar inventario en productos con mayor profundidad de demanda real.',
        ];
    }

    return [
        'action' => $action,
        'badge_class' => $badgeClass,
        'score' => $score,
        'summary' => $summary,
        'signals' => $signals,
        'steps' => $actionSteps,
    ];
}

function buildMacroToolsSummary(
    ?array $actionSemaforoData,
    string $focusCode,
    ?float $latestValue,
    ?float $changeVsPrev,
    string $trendLabel,
    string $latestLabel,
    string $freshnessNote
): array {
    $actionLabel = 'MANTEN';
    $actionClass = 'warning';
    $actionSummary = 'Escenario mixto: mantener precio base y ajustar tacticamente por segmento.';

    if (is_array($actionSemaforoData)) {
        $actionLabel = strtoupper(trim((string)($actionSemaforoData['action'] ?? 'MANTEN')));
        $actionClass = (string)($actionSemaforoData['badge_class'] ?? 'warning');
        $actionSummary = trim((string)($actionSemaforoData['summary'] ?? $actionSummary));
        if ($actionLabel === '') $actionLabel = 'MANTEN';
    } else {
        if (strtoupper($trendLabel) === 'ACELERANDO') {
            $actionLabel = 'SUBE';
            $actionClass = 'success';
            $actionSummary = 'El ritmo reciente sugiere espacio para subir precio de forma selectiva.';
        } elseif (strtoupper($trendLabel) === 'DESACELERANDO') {
            $actionLabel = 'AJUSTA';
            $actionClass = 'danger';
            $actionSummary = 'El ritmo reciente sugiere ajustar precio/estrategia para proteger absorcion.';
        }
    }

    $riskScore = 50;
    $riskDrivers = [];
    if (strtoupper($trendLabel) === 'DESACELERANDO') {
        $riskScore += 15;
        $riskDrivers[] = 'Tendencia reciente desacelerando.';
    } elseif (strtoupper($trendLabel) === 'ACELERANDO') {
        $riskScore -= 10;
        $riskDrivers[] = 'Tendencia reciente acelerando.';
    }
    if ($freshnessNote !== '') {
        $riskScore += 20;
        $riskDrivers[] = 'Hay rezago de fuente o periodo pendiente de publicacion oficial.';
    }
    if ($changeVsPrev !== null) {
        $absDelta = abs((float)$changeVsPrev);
        if ($absDelta >= 2.0) {
            $riskScore += 10;
            $riskDrivers[] = 'Cambio brusco vs periodo anterior.';
        } elseif ($absDelta >= 1.0) {
            $riskScore += 5;
            $riskDrivers[] = 'Cambio moderado vs periodo anterior.';
        }
    }
    if (is_array($actionSemaforoData)) {
        $score = (int)($actionSemaforoData['score'] ?? 0);
        if ($score >= 2) $riskScore -= 10;
        if ($score <= -2) $riskScore += 15;
    }
    $riskScore = max(0, min(100, $riskScore));

    $riskLabel = 'Riesgo medio';
    $riskClass = 'warning';
    if ($riskScore <= 35) {
        $riskLabel = 'Riesgo bajo';
        $riskClass = 'success';
    } elseif ($riskScore >= 66) {
        $riskLabel = 'Riesgo alto';
        $riskClass = 'danger';
    }
    if (count($riskDrivers) === 0) {
        $riskDrivers[] = 'Sin alertas relevantes en la lectura actual.';
    }

    $tasks = [];
    if ($freshnessNote !== '') {
        $tasks[] = 'Sincronizar indicador y verificar la fuente del ultimo dato antes de decidir precio.';
    }
    if (usesCityBenchmarkBlockCode($focusCode)) {
        $primaryScopeTask = accessibilityPrimaryScopeLabelForIndicator($focusCode);
        $tasks[] = 'Revisar ' . $primaryScopeTask . ' vs benchmark anual para confirmar si la decision local esta alineada al mercado.';
    }
    $tasks[] = 'Actualizar la base de inmuebles promocionados por carga masiva CSV (zona, estrato, tipo, habitaciones, tarifa y ocupacion).';
    if (is_array($actionSemaforoData) && count((array)($actionSemaforoData['steps'] ?? [])) > 0) {
        foreach ((array)$actionSemaforoData['steps'] as $s) {
            $t = trim((string)$s);
            if ($t !== '') $tasks[] = $t;
        }
    } else {
        if ($actionLabel === 'SUBE') {
            $tasks[] = 'Subir precio de forma gradual en segmentos con mejor traccion.';
        } elseif ($actionLabel === 'AJUSTA') {
            $tasks[] = 'Ajustar precio/canon y fortalecer seguimiento de conversion.';
        } else {
            $tasks[] = 'Mantener precio objetivo y ajustar microzona/segmento segun demanda.';
        }
    }
    $tasks[] = 'Registrar en comite la decision y el soporte tecnico (indicador, periodo y fuente).';

    $tasksUnique = [];
    foreach ($tasks as $task) {
        $key = strtolower(trim((string)$task));
        if ($key === '' || isset($tasksUnique[$key])) continue;
        $tasksUnique[$key] = trim((string)$task);
    }
    $tasksFinal = array_values($tasksUnique);
    $tasksFinal = array_slice($tasksFinal, 0, 5);

    $latestText = 'N/D';
    if ($latestValue !== null) {
        $latestText = number_format((float)$latestValue, 2, ',', '.') . ' (' . $latestLabel . ')';
        if ($changeVsPrev !== null) {
            $latestText .= ' | Delta: ' . number_format((float)$changeVsPrev, 2, ',', '.');
        }
    }

    return [
        'action_label' => $actionLabel,
        'action_class' => $actionClass,
        'action_summary' => $actionSummary,
        'risk_score' => $riskScore,
        'risk_label' => $riskLabel,
        'risk_class' => $riskClass,
        'risk_drivers' => $riskDrivers,
        'tasks' => $tasksFinal,
        'latest_text' => $latestText,
    ];
}

function buildRealEstateStrategicSummary(mysqli $db, int $areaId, ?array $actionSemaforoData = null): ?array
{
    if ($areaId !== 2) return null;

    $signals = [];
    $score = 0;
    $pushSignal = static function (
        array &$signalsRef,
        int &$scoreRef,
        string $name,
        string $valueText,
        string $state,
        string $tone,
        int $points,
        string $reading
    ): void {
        $signalsRef[] = [
            'name' => $name,
            'value_text' => $valueText,
            'state' => $state,
            'tone' => $tone,
            'points' => $points,
            'reading' => $reading,
        ];
        $scoreRef += $points;
    };

    $riesgoPais = latestIndicatorValueByCode($db, $areaId, 'RIESGO_PAIS');
    if (is_array($riesgoPais) && is_array($riesgoPais['latest'] ?? null)) {
        $v = (float)($riesgoPais['latest']['value'] ?? 0.0);
        $d = isset($riesgoPais['delta']) && $riesgoPais['delta'] !== null ? (float)$riesgoPais['delta'] : null;
        $pts = 0;
        $state = 'Vigilancia';
        $tone = 'warning';
        $reading = 'Prima de riesgo intermedia.';
        if ($v > 700.0) {
            $pts = -2;
            $state = 'Alerta';
            $tone = 'danger';
            $reading = 'Costo de capital alto para decisiones de expansion.';
        } elseif ($v < 400.0) {
            $pts = 1;
            $state = 'Saludable';
            $tone = 'success';
            $reading = 'Contexto financiero mas estable para negocio inmobiliario.';
        }
        if ($d !== null) {
            if ($d > 0.0) {
                $pts -= 1;
                $reading .= ' Viene subiendo.';
            } elseif ($d < 0.0) {
                $pts += 1;
                $reading .= ' Viene bajando.';
            }
        }
        $pts = max(-3, min(2, $pts));
        $valueText = number_format($v, 2, ',', '.') . ' pb'
            . ($d !== null ? ' | Delta: ' . ($d >= 0 ? '+' : '') . number_format($d, 2, ',', '.') : '');
        $pushSignal($signals, $score, 'Riesgo pais', $valueText, $state, $tone, $pts, $reading);
    }

    $banrep = latestIndicatorValueByCode($db, $areaId, 'TASA_BANREP');
    if (is_array($banrep) && is_array($banrep['latest'] ?? null)) {
        $v = (float)($banrep['latest']['value'] ?? 0.0);
        $d = isset($banrep['delta']) && $banrep['delta'] !== null ? (float)$banrep['delta'] : null;
        $pts = 0;
        $state = 'Vigilancia';
        $tone = 'warning';
        $reading = 'Costo financiero en zona intermedia.';
        if ($v <= 9.0 && ($d === null || $d <= 0.0)) {
            $pts = 1;
            $state = 'Saludable';
            $tone = 'success';
            $reading = 'Favorece accesibilidad y conversion comercial.';
        } elseif ($v >= 11.0 && ($d !== null && $d > 0.0)) {
            $pts = -2;
            $state = 'Alerta';
            $tone = 'danger';
            $reading = 'Encarece credito y aumenta friccion de cierre.';
        } elseif ($v >= 11.0) {
            $pts = -1;
            $state = 'Vigilancia';
            $tone = 'warning';
            $reading = 'Nivel alto, aunque sin aceleracion reciente.';
        }
        $valueText = number_format($v, 2, ',', '.') . '%'
            . ($d !== null ? ' | Delta: ' . ($d >= 0 ? '+' : '') . number_format($d, 2, ',', '.') : '');
        $pushSignal($signals, $score, 'Tasa BanRep', $valueText, $state, $tone, $pts, $reading);
    }

    $acc = latestIndicatorValueByCode($db, $areaId, 'ACCESIBILIDAD_VIVIENDA');
    if (is_array($acc) && is_array($acc['latest'] ?? null)) {
        $v = (float)($acc['latest']['value'] ?? 0.0);
        $d = isset($acc['delta']) && $acc['delta'] !== null ? (float)$acc['delta'] : null;
        $pts = 0;
        $state = 'Vigilancia';
        $tone = 'warning';
        $reading = 'Capacidad de compra en zona mixta.';
        if ($v >= 105.0 && ($d === null || $d >= 0.0)) {
            $pts = 2;
            $state = 'Saludable';
            $tone = 'success';
            $reading = 'Demanda solvente mas amplia y mayor traccion.';
        } elseif ($v < 95.0 || ($d !== null && $d <= -2.0)) {
            $pts = -2;
            $state = 'Alerta';
            $tone = 'danger';
            $reading = 'Mayor esfuerzo de compra; cuidar metas de absorcion.';
        }
        $valueText = number_format($v, 2, ',', '.')
            . ($d !== null ? ' | Delta: ' . ($d >= 0 ? '+' : '') . number_format($d, 2, ',', '.') : '');
        $pushSignal($signals, $score, 'Accesibilidad vivienda', $valueText, $state, $tone, $pts, $reading);
    }

    $rem = latestIndicatorValueByCode($db, $areaId, 'REMESAS_RECIBIDAS_COL');
    if (is_array($rem) && is_array($rem['latest'] ?? null)) {
        $v = (float)($rem['latest']['value'] ?? 0.0);
        $d = isset($rem['delta']) && $rem['delta'] !== null ? (float)$rem['delta'] : null;
        $pts = 0;
        $state = 'Vigilancia';
        $tone = 'warning';
        $reading = 'Soporte externo de hogares en zona media.';
        if ($v >= 3.0) {
            $pts = 1;
            $state = 'Saludable';
            $tone = 'success';
            $reading = 'Buen soporte de liquidez para compra/mejora de vivienda.';
        } elseif ($v < 2.0) {
            $pts = -1;
            $state = 'Alerta';
            $tone = 'danger';
            $reading = 'Soporte externo debil para demanda inmobiliaria.';
        }
        if ($d !== null && $d < 0.0) {
            $pts -= 1;
            $reading .= ' Viene decreciendo.';
        } elseif ($d !== null && $d > 0.0) {
            $reading .= ' Viene creciendo.';
        }
        $pts = max(-2, min(2, $pts));
        $valueText = number_format($v, 2, ',', '.') . '% PIB'
            . ($d !== null ? ' | Delta: ' . ($d >= 0 ? '+' : '') . number_format($d, 2, ',', '.') : '');
        $pushSignal($signals, $score, 'Remesas (% PIB)', $valueText, $state, $tone, $pts, $reading);
    }

    $remAbs = latestIndicatorValueByCode($db, $areaId, 'REMESAS_VALOR_USD_COL');
    if (is_array($remAbs) && is_array($remAbs['latest'] ?? null)) {
        $v = (float)($remAbs['latest']['value'] ?? 0.0);
        $d = isset($remAbs['delta']) && $remAbs['delta'] !== null ? (float)$remAbs['delta'] : null;
        $billions = $v / 1000000000.0;
        $tone = 'warning';
        $state = 'Vigilancia';
        $reading = 'Mide tamano absoluto del flujo de remesas; usar junto con % PIB.';
        $pts = 0;
        if ($d !== null && $d > 0.0) {
            $tone = 'success';
            $state = 'Saludable';
            $reading .= ' Viene creciendo.';
        } elseif ($d !== null && $d < 0.0) {
            $tone = 'danger';
            $state = 'Alerta';
            $reading .= ' Viene decreciendo.';
        }
        $valueText = number_format($v, 0, ',', '.') . ' USD'
            . ' (aprox. ' . number_format($billions, 2, ',', '.') . ' mil MM)'
            . ($d !== null ? ' | Delta: ' . ($d >= 0 ? '+' : '') . number_format($d, 0, ',', '.') : '');
        $pushSignal($signals, $score, 'Remesas (valor absoluto)', $valueText, $state, $tone, $pts, $reading);
    }

    $ied = latestIndicatorValueByCode($db, $areaId, 'IED_NETA_COL');
    if (is_array($ied) && is_array($ied['latest'] ?? null)) {
        $v = (float)($ied['latest']['value'] ?? 0.0);
        $d = isset($ied['delta']) && $ied['delta'] !== null ? (float)$ied['delta'] : null;
        $pts = 0;
        $state = 'Vigilancia';
        $tone = 'warning';
        $reading = 'Apetito de inversion externo moderado.';
        if ($v >= 4.0) {
            $pts = 1;
            $state = 'Saludable';
            $tone = 'success';
            $reading = 'Flujo externo favorable para confianza y actividad.';
        } elseif ($v < 1.0) {
            $pts = -1;
            $state = 'Alerta';
            $tone = 'danger';
            $reading = 'Flujo externo bajo para sostener expansion.';
        }
        if ($v < 0.0) {
            $pts = -2;
            $state = 'Alerta';
            $tone = 'danger';
            $reading = 'Salida neta de capital externo.';
        }
        if ($d !== null && $d < 0.0) {
            $pts -= 1;
            $reading .= ' Viene decreciendo.';
        } elseif ($d !== null && $d > 0.0) {
            $reading .= ' Viene creciendo.';
        }
        $pts = max(-3, min(2, $pts));
        $valueText = number_format($v, 2, ',', '.') . '% PIB'
            . ($d !== null ? ' | Delta: ' . ($d >= 0 ? '+' : '') . number_format($d, 2, ',', '.') : '');
        $pushSignal($signals, $score, 'IED neta (% PIB)', $valueText, $state, $tone, $pts, $reading);
    }

    $ipc = latestIndicatorValueByCode($db, $areaId, 'INFLACION_IPC_TRIM');
    if (is_array($ipc) && is_array($ipc['latest'] ?? null)) {
        $v = (float)($ipc['latest']['value'] ?? 0.0);
        $pts = 0;
        $state = 'Vigilancia';
        $tone = 'warning';
        $reading = 'Presion de precios intermedia.';
        if ($v <= 5.0) {
            $pts = 1;
            $state = 'Saludable';
            $tone = 'success';
            $reading = 'Inflacion controlada para decisiones comerciales.';
        } elseif ($v > 7.0) {
            $pts = -1;
            $state = 'Alerta';
            $tone = 'danger';
            $reading = 'Presion de precios alta; cuidar margen y ticket.';
        }
        $valueText = number_format($v, 2, ',', '.') . '%';
        $pushSignal($signals, $score, 'Inflacion IPC (YoY)', $valueText, $state, $tone, $pts, $reading);
    }

    $desemp = latestIndicatorValueByCode($db, $areaId, 'TASA_DESEMPLEO');
    if (is_array($desemp) && is_array($desemp['latest'] ?? null)) {
        $v = (float)($desemp['latest']['value'] ?? 0.0);
        $pts = 0;
        $state = 'Vigilancia';
        $tone = 'warning';
        $reading = 'Mercado laboral en zona media.';
        if ($v <= 9.0) {
            $pts = 1;
            $state = 'Saludable';
            $tone = 'success';
            $reading = 'Mejor base de demanda efectiva.';
        } elseif ($v > 12.0) {
            $pts = -1;
            $state = 'Alerta';
            $tone = 'danger';
            $reading = 'Mayor sensibilidad de demanda a precio y cuota.';
        }
        $valueText = number_format($v, 2, ',', '.') . '%';
        $pushSignal($signals, $score, 'Desempleo', $valueText, $state, $tone, $pts, $reading);
    }

    $ipvn4 = quarterlyAccumulated4TByCode($db, $areaId, 'IPVN');
    if (is_array($ipvn4)) {
        $v = (float)($ipvn4['value'] ?? 0.0);
        $pts = 0;
        $state = 'Vigilancia';
        $tone = 'warning';
        $reading = 'Ritmo de precios en fase intermedia.';
        if ($v >= 8.0) {
            $pts = 1;
            $state = 'Saludable';
            $tone = 'success';
            $reading = 'Traccion de precios en vivienda nueva.';
        } elseif ($v < 2.0) {
            $pts = -1;
            $state = 'Alerta';
            $tone = 'danger';
            $reading = 'Enfriamiento de dinamica de precios en vivienda nueva.';
        }
        $valueText = number_format($v, 2, ',', '.') . '% anual 4T';
        $pushSignal($signals, $score, 'IPVN acumulado 4T', $valueText, $state, $tone, $pts, $reading);
    }

    if (is_array($actionSemaforoData)) {
        $act = strtoupper(trim((string)($actionSemaforoData['action'] ?? 'MANTEN')));
        $pts = 0;
        $state = 'Vigilancia';
        $tone = 'warning';
        if ($act === 'SUBE') {
            $pts = 1;
            $state = 'Saludable';
            $tone = 'success';
        } elseif ($act === 'AJUSTA') {
            $pts = -1;
            $state = 'Alerta';
            $tone = 'danger';
        }
        $valueText = 'Score ' . (int)($actionSemaforoData['score'] ?? 0);
        $reading = (string)($actionSemaforoData['summary'] ?? 'Sin resumen de accion.');
        $pushSignal($signals, $score, 'Semaforo macro', $valueText, $state, $tone, $pts, $reading);
    }

    if (count($signals) === 0) return null;

    $scenarioLabel = 'Crecimiento selectivo';
    $scenarioClass = 'warning';
    $summary = 'Escenario mixto: crecer con disciplina, priorizando rotacion, calidad de cartera y caja.';
    $perspective = 'Perspectiva base 6-12 meses: avance moderado con ventanas puntuales por segmento y microzona.';
    $plan = [
        'Ajustar precio de forma quirurgica por microzona, evitando movimientos generales.',
        'Concentrar captacion en producto con rotacion comprobada y demanda solvente.',
        'Fortalecer filtros de riesgo y seguimiento de mora/cobranza por cohorte.',
        'Blindar caja y calendario de inversion: ejecutar solo proyectos con absorcion validada.',
        'Comite semanal con tablero macro + conversion comercial para decisiones rapidas.',
    ];

    if ($score >= 4) {
        $scenarioLabel = 'Expansion selectiva';
        $scenarioClass = 'success';
        $summary = 'Entorno favorable para expandir de forma selectiva, manteniendo control de riesgo.';
        $perspective = 'Perspectiva base 6-12 meses: mayor traccion comercial y posibilidad de crecer ticket en segmentos fuertes.';
        $plan = [
            'Subir precio gradualmente en segmentos con alta absorcion y baja elasticidad.',
            'Acelerar captacion en zonas con evidencia de demanda sostenible.',
            'Escalar inversion comercial/canales donde la conversion ya esta validada.',
            'Proteger margen con control de descuentos y tiempos de inventario.',
            'Mantener semaforo de riesgo activo para evitar sobreexpansion.',
        ];
    } elseif ($score <= -3) {
        $scenarioLabel = 'Defensa activa';
        $scenarioClass = 'danger';
        $summary = 'Entorno retador: prioridad en absorcion, caja y control de riesgo sobre crecimiento agresivo.';
        $perspective = 'Perspectiva base 6-12 meses: mercado mas selectivo, con mayor sensibilidad a tasa, riesgo y liquidez.';
        $plan = [
            'Priorizar salida de inventario con mayor friccion antes de abrir nuevas apuestas.',
            'Ajustar precio/canon por segmento para sostener conversion y flujo.',
            'Endurecer originacion y reforzar cobranza preventiva.',
            'Congelar expansion no esencial hasta ver mejora sostenida de senales macro.',
            'Monitorear semanalmente riesgo pais, accesibilidad, remesas e IED para recalibrar.',
        ];
    }

    $riskScore = max(0, min(100, (int)round(50 - ((float)$score * 5.0))));
    $riskLabel = 'Riesgo medio';
    $riskClass = 'warning';
    if ($riskScore <= 35) {
        $riskLabel = 'Riesgo bajo';
        $riskClass = 'success';
    } elseif ($riskScore >= 66) {
        $riskLabel = 'Riesgo alto';
        $riskClass = 'danger';
    }

    $triggers = [
        'Pasar a Expansion selectiva si riesgo pais se mantiene bajando y por debajo de 650 pb, con accesibilidad estable/mejorando.',
        'Mantener Crecimiento selectivo si las senales siguen mixtas (unas mejoran y otras se deterioran).',
        'Pasar a Defensa activa si riesgo pais supera 850 pb con sesgo al alza, o si accesibilidad cae de forma sostenida.',
        'En Remesas e IED: crecimiento sostenido mejora perspectiva; caidas consecutivas exigen prudencia en metas e inversion.',
    ];

    return [
        'scenario_label' => $scenarioLabel,
        'scenario_class' => $scenarioClass,
        'summary' => $summary,
        'perspective' => $perspective,
        'risk_score' => $riskScore,
        'risk_label' => $riskLabel,
        'risk_class' => $riskClass,
        'signals' => $signals,
        'plan' => $plan,
        'triggers' => $triggers,
        'score' => $score,
    ];
}

function academicChartNotes(string $code, string $periodicity, string $unit, ?float $latestValue = null): array
{
    $code = strtoupper(trim($code));
    $appendVacancyDays = static function (array &$notes, float $vacancyPct, string $seriesPeriodicity): void {
        $vac = max(0.0, min(100.0, $vacancyPct));
        $occ = 100.0 - $vac;
        $periodDays = 30.0;
        if ($seriesPeriodicity === 'trimestral') {
            $periodDays = 90.0;
        } elseif ($seriesPeriodicity === 'anual') {
            $periodDays = 365.0;
        }
        $vacDaysPeriod = ($vac / 100.0) * $periodDays;
        $occDaysPeriod = ($occ / 100.0) * $periodDays;
        $vacDaysYear = ($vac / 100.0) * 365.0;
        $occDaysYear = ($occ / 100.0) * 365.0;
        $periodLabel = $seriesPeriodicity === 'trimestral' ? 'trimestre' : ($seriesPeriodicity === 'anual' ? 'ano' : 'mes');

        $notes[] = 'Conversion a dias (' . $periodLabel . '): vacancia ' . number_format($vacDaysPeriod, 1, ',', '.') . ' dias y ocupacion ' . number_format($occDaysPeriod, 1, ',', '.') . ' dias por cada ' . number_format($periodDays, 0, ',', '.') . ' dias.';
        $notes[] = 'Equivalencia anual: vacancia ' . number_format($vacDaysYear, 1, ',', '.') . ' dias y ocupacion ' . number_format($occDaysYear, 1, ',', '.') . ' dias por cada 365 dias.';
    };

    $notes = [
        'Grafico de lectura ejecutiva: historico oficial + tendencia + proyeccion orientativa.',
        'La proyeccion rapida no reemplaza modelos econometricos ni comunicados oficiales.',
    ];
    if ($periodicity === 'trimestral') {
        $notes[] = 'Frecuencia trimestral: cada barra corresponde a un trimestre (T1, T2, T3, T4).';
    } elseif ($periodicity === 'mensual') {
        $notes[] = 'Frecuencia mensual: cada barra corresponde al ultimo dato del mes disponible.';
    } else {
        $notes[] = 'Frecuencia anual: cada barra corresponde al cierre oficial del ano.';
    }

    if ($code === 'IPC_INDICE_TRIM') {
        $notes[] = 'IPC indice base 100: mide nivel de precios acumulado, no la tasa de inflacion del periodo.';
        $notes[] = 'Nota tecnica: si la fuente publica el indice en escala base 1, el sistema lo convierte a base 100 para mantener lectura academica consistente.';
        if ($latestValue !== null) {
            $delta = $latestValue - 100.0;
            $notes[] = 'Lectura base 100: nivel actual ' . number_format($latestValue, 2, ',', '.') . ' implica ' . number_format($delta, 2, ',', '.') . '% sobre la base 100.';
        }
        $notes[] = 'Ejemplo de lectura: si el indice pasa de 132 a 136, el nivel de precios subio, pero la inflacion exacta se confirma en la serie YoY.';
        $notes[] = 'Para ritmo de precios, use la hoja de Inflacion IPC trimestral (variacion anual).';
    } elseif ($code === 'INFLACION_IPC_TRIM' || $code === 'INFLACION_IPC') {
        $notes[] = 'Inflacion (YoY): compara precios contra el mismo periodo del ano anterior.';
        $notes[] = 'No confundir con IPC indice: inflacion es ritmo de cambio, IPC indice es nivel acumulado.';
        $notes[] = 'Formula base: Inflacion % = ((IPC_t - IPC_t-1) / IPC_t-1) * 100.';
    } elseif ($code === 'TASA_BANREP') {
        $notes[] = 'Serie construida con DataSerie oficial BanRep; sigue la secuencia de decisiones observables de politica monetaria.';
        $notes[] = 'Lectura de periodo: cada punto representa la tasa vigente en el periodo de decision; si no hay cambio, no aparece un nuevo escalon.';
        $notes[] = 'Interpretacion: aumento de tasa suele encarecer credito y desacelerar demanda inmobiliaria; recorte tiende a mejorar colocacion y absorcion.';
    } elseif ($code === 'REMESAS_RECIBIDAS_COL') {
        $notes[] = 'Serie anual Banco Mundial: remesas recibidas como porcentaje del PIB (no monto en COP).';
        $notes[] = 'Lectura ejecutiva: crecimiento sostenido sugiere mayor liquidez de hogares; caida sostenida sugiere menor soporte externo de demanda.';
        $notes[] = 'Uso recomendado: cruzar con accesibilidad, tiempos de venta y vacancia para ajustar metas por segmento.';
    } elseif ($code === 'REMESAS_VALOR_USD_COL') {
        $notes[] = 'Serie anual Banco Mundial: remesas recibidas en valor absoluto (USD corrientes).';
        $notes[] = 'Este indicador mide tamano de flujo, no proporcion sobre PIB; conviene leerlo junto con Remesas % PIB.';
        $notes[] = 'Uso recomendado: contrastar el monto nacional con comparativo por ciudad (Cartagena y benchmark) para aterrizar decisiones locales.';
    } elseif ($code === 'IED_NETA_COL') {
        $notes[] = 'Serie anual Banco Mundial: inversion extranjera directa neta como porcentaje del PIB.';
        $notes[] = 'Lectura ejecutiva: IED al alza suele acompanar mayor confianza de inversion y dinamica de negocio; IED a la baja anticipa entorno mas cauteloso.';
        $notes[] = 'Uso recomendado: combinar con riesgo pais y PIB para validar fase de ciclo antes de decisiones de expansion/captacion.';
    } elseif ($code === 'ACCESIBILIDAD_VIVIENDA') {
        $notes[] = 'Mide capacidad de compra: relacion entre ingreso de hogar y costo/precio de vivienda (o cuota hipotecaria representativa).';
        $notes[] = 'Formula interna aplicada: Indice = 100 x (FactorIngreso acumulado / FactorPrecio acumulado) / Costo financiero relativo.';
        $notes[] = 'FactorPrecio se actualiza con IPVN trimestral, FactorIngreso con PIB real anual (trimestralizado), y el costo financiero con tasa BanRep relativa a la base.';
        $notes[] = 'Por que si es clave incluirlo: conecta demanda real solvable con precios de mercado y costo financiero en una sola lectura.';
        $notes[] = 'Como usarlo en practica: ajustar bandas de precio objetivo, filtros de captacion y metas de absorcion por segmento.';
        $notes[] = 'Subindicadores clave recomendados para amplitud de lectura: desigualdad de ingresos, deficit habitacional, satisfaccion con la vivienda y ventas de viviendas.';
        $notes[] = 'Lectura ejecutiva: mayor indice implica mejor acceso relativo; menor indice implica mayor esfuerzo financiero para comprar.';
        $notes[] = 'Uso operativo: definir bandas de precio, priorizar segmentos objetivo y anticipar velocidad de absorcion comercial.';
    } elseif ($code === 'DESIGUALDAD_INGRESOS_CART') {
        $notes[] = 'Que significa: sintetiza concentracion del ingreso (0 = igualdad perfecta; 100 = concentracion extrema).';
        $notes[] = 'Que mide: desigualdad distributiva de ingresos entre hogares; no mide crecimiento del PIB ni inflacion.';
        $notes[] = 'Por que importa: condiciona profundidad de demanda solvente y sensibilidad de cierre por segmento.';
        $notes[] = 'Lectura social-economica: mayor desigualdad reduce el peso relativo de hogares con capacidad de compra formal.';
        $notes[] = 'Marco principal: nacional (Gini), con extension territorial por ciudades cuando exista data comparable.';
        $notes[] = 'Ventanas recomendadas: 20 anos para ciclo estructural y cortes de 15/10 anos para lectura tactica.';
        $notes[] = 'Uso comercial: segmentar oferta por estrato/ingreso y calibrar ticket promedio por zona.';
        $notes[] = 'Comparativo recomendado: Nacional vs Cartagena, Barranquilla, Monteria, Santa Marta, Bogota, Medellin y Bolivar total.';
    } elseif ($code === 'DEFICIT_HABITACIONAL_CART') {
        $notes[] = 'Deficit habitacional = porcentaje de hogares con carencias cuantitativas/cualitativas de vivienda.';
        $notes[] = 'Marco principal: nacional (ECV DANE, Cuadro 10), con benchmark territorial en estructura anual 1-2-3.';
        $notes[] = 'Comparativo territorial: Cartagena/Barranquilla/Monteria/Santa Marta/Medellin se aproximan por cabeceras departamentales oficiales ECV.';
        $notes[] = 'Interpretacion: no todo deficit se traduce en compra inmediata; validar con ingreso, credito y formalidad.';
        $notes[] = 'Uso de negocio: priorizar segmentos con demanda insatisfecha sostenible y ajustar producto por capacidad de pago.';
    } elseif ($code === 'SATISFACCION_VIVIENDA_CART') {
        $notes[] = 'Proxy operacional: % de hogares que reportan sentirse seguros en su entorno residencial (ECV DANE, Cuadro 34).';
        $notes[] = 'Marco principal: Nacional, con benchmark territorial anual para contraste por ciudades.';
        $notes[] = 'Nota metodologica: no reemplaza una pregunta directa de satisfaccion de vivienda; se usa como aproximacion publica comparable por territorio.';
        $notes[] = 'Cuando cae, suele aumentar intencion de cambio de vivienda o zona; cuando sube, mejora permanencia.';
        $notes[] = 'Aplicacion: cruzar con tiempos de colocacion y tasa de vacancia para acciones comerciales por microzona.';
    } elseif ($code === 'VENTAS_VIVIENDAS_CART') {
        $notes[] = 'Proxy operacional: numero anual de desembolsos hipotecarios (FIVI municipal DANE), usado como aproximacion de traccion de ventas financiadas.';
        $notes[] = 'Marco principal: Nacional, con benchmark territorial anual para lectura ejecutiva relativa.';
        $notes[] = 'Nota metodologica: no mide el 100% de escrituras/ventas (especialmente compras sin credito); leer como proxy de absorcion financiada.';
        $notes[] = 'Interpretacion correcta: analizar junto a IPVN y accesibilidad para distinguir ciclo de demanda vs efecto precio.';
        $notes[] = 'Uso ejecutivo: semaforizar ritmo del proxy para definir inventario, metas y estrategia de captacion.';
    } elseif ($code === 'CREDITOS_HIPOTECARIOS') {
        $notes[] = 'Indicador maestro: centraliza en una ficha unica desembolsos, cartera, crecimiento, morosidad y tasas hipotecarias.';
        $notes[] = 'Base principal: serie trimestral oficial FIVI municipal (desembolsos vivienda) + comparativo territorial anual.';
        $notes[] = 'Lectura recomendada: usar semaforo conjunto (desembolsos, cartera, mora, tasa) para decidir ajuste comercial y riesgo.';
        $notes[] = 'Comparativo territorial: Cartagena vs Barranquilla, Monteria, Bogota, Medellin y Nacional (cuando exista corte disponible).';
    } elseif ($code === 'CARTERA_CREDITO_HIPOTECARIO') {
        $notes[] = 'Cartera hipotecaria: stock de credito vigente (no flujo nuevo de desembolsos).';
        $notes[] = 'Formula de crecimiento anual recomendada: ((cartera_t / cartera_t-12) - 1) x 100.';
        $notes[] = 'Ejemplo practico: si pasa de 10 a 11 billones, crecimiento anual aproximado de 10%.';
    } elseif ($code === 'CRECIMIENTO_CARTERA_HIPOTECARIA') {
        $notes[] = 'Indicador de ritmo: mide aceleracion/desaceleracion del credito de vivienda.';
        $notes[] = 'Ejemplo practico: crecer 12% a/a con morosidad estable suele permitir metas comerciales mas ambiciosas.';
    } elseif ($code === 'MOROSIDAD_HIPOTECARIA') {
        $notes[] = 'Formula base: morosidad (%) = cartera vencida / cartera total hipotecaria x 100.';
        $notes[] = 'Ejemplo practico: subir de 4,2% a 5,0% implica +0,8 pp y mayor foco en riesgo y cobranza.';
    } elseif ($code === 'INCREMENTO_MOROSIDAD_HIPOTECARIA') {
        $notes[] = 'Mide delta en puntos porcentuales entre periodos consecutivos.';
        $notes[] = 'Ejemplo practico: 4,5% a 5,1% equivale a incremento de +0,6 pp.';
    } elseif ($code === 'TASA_INTERES_HIPOTECARIA') {
        $notes[] = 'Costo financiero de compra de vivienda: variable clave de accesibilidad de cuota.';
        $notes[] = 'Ejemplo practico: una tasa que baja de 15% a 13% reduce cuota y amplia base de demanda solvente.';
    } elseif ($code === 'REDUCCION_TASAS_HIPOTECARIAS') {
        $notes[] = 'Indicador en pp: recorte de tasa entre periodos (si no hay recorte, puede ser 0 o negativo).';
        $notes[] = 'Ejemplo practico: pasar de 14,0% a 12,8% representa reduccion de 1,2 pp.';
    } elseif ($code === 'MEDIDAS_GUB_VIVIENDA') {
        $notes[] = 'Indice interno recomendado 0-100: pondera vigencia e intensidad de subsidios, garantias y alivios.';
        $notes[] = 'Ejemplo practico: activar subsidio a cuota inicial puede subir el indice y mejorar conversion en VIS.';
    } elseif ($code === 'PIB_CONS_INMO') {
        $notes[] = 'PIB sectorial YoY: variacion del sector frente al mismo trimestre del ano previo.';
    } elseif ($code === 'PIB_TOTAL_REAL') {
        $notes[] = 'PIB total real: marco macro para contextualizar demanda agregada y ciclo inmobiliario.';
    } elseif ($code === 'IPVN') {
        $notes[] = 'IPVN trimestral: cada barra representa la variacion del precio de vivienda nueva frente al trimestre inmediatamente anterior.';
        $notes[] = 'Lectura ejecutiva: crecimiento sostenido sugiere presion alcista en precios de lanzamiento; caidas o desaceleraciones pueden anticipar ajustes comerciales.';
        $notes[] = 'Fuente oficial: anexos trimestrales DANE IPVN (serie total y destinos).';
    } elseif ($code === 'IPVU') {
        $notes[] = 'IPVU trimestral (vivienda usada): cada barra representa la variacion del indice frente al trimestre inmediatamente anterior.';
        $notes[] = 'La serie se calcula automaticamente desde DataSerie BanRep (indice nominal trimestral) para mantener trazabilidad oficial.';
        $notes[] = 'Uso ejecutivo: lectura puntual del mercado de vivienda usada para decisiones de precio, captacion y comercializacion.';
    } elseif ($code === 'LICENCIAS') {
        $notes[] = 'ELIC municipal: el grafico principal usa Nacional (m2 licenciados mensuales), y los cuadros siguientes profundizan Cartagena para lectura de participacion.';
        $notes[] = 'En esta fuente, el objeto de tramite se publica como nuevo vs modificacion (codigo 3 homologado por DANE a modificacion).';
        $notes[] = 'La comparacion de ciudades se hace con la misma metodologia oficial para mantener consistencia academica.';
    } elseif ($code === 'COSTO_MATERIALES') {
        $notes[] = 'Canasta ICOCED de materiales (Cartagena): promedio ponderado de acero corrugado, cemento, concreto comun, arena y grava.';
        $notes[] = 'Lectura clave: comparar contra IPVN para validar consistencia costo-precio en los ultimos 5 anos.';
        $notes[] = 'Regla ejecutiva sugerida: si IPVN crece persistentemente por debajo de costos, el margen del negocio nuevo se comprime.';
    } elseif ($code === 'COSTO_TOTAL_EDIF_CART') {
        $notes[] = 'ICOCED integral: base Nacional en el grafico principal y capas de Cartagena para lectura de brecha territorial.';
        $notes[] = 'Capas sugeridas para analisis: total Cartagena, mano de obra, materiales, cemento, acero corrugado y concreto comun.';
        $notes[] = 'Uso tecnico para avaluos: soporta consistencia entre presupuesto de reposicion, oferta comercial y ajuste de valor.';
    } elseif ($code === 'COSTO_CEMENTO_CART' || $code === 'COSTO_ACERO_CORR_CART' || $code === 'COSTO_CONCRETO_CART') {
        $notes[] = 'Serie de insumo especifico de materiales (ICOCED Anexo 7.2) para identificar presiones puntuales de costo.';
        $notes[] = 'Recomendacion: usar estas series como explicativas de desviaciones frente al agregado de costo de materiales.';
    } elseif ($code === 'COSTO_MANO_OBRA_CART') {
        $notes[] = 'Componente de mano de obra (ICOCED Anexo 7.2): captura presion salarial y productividad en costos de construccion.';
        $notes[] = 'En periodos de aumento de salario minimo, seguir esta serie junto con total Cartagena para medir traslado de costo a precio.';
    } elseif ($code === 'VACANCIA') {
        $notes[] = 'Formula de cartera: Vacancia (%) = (inmuebles desocupados / inventario arrendable activo) x 100.';
        $notes[] = 'Lectura ejecutiva: aumentos sostenidos de vacancia suelen anticipar mayor tiempo de colocacion y ajustes comerciales.';
        $notes[] = 'Comparar junto con vacancia turistica para separar ciclo tradicional de ciclo de corta estancia.';
        if ($latestValue !== null) $appendVacancyDays($notes, (float)$latestValue, $periodicity);
    } elseif ($code === 'TIEMPO_PROM_ARRIENDO') {
        $notes[] = 'Formula base: dias de arriendo = fecha_firma_contrato - fecha_publicacion_activa.';
        $notes[] = 'Recomendacion metodologica: reportar mediana y percentil 80 ademas del promedio para reducir sesgo por outliers.';
        $notes[] = 'Segmentar por tipo de inmueble, estrato, zona, rango de canon, canal de promocion y numero de toques efectivos.';
        $notes[] = 'Benchmark externo sugerido: portales inmobiliarios y gremios (CAMACOL/Fedelonjas) para contraste de velocidad comercial.';
    } elseif ($code === 'TIEMPO_PROM_VENTA') {
        $notes[] = 'Formula base: dias de venta = fecha_cierre_venta (promesa o escritura) - fecha_publicacion_activa.';
        $notes[] = 'Recomendacion metodologica: complementar promedio con mediana y percentil 80 por mes y segmento.';
        $notes[] = 'Segmentar por tipo de inmueble, estrato, zona, rango de precio, canal de promocion y embudo comercial.';
        $notes[] = 'Para comparabilidad externa, usar la misma definicion de inicio/fin del ciclo de comercializacion.';
    } elseif ($code === 'VACANCIA_TUR_CART') {
        $notes[] = 'Formula aplicada: Vacancia turistica (%) = 100 - Ocupacion comercial (%).';
        $notes[] = 'Fuente publica: Observatorio de Turismo de Cartagena (Superset), serie de ocupacion mensual.';
        $notes[] = 'Lectura ejecutiva: menor vacancia implica mayor absorcion de corta estancia; mayor vacancia implica enfriamiento relativo de demanda.';
        if ($latestValue !== null) $appendVacancyDays($notes, (float)$latestValue, $periodicity);
    } elseif ($code === 'COMP_VIV_TUR_CART') {
        $notes[] = 'Indicador proxy: se toma la serie de pernoctaciones turisticas mensuales y se normaliza a indice base 100 en el primer dato de la ventana historica.';
        $notes[] = 'Lectura base 100: valores sobre 100 indican demanda turistica por encima del nivel base; bajo 100, demanda relativa inferior al nivel base.';
        $notes[] = 'Este indice no reemplaza estados financieros de cada inmueble; sirve para contexto macro-comercial del segmento turistico.';
    }

    if (str_contains($unit, 'Indice')) {
        $notes[] = 'En series indice, comparar pendientes y niveles relativos; no leer como porcentaje directo.';
    }
    return $notes;
}

function annualHistoryWindowYearsForIndicator(string $code): int
{
    $code = strtoupper(trim($code));
    if (in_array($code, ['DESIGUALDAD_INGRESOS_CART', 'DEFICIT_HABITACIONAL_CART'], true)) return 20;
    return 10;
}

function historyWindowHintLabel(string $periodicity, string $code): string
{
    $periodicity = strtolower(trim($periodicity));
    if ($periodicity === 'trimestral') return '10 anos trimestrales';
    if ($periodicity === 'mensual') return 'ultimos 60 meses';
    $years = annualHistoryWindowYearsForIndicator($code);
    if (in_array(strtoupper(trim($code)), ['DESIGUALDAD_INGRESOS_CART', 'DEFICIT_HABITACIONAL_CART'], true)) {
        return (string)$years . ' anos (estructural; cortes tacticos 15 y 10 anos)';
    }
    return (string)$years . ' anos';
}

function selectHistoryWindow(array $rowsAsc, string $periodicity, string $code = ''): array
{
    $maxYear = (int)date('Y') + 1;
    $rowsAsc = array_values(array_filter($rowsAsc, static function (array $r) use ($periodicity, $maxYear): bool {
        if (!isset($r['valor']) || !is_numeric((string)$r['valor'])) return false;
        $y = (int)($r['periodo_anio'] ?? 0);
        if ($y < 2000 || $y > $maxYear) return false;
        if ($periodicity === 'trimestral') {
            $q = (int)($r['periodo_trimestre'] ?? 0);
            return $q >= 1 && $q <= 4;
        }
        if ($periodicity === 'mensual') {
            $m = (int)($r['periodo_mes'] ?? 0);
            return $m >= 1 && $m <= 12;
        }
        return true;
    }));
    if ($periodicity === 'trimestral') return array_slice($rowsAsc, -40);
    if ($periodicity === 'anual') return array_slice($rowsAsc, -annualHistoryWindowYearsForIndicator($code));
    if ($periodicity === 'mensual') return array_slice($rowsAsc, -60);
    return array_slice($rowsAsc, -40);
}

function classifyTrend(?float $delta, ?float $base): string
{
    if ($delta === null) return 'Sin tendencia';
    $threshold = max(0.15, abs((float)$base) * 0.08);
    if ($delta > $threshold) return 'Acelerando';
    if ($delta < -$threshold) return 'Desacelerando';
    return 'Estable';
}

function findIndicatorIdByCode(array $indicators, string $code): int
{
    $target = strtoupper(trim($code));
    foreach ($indicators as $ind) {
        $c = strtoupper(trim((string)($ind['codigo'] ?? '')));
        if ($c === $target) return (int)($ind['id'] ?? 0);
    }
    return 0;
}

function findIndicatorSourceTypeByCode(array $indicators, string $code): string
{
    $target = strtoupper(trim($code));
    foreach ($indicators as $ind) {
        $c = strtoupper(trim((string)($ind['codigo'] ?? '')));
        if ($c !== $target) continue;
        return strtolower(trim((string)($ind['fuente_tipo'] ?? 'manual')));
    }
    return '';
}

function indicatorLooksLikeAnyRemesas(array $indicator): bool
{
    $code = strtoupper(trim((string)($indicator['codigo'] ?? '')));
    if ($code !== '' && str_contains($code, 'REMESA')) return true;
    $nameNorm = normalizeKey((string)($indicator['nombre'] ?? ''));
    return str_contains($nameNorm, 'remesa');
}

function indicatorLooksLikeRemesasPercent(array $indicator): bool
{
    $code = strtoupper(trim((string)($indicator['codigo'] ?? '')));
    if ($code === 'REMESAS_RECIBIDAS_COL') return true;
    if (!indicatorLooksLikeAnyRemesas($indicator)) return false;
    $nameNorm = normalizeKey((string)($indicator['nombre'] ?? ''));
    $unitRaw = mb_strtolower(trim((string)($indicator['unidad'] ?? '')), 'UTF-8');
    $unitNorm = normalizeKey((string)($indicator['unidad'] ?? ''));
    $isAbsoluteByName = str_contains($nameNorm, 'valor absoluto');
    $isAbsoluteByUnit = str_contains($unitNorm, 'usd') || str_contains($unitNorm, 'dolar');
    if ($isAbsoluteByName || $isAbsoluteByUnit) return false;
    return str_contains($unitRaw, '%') || str_contains($unitNorm, 'pib') || str_contains($nameNorm, 'pib');
}

function indicatorLooksLikeRemesasAbsolute(array $indicator): bool
{
    $code = strtoupper(trim((string)($indicator['codigo'] ?? '')));
    if ($code === 'REMESAS_VALOR_USD_COL') return true;
    if (!indicatorLooksLikeAnyRemesas($indicator)) return false;
    $nameNorm = normalizeKey((string)($indicator['nombre'] ?? ''));
    $unitNorm = normalizeKey((string)($indicator['unidad'] ?? ''));
    if (str_contains($nameNorm, 'valor absoluto')) return true;
    if (str_contains($unitNorm, 'usd') || str_contains($unitNorm, 'dolar')) return true;
    return false;
}

function indicatorLooksLikePibNominalUsd(array $indicator): bool
{
    $code = strtoupper(trim((string)($indicator['codigo'] ?? '')));
    if ($code === 'PIB_NOMINAL_USD_COL') return true;
    $nameNorm = normalizeKey((string)($indicator['nombre'] ?? ''));
    if (!str_contains($nameNorm, 'pib')) return false;
    $unitNorm = normalizeKey((string)($indicator['unidad'] ?? ''));
    $mentionsNominal = str_contains($nameNorm, 'nominal') || str_contains($nameNorm, 'valor absoluto');
    $mentionsUsd = str_contains($nameNorm, 'usd') || str_contains($unitNorm, 'usd') || str_contains($unitNorm, 'dolar');
    return $mentionsNominal && $mentionsUsd;
}

function indicatorLooksLikeIedPercent(array $indicator): bool
{
    $code = strtoupper(trim((string)($indicator['codigo'] ?? '')));
    if ($code === 'IED_NETA_COL') return true;
    $nameNorm = normalizeKey((string)($indicator['nombre'] ?? ''));
    $unitRaw = mb_strtolower(trim((string)($indicator['unidad'] ?? '')), 'UTF-8');
    $unitNorm = normalizeKey((string)($indicator['unidad'] ?? ''));
    $looksLikeIedName = (str_contains($nameNorm, 'inversion extranjera') && str_contains($nameNorm, 'directa'))
        || str_contains($nameNorm, 'ied');
    if (!$looksLikeIedName) return false;
    return str_contains($unitRaw, '%') || str_contains($unitNorm, 'pib');
}

function findIndicatorInCatalogByCodesOrDetector(array $indicators, array $codes, callable $detector): ?array
{
    $codeMap = [];
    foreach ($codes as $c) {
        $key = strtoupper(trim((string)$c));
        if ($key !== '') $codeMap[$key] = true;
    }
    if (count($codeMap) > 0) {
        foreach ($indicators as $ind) {
            $code = strtoupper(trim((string)($ind['codigo'] ?? '')));
            if ($code !== '' && isset($codeMap[$code])) return $ind;
        }
    }
    foreach ($indicators as $ind) {
        if ($detector($ind)) return $ind;
    }
    return null;
}

function accessibilityCityBenchmarkScopes(): array
{
    return [
        'NACIONAL' => 'Nacional',
        'CARTAGENA' => 'Cartagena',
        'BARRANQUILLA' => 'Barranquilla',
        'MONTERIA' => 'Monteria',
        'SANTAMARTA' => 'Santa Marta',
        'BOGOTA' => 'Bogota',
        'MEDELLIN' => 'Medellin',
        'BOLIVAR_TOTAL' => 'Bolivar total',
    ];
}

function accessibilityPrimaryScopeCodeForIndicator(string $code): string
{
    $code = strtoupper(trim($code));
    if (in_array($code, ['DESIGUALDAD_INGRESOS_CART', 'DEFICIT_HABITACIONAL_CART', 'SATISFACCION_VIVIENDA_CART', 'VENTAS_VIVIENDAS_CART'], true)) return 'NACIONAL';
    if (isRemesasCityBenchmarkCode($code)) return 'NACIONAL';
    return 'CARTAGENA';
}

function accessibilityPrimaryScopeLabelForIndicator(string $code): string
{
    $scopeMap = cityBenchmarkScopesForIndicator($code);
    $primary = accessibilityPrimaryScopeCodeForIndicator($code);
    return (string)($scopeMap[$primary] ?? $primary);
}

function accessibilityBenchmarkWindowYearsForIndicator(string $code): int
{
    $code = strtoupper(trim($code));
    if (in_array($code, ['DESIGUALDAD_INGRESOS_CART', 'DEFICIT_HABITACIONAL_CART'], true)) return 20;
    if (isRemesasCityBenchmarkCode($code)) return 10;
    return 6;
}

function executiveCityBenchmarkScopes(): array
{
    return [
        'CARTAGENA' => 'Cartagena',
        'BARRANQUILLA' => 'Barranquilla',
        'BOGOTA' => 'Bogota',
        'MEDELLIN' => 'Medellin',
        'MONTERIA' => 'Monteria',
        'NACIONAL' => 'Nacional',
        'CALI' => 'Cali',
        'BUCARAMANGA' => 'Bucaramanga',
        'CUCUTA' => 'Cucuta',
        'PEREIRA' => 'Pereira',
        'ARMENIA' => 'Armenia',
        'MANIZALES' => 'Manizales',
        'NEIVA' => 'Neiva',
        'VILLAVICENCIO' => 'Villavicencio',
        'PASTO' => 'Pasto',
        'IBAGUE' => 'Ibague',
        'POPAYAN' => 'Popayan',
        'SANTAMARTA' => 'Santa Marta',
    ];
}

function cityBenchmarkScopesForIndicator(string $code): array
{
    $code = strtoupper(trim($code));
    if (isExecutiveCityBenchmarkCode($code)) return executiveCityBenchmarkScopes();
    return accessibilityCityBenchmarkScopes();
}

function isMarketPriceCityBenchmarkCode(string $code): bool
{
    $code = strtoupper(trim($code));
    return in_array($code, ['IPVN', 'IPVU'], true);
}

function isIcocedCityBenchmarkCode(string $code): bool
{
    $code = strtoupper(trim($code));
    return $code === 'COSTO_TOTAL_EDIF_CART';
}

function isIpcCityBenchmarkCode(string $code): bool
{
    $code = strtoupper(trim($code));
    return in_array($code, ['INFLACION_IPC_TRIM', 'IPC_INDICE_TRIM', 'INFLACION_IPC'], true);
}

function isRemesasCityBenchmarkCode(string $code): bool
{
    $code = strtoupper(trim($code));
    return in_array($code, ['REMESAS_RECIBIDAS_COL', 'REMESAS_VALOR_USD_COL'], true)
        || ($code !== '' && str_contains($code, 'REMESA'));
}

function isExecutiveCityBenchmarkCode(string $code): bool
{
    $code = strtoupper(trim($code));
    return isMarketPriceCityBenchmarkCode($code)
        || isIpcCityBenchmarkCode($code)
        || isIcocedCityBenchmarkCode($code)
        || isRemesasCityBenchmarkCode($code)
        || $code === 'CREDITOS_HIPOTECARIOS';
}

function supportsManualCityBenchmarkInputCode(string $code): bool
{
    // Algunos indicadores sincronizan benchmark por ciudades automaticamente desde DANE (sin carga manual).
    $code = strtoupper(trim($code));
    if (in_array($code, ['DESIGUALDAD_INGRESOS_CART', 'DEFICIT_HABITACIONAL_CART', 'SATISFACCION_VIVIENDA_CART', 'VENTAS_VIVIENDAS_CART'], true)) return false;
    return isAccessibilityCityBenchmarkCode($code) || isMarketPriceCityBenchmarkCode($code) || isRemesasCityBenchmarkCode($code);
}

function isAccessibilityCityBenchmarkCode(string $code): bool
{
    $code = strtoupper(trim($code));
    return in_array($code, [
        'DESIGUALDAD_INGRESOS_CART',
        'DEFICIT_HABITACIONAL_CART',
        'SATISFACCION_VIVIENDA_CART',
        'VENTAS_VIVIENDAS_CART',
    ], true);
}

function usesCityBenchmarkBlockCode(string $code): bool
{
    $code = strtoupper(trim($code));
    if (isAccessibilityCityBenchmarkCode($code)) return true;
    if (isExecutiveCityBenchmarkCode($code)) return true;
    return $code === 'CREDITOS_HIPOTECARIOS';
}

function shouldSyncAccessibilityFromBenchmark(string $code, string $sourceType): bool
{
    $code = strtoupper(trim($code));
    $sourceType = strtolower(trim($sourceType));
    if (!isAccessibilityCityBenchmarkCode($code)) return false;
    // Gini nacional usa serie automatica por API; el benchmark territorial queda solo como comparativo.
    if ($code === 'DESIGUALDAD_INGRESOS_CART' && $sourceType !== 'manual') return false;
    return true;
}

function shouldShowIndicatorInAreaIndex(int $areaId, array $indicator): bool
{
    if ($areaId !== 2) return true;
    $code = strtoupper(trim((string)($indicator['codigo'] ?? '')));

    // Capas internas del ICOCED integral: se sincronizan y se usan en el grafico unificado,
    // pero no deben saturar el menu lateral.
    if (in_array($code, [
        'COSTO_TOTAL_EDIF_CART_LOCAL',
        'COSTO_MATERIALES',
        'COSTO_CEMENTO_CART',
        'COSTO_ACERO_CORR_CART',
        'COSTO_CONCRETO_CART',
        'COSTO_MANO_OBRA_CART',
        // Subseries operativas del panel maestro de creditos hipotecarios.
        'CARTERA_CREDITO_HIPOTECARIO',
        'CRECIMIENTO_CARTERA_HIPOTECARIA',
        'MOROSIDAD_HIPOTECARIA',
        'INCREMENTO_MOROSIDAD_HIPOTECARIA',
        'TASA_INTERES_HIPOTECARIA',
        'REDUCCION_TASAS_HIPOTECARIAS',
        // Series de soporte para cuadros ejecutivos (se usan internamente).
        'REMESAS_RECIBIDAS_COL',
        'PIB_NOMINAL_USD_COL',
    ], true)) {
        return false;
    }

    // Mantener un solo item de remesas en el menu: el de valor absoluto.
    if (indicatorLooksLikeAnyRemesas($indicator) && !indicatorLooksLikeRemesasAbsolute($indicator)) {
        return false;
    }

    // PIB nominal USD opera como soporte del cuadro conjunto remesas-IED.
    if (indicatorLooksLikePibNominalUsd($indicator)) {
        return false;
    }

    return true;
}

function syncAccessibilityCityBenchmarkCartagenaSeries(mysqli $db, array $indicator): array
{
    $indicatorId = (int)($indicator['id'] ?? 0);
    $indicatorCode = strtoupper(trim((string)($indicator['codigo'] ?? '')));
    if ($indicatorId <= 0 || !isAccessibilityCityBenchmarkCode($indicatorCode)) {
        throw new RuntimeException('Indicador invalido para sincronizacion de comparativo por ciudades.');
    }
    if (!tableExists($db, 'macro_accesibilidad_ciudad_anual')) {
        throw new RuntimeException('No existe tabla local de comparativo por ciudades.');
    }

    $stCart = $db->prepare(
        "SELECT periodo_anio,scope_code,scope_nombre,valor,observaciones
         FROM macro_accesibilidad_ciudad_anual
         WHERE indicador_id=?
         ORDER BY periodo_anio ASC, id ASC"
    );
    $stCart->bind_param('i', $indicatorId);
    $stCart->execute();
    $allRows = $stCart->get_result()->fetch_all(MYSQLI_ASSOC);
    $stCart->close();

    $scopeMap = cityBenchmarkScopesForIndicator($indicatorCode);
    $primaryScopeCode = accessibilityPrimaryScopeCodeForIndicator($indicatorCode);
    $primaryScopeName = (string)($scopeMap[$primaryScopeCode] ?? $primaryScopeCode);
    $primaryRows = [];
    $scopeCounter = [];
    foreach ($allRows as $r) {
        $scopeCode = strtoupper(trim((string)($r['scope_code'] ?? '')));
        $scopeName = trim((string)($r['scope_nombre'] ?? ''));
        $scopeResolved = $scopeCode;
        if ($scopeResolved === '') {
            $scopeFromName = cityScopeCodeFromText($scopeName, $scopeMap);
            if ($scopeFromName !== null) $scopeResolved = strtoupper(trim($scopeFromName));
        }
        $scopeLabel = $scopeName !== '' ? $scopeName : ($scopeCode !== '' ? $scopeCode : 'Sin alcance');
        if (!isset($scopeCounter[$scopeLabel])) $scopeCounter[$scopeLabel] = 0;
        $scopeCounter[$scopeLabel]++;
        if ($scopeResolved === $primaryScopeCode) {
            $primaryRows[] = $r;
        }
    }
    $availableScopesText = '';
    if (count($scopeCounter) > 0) {
        $parts = [];
        foreach ($scopeCounter as $lbl => $cnt) {
            $parts[] = $lbl . ' (' . (string)$cnt . ')';
        }
        $availableScopesText = implode(', ', array_slice($parts, 0, 8));
    }
    if (count($primaryRows) === 0) {
        return [
            'source_url_direct' => trim((string)($indicator['fuente_url'] ?? '')),
            'inserted' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'latest_label' => 'N/D',
            'latest_order' => 0,
            'has_new_period' => false,
            'has_cartagena_rows' => false,
            'has_primary_scope_rows' => false,
            'primary_scope_code' => $primaryScopeCode,
            'primary_scope_name' => $primaryScopeName,
            'available_scopes_text' => $availableScopesText,
        ];
    }

    $existingRows = [];
    $existingMaxOrder = 0;
    $stExisting = $db->prepare(
        'SELECT periodo_anio,periodo_orden,valor
         FROM macro_indicadores_valores
         WHERE indicador_id=? AND periodo_mes=0 AND periodo_trimestre=0'
    );
    $stExisting->bind_param('i', $indicatorId);
    $stExisting->execute();
    $existingRows = $stExisting->get_result()->fetch_all(MYSQLI_ASSOC);
    $stExisting->close();
    $existingMap = [];
    foreach ($existingRows as $er) {
        $yy = (int)($er['periodo_anio'] ?? 0);
        $vv = parseFloatLoose((string)($er['valor'] ?? ''));
        if ($yy < 2000 || $yy > 2100 || $vv === null || !is_finite($vv)) continue;
        $existingMap[$yy] = (float)$vv;
        $existingMaxOrder = max($existingMaxOrder, (int)($er['periodo_orden'] ?? 0));
    }

    $inserted = 0;
    $updated = 0;
    $unchanged = 0;
    $latestOrder = 0;
    $latestLabel = 'N/D';
    $sourceUrl = trim((string)($indicator['fuente_url'] ?? ''));
    foreach ($primaryRows as $row) {
        $year = (int)($row['periodo_anio'] ?? 0);
        $value = parseFloatLoose((string)($row['valor'] ?? ''));
        if ($year < 2000 || $year > 2100 || $value === null || !is_finite($value)) continue;

        $latestOrder = max($latestOrder, $year);
        $latestLabel = (string)$year;

        $hasPrev = array_key_exists($year, $existingMap);
        if ($hasPrev && abs((float)$existingMap[$year] - (float)$value) < 0.000001) {
            $unchanged++;
            continue;
        }
        $obs = trim((string)($row['observaciones'] ?? ''));
        if ($obs === '') {
            $obs = 'Serie anual ' . $primaryScopeName . ' derivada de comparativo por ciudades.';
        }
        upsertMacroValue(
            $db,
            $indicatorId,
            'anual',
            $year,
            null,
            null,
            (float)$value,
            sprintf('%04d-12-31', $year),
            $sourceUrl,
            'Sincronizacion desde comparativo por ciudades',
            $obs
        );
        if ($hasPrev) $updated++;
        else $inserted++;
    }

    return [
        'source_url_direct' => $sourceUrl,
        'inserted' => $inserted,
        'updated' => $updated,
        'unchanged' => $unchanged,
        'latest_label' => $latestLabel,
        'latest_order' => $latestOrder,
        'has_new_period' => $latestOrder > $existingMaxOrder,
        'has_cartagena_rows' => true,
        'has_primary_scope_rows' => true,
        'primary_scope_code' => $primaryScopeCode,
        'primary_scope_name' => $primaryScopeName,
        'available_scopes_text' => $availableScopesText,
    ];
}

function detectCsvDelimiter(string $line): string
{
    $line = (string)$line;
    $scores = [
        ';' => substr_count($line, ';'),
        ',' => substr_count($line, ','),
        "\t" => substr_count($line, "\t"),
    ];
    arsort($scores);
    $best = (string)array_key_first($scores);
    if ($best === '') return ';';
    if ((int)($scores[$best] ?? 0) <= 0) return ';';
    return $best;
}

function cityScopeCodeFromText(string $raw, array $scopeMap): ?string
{
    $raw = trim($raw);
    if ($raw === '') return null;

    $upper = strtoupper((string)(preg_replace('/[^A-Z0-9_]+/', '_', $raw) ?? $raw));
    $upper = trim($upper, '_');
    if ($upper !== '' && isset($scopeMap[$upper])) return $upper;

    $norm = normalizeKey($raw);
    if ($norm === '') return null;

    $aliases = [
        'cartagena' => 'CARTAGENA',
        'cartagena de indias' => 'CARTAGENA',
        'barranquilla' => 'BARRANQUILLA',
        'santa marta' => 'SANTAMARTA',
        'santamarta' => 'SANTAMARTA',
        'bogota' => 'BOGOTA',
        'bogota dc' => 'BOGOTA',
        'bogota d c' => 'BOGOTA',
        'bogota cundinamarca ar' => 'BOGOTA',
        'bogota cundinamarca' => 'BOGOTA',
        'medellin' => 'MEDELLIN',
        'valle de aburra am' => 'MEDELLIN',
        'valle del aburra am' => 'MEDELLIN',
        'valle de aburra' => 'MEDELLIN',
        'valle del aburra' => 'MEDELLIN',
        'bolivar' => 'BOLIVAR_TOTAL',
        'bolivar total' => 'BOLIVAR_TOTAL',
        'departamento de bolivar' => 'BOLIVAR_TOTAL',
        'nacional' => 'NACIONAL',
        'total nacional' => 'NACIONAL',
        'cali' => 'CALI',
        'bucaramanga' => 'BUCARAMANGA',
        'cucuta' => 'CUCUTA',
        'pereira' => 'PEREIRA',
        'armenia' => 'ARMENIA',
        'manizales' => 'MANIZALES',
        'neiva' => 'NEIVA',
        'villavicencio' => 'VILLAVICENCIO',
        'pasto' => 'PASTO',
        'ibague' => 'IBAGUE',
        'popayan' => 'POPAYAN',
        'monteria' => 'MONTERIA',
    ];

    foreach ($aliases as $alias => $code) {
        if (!isset($scopeMap[$code])) continue;
        if ($norm === $alias) return $code;
        if (str_starts_with($norm, $alias . ' ')) return $code;
        if (str_contains($norm, ' ' . $alias . ' ')) return $code;
    }
    return null;
}

function accessibilityScopeCodeFromText(string $raw): ?string
{
    return cityScopeCodeFromText($raw, accessibilityCityBenchmarkScopes());
}

function compareCodeForIndicator(string $code): ?string
{
    $code = strtoupper(trim($code));
    $pairs = [
        'PIB_CONS_INMO' => 'PIB_TOTAL_REAL',
        'PIB_TOTAL_REAL' => 'PIB_CONS_INMO',
        'PIB_NOMINAL_USD_COL' => 'REMESAS_VALOR_USD_COL',
        'TASA_BANREP' => 'CREDITOS_HIPOTECARIOS',
        'REMESAS_RECIBIDAS_COL' => 'PIB_NOMINAL_USD_COL',
        'REMESAS_VALOR_USD_COL' => 'PIB_NOMINAL_USD_COL',
        'IED_NETA_COL' => 'PIB_TOTAL_REAL',
        'IPVN' => 'COSTO_TOTAL_EDIF_CART',
        'COSTO_TOTAL_EDIF_CART' => 'IPVN',
        'ACCESIBILIDAD_VIVIENDA' => 'IPVN',
        'DESIGUALDAD_INGRESOS_CART' => 'ACCESIBILIDAD_VIVIENDA',
        'DEFICIT_HABITACIONAL_CART' => 'ACCESIBILIDAD_VIVIENDA',
        'SATISFACCION_VIVIENDA_CART' => 'ACCESIBILIDAD_VIVIENDA',
        'VENTAS_VIVIENDAS_CART' => 'ACCESIBILIDAD_VIVIENDA',
        'CREDITOS_HIPOTECARIOS' => 'TASA_BANREP',
        'CARTERA_CREDITO_HIPOTECARIO' => 'CRECIMIENTO_CARTERA_HIPOTECARIA',
        'CRECIMIENTO_CARTERA_HIPOTECARIA' => 'CARTERA_CREDITO_HIPOTECARIO',
        'MOROSIDAD_HIPOTECARIA' => 'INCREMENTO_MOROSIDAD_HIPOTECARIA',
        'INCREMENTO_MOROSIDAD_HIPOTECARIA' => 'MOROSIDAD_HIPOTECARIA',
        'TASA_INTERES_HIPOTECARIA' => 'REDUCCION_TASAS_HIPOTECARIAS',
        'REDUCCION_TASAS_HIPOTECARIAS' => 'TASA_INTERES_HIPOTECARIA',
        'MEDIDAS_GUB_VIVIENDA' => 'CREDITOS_HIPOTECARIOS',
        'VACANCIA' => 'VACANCIA_TUR_CART',
        'TIEMPO_PROM_ARRIENDO' => 'TIEMPO_PROM_VENTA',
        'TIEMPO_PROM_VENTA' => 'TIEMPO_PROM_ARRIENDO',
        'VACANCIA_TUR_CART' => 'VACANCIA',
        'COMP_VIV_TUR_CART' => 'VACANCIA_TUR_CART',
    ];
    return $pairs[$code] ?? null;
}

function findMacroIndicatorByAreaAndCode(mysqli $db, int $areaId, string $code): ?array
{
    $code = strtoupper(trim($code));
    if ($areaId <= 0 || $code === '') return null;
    $st = $db->prepare(
        "SELECT *
         FROM macro_indicadores
         WHERE area_id=? AND UPPER(codigo)=?
         LIMIT 1"
    );
    if (!$st) return null;
    $st->bind_param('is', $areaId, $code);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    return is_array($row) ? $row : null;
}

function indicatorValueMapByOrder(mysqli $db, int $indicatorId, int $limit = 240): array
{
    if ($indicatorId <= 0) return [];
    $limit = max(24, min(600, $limit));
    $st = $db->prepare(
        "SELECT periodo_orden, valor
         FROM macro_indicadores_valores
         WHERE indicador_id=?
         ORDER BY periodo_orden DESC, id DESC
         LIMIT " . $limit
    );
    if (!$st) return [];
    $st->bind_param('i', $indicatorId);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $map = [];
    foreach ($rows as $r) {
        $order = (int)($r['periodo_orden'] ?? 0);
        $value = parseFloatLoose((string)($r['valor'] ?? ''));
        if ($order <= 0 || $value === null || !is_finite($value)) continue;
        if (!isset($map[$order])) $map[$order] = (float)$value;
    }
    return $map;
}

function indicatorAnnualCloseMap(mysqli $db, int $indicatorId, int $startYear, int $endYear): array
{
    if ($indicatorId <= 0) return [];
    $startYear = max(2000, (int)$startYear);
    $endYear = max($startYear, (int)$endYear);

    $st = $db->prepare(
        "SELECT periodo_anio,periodo_mes,periodo_orden,valor,id
         FROM macro_indicadores_valores
         WHERE indicador_id=? AND periodo_anio BETWEEN ? AND ?
         ORDER BY periodo_anio ASC, periodo_orden DESC, id DESC"
    );
    if (!$st) return [];
    $st->bind_param('iii', $indicatorId, $startYear, $endYear);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $out = [];
    foreach ($rows as $r) {
        $year = (int)($r['periodo_anio'] ?? 0);
        if ($year < $startYear || $year > $endYear) continue;
        if (isset($out[$year])) continue;
        $value = parseFloatLoose((string)($r['valor'] ?? ''));
        if ($value === null || !is_finite($value)) continue;
        $month = (int)($r['periodo_mes'] ?? 0);
        $out[$year] = [
            'month' => max(1, min(12, $month > 0 ? $month : 12)),
            'value' => (float)$value,
        ];
    }
    ksort($out);
    return $out;
}

function latestValueRowsByIndicatorIds(mysqli $db, array $indicatorIds): array
{
    $ids = [];
    foreach ($indicatorIds as $id) {
        $v = (int)$id;
        if ($v > 0) $ids[$v] = true;
    }
    $ids = array_keys($ids);
    if (count($ids) === 0) return [];

    $idList = implode(',', array_map(static fn(int $v): string => (string)$v, $ids));
    $sql = "
        SELECT v.*
        FROM macro_indicadores_valores v
        INNER JOIN (
            SELECT indicador_id, MAX(periodo_orden) AS max_orden
            FROM macro_indicadores_valores
            WHERE indicador_id IN ($idList)
            GROUP BY indicador_id
        ) mo ON mo.indicador_id = v.indicador_id AND mo.max_orden = v.periodo_orden
        INNER JOIN (
            SELECT indicador_id, periodo_orden, MAX(id) AS max_id
            FROM macro_indicadores_valores
            WHERE indicador_id IN ($idList)
            GROUP BY indicador_id, periodo_orden
        ) mi ON mi.indicador_id = v.indicador_id AND mi.periodo_orden = v.periodo_orden AND mi.max_id = v.id
    ";
    $rs = $db->query($sql);
    if (!$rs) return [];

    $out = [];
    while ($row = $rs->fetch_assoc()) {
        $iid = (int)($row['indicador_id'] ?? 0);
        if ($iid > 0) $out[$iid] = $row;
    }
    $rs->free();
    return $out;
}

function semaforoByThreshold(?float $value, float $greenLimit, float $yellowLimit, bool $higherIsBetter = true): array
{
    if ($value === null || !is_finite($value)) {
        return ['tone' => 'secondary', 'label' => 'Sin dato', 'score' => null];
    }
    if ($higherIsBetter) {
        if ($value >= $greenLimit) return ['tone' => 'success', 'label' => 'Saludable', 'score' => 2];
        if ($value >= $yellowLimit) return ['tone' => 'warning', 'label' => 'Vigilancia', 'score' => 1];
        return ['tone' => 'danger', 'label' => 'Alerta', 'score' => 0];
    }
    if ($value <= $greenLimit) return ['tone' => 'success', 'label' => 'Saludable', 'score' => 2];
    if ($value <= $yellowLimit) return ['tone' => 'warning', 'label' => 'Vigilancia', 'score' => 1];
    return ['tone' => 'danger', 'label' => 'Alerta', 'score' => 0];
}

function buildIndicatorMiniSeriesByCode(
    mysqli $db,
    int $areaId,
    string $code,
    int $limit = 180,
    int $window = 72
): array {
    $indicator = findMacroIndicatorByAreaAndCode($db, $areaId, $code);
    if (!is_array($indicator)) {
        return [
            'indicator' => null,
            'labels' => [],
            'values' => [],
            'points' => [],
            'y_min' => null,
            'y_max' => null,
            'latest_value' => null,
            'latest_label' => 'N/D',
            'yoy_pct' => null,
            'periodicity' => 'mensual',
            'unit' => '',
        ];
    }

    $indicatorId = (int)($indicator['id'] ?? 0);
    $periodicity = (string)($indicator['periodicidad'] ?? 'mensual');
    $unit = (string)($indicator['unidad'] ?? '');
    if ($indicatorId <= 0) {
        return [
            'indicator' => $indicator,
            'labels' => [],
            'values' => [],
            'points' => [],
            'y_min' => null,
            'y_max' => null,
            'latest_value' => null,
            'latest_label' => 'N/D',
            'yoy_pct' => null,
            'periodicity' => $periodicity,
            'unit' => $unit,
        ];
    }

    $limit = max(24, min(420, (int)$limit));
    $window = max(12, min(160, (int)$window));
    $st = $db->prepare(
        'SELECT periodo_anio,periodo_mes,periodo_trimestre,periodo_orden,valor
         FROM macro_indicadores_valores
         WHERE indicador_id=?
         ORDER BY periodo_orden DESC,id DESC
         LIMIT ' . $limit
    );
    if (!$st) {
        return [
            'indicator' => $indicator,
            'labels' => [],
            'values' => [],
            'points' => [],
            'y_min' => null,
            'y_max' => null,
            'latest_value' => null,
            'latest_label' => 'N/D',
            'yoy_pct' => null,
            'periodicity' => $periodicity,
            'unit' => $unit,
        ];
    }
    $st->bind_param('i', $indicatorId);
    $st->execute();
    $rowsDesc = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $rowsAsc = array_reverse($rowsDesc);
    $points = [];
    $valueMap = [];
    foreach ($rowsAsc as $r) {
        $year = (int)($r['periodo_anio'] ?? 0);
        $month = (int)($r['periodo_mes'] ?? 0);
        $quarter = (int)($r['periodo_trimestre'] ?? 0);
        $value = parseFloatLoose((string)($r['valor'] ?? ''));
        if ($year <= 0 || $value === null || !is_finite($value)) continue;
        $label = periodLabel($year, $month > 0 ? $month : null, $quarter > 0 ? $quarter : null, $periodicity);
        $points[] = [
            'y' => $year,
            'm' => $month,
            'q' => $quarter,
            'v' => (float)$value,
            'l' => (string)$label,
        ];
        $mapKey = $year . '|' . ($month > 0 ? $month : 0) . '|' . ($quarter > 0 ? $quarter : 0);
        $valueMap[$mapKey] = (float)$value;
    }

    if (count($points) > $window) {
        $points = array_slice($points, -$window);
    }

    $labels = [];
    $values = [];
    foreach ($points as $p) {
        $labels[] = (string)$p['l'];
        $values[] = (float)$p['v'];
    }
    [$yMin, $yMax] = computeChartBounds($values, str_contains($unit, '%'), null, null);

    $latestValue = null;
    $latestLabel = 'N/D';
    $yoyPct = null;
    if (count($points) > 0) {
        $last = $points[count($points) - 1];
        $latestValue = (float)$last['v'];
        $latestLabel = (string)$last['l'];
        $targetKey = null;
        if ($periodicity === 'mensual' && (int)$last['m'] >= 1 && (int)$last['m'] <= 12) {
            $targetKey = ((int)$last['y'] - 1) . '|' . (int)$last['m'] . '|0';
        } elseif ($periodicity === 'trimestral' && (int)$last['q'] >= 1 && (int)$last['q'] <= 4) {
            $targetKey = ((int)$last['y'] - 1) . '|0|' . (int)$last['q'];
        } elseif ($periodicity === 'anual') {
            $targetKey = ((int)$last['y'] - 1) . '|0|0';
        }
        if ($targetKey !== null && isset($valueMap[$targetKey])) {
            $base = (float)$valueMap[$targetKey];
            if (is_finite($base) && abs($base) > 0.000001) {
                $yoyPct = (($latestValue / $base) - 1.0) * 100.0;
            }
        }
    }

    return [
        'indicator' => $indicator,
        'labels' => $labels,
        'values' => $values,
        'points' => $points,
        'y_min' => $yMin,
        'y_max' => $yMax,
        'latest_value' => $latestValue,
        'latest_label' => $latestLabel,
        'yoy_pct' => $yoyPct,
        'periodicity' => $periodicity,
        'unit' => $unit,
    ];
}

function percentileLinear(array $sorted, float $percent): ?float
{
    $n = count($sorted);
    if ($n === 0) return null;
    if ($n === 1) return (float)$sorted[0];
    $p = max(0.0, min(1.0, $percent));
    $pos = ($n - 1) * $p;
    $lo = (int)floor($pos);
    $hi = (int)ceil($pos);
    if ($lo === $hi) return (float)$sorted[$lo];
    $w = $pos - $lo;
    return ((float)$sorted[$lo] * (1.0 - $w)) + ((float)$sorted[$hi] * $w);
}

function medianValue(array $values): ?float
{
    $n = count($values);
    if ($n === 0) return null;
    sort($values);
    $mid = intdiv($n, 2);
    if (($n % 2) === 1) return (float)$values[$mid];
    return (((float)$values[$mid - 1]) + ((float)$values[$mid])) / 2.0;
}

function robustOutlierBounds(array $values): array
{
    if (count($values) < 8) return [null, null];
    sort($values);
    $q1 = percentileLinear($values, 0.25);
    $q3 = percentileLinear($values, 0.75);
    $med = percentileLinear($values, 0.5);
    if ($q1 === null || $q3 === null || $med === null) return [null, null];

    $iqr = $q3 - $q1;
    $lowIqr = $q1 - (3.0 * max(0.0001, $iqr));
    $highIqr = $q3 + (3.0 * max(0.0001, $iqr));

    $absDev = [];
    foreach ($values as $v) $absDev[] = abs((float)$v - (float)$med);
    $mad = medianValue($absDev);
    if ($mad === null) return [$lowIqr, $highIqr];
    $madBand = max(1.0, 8.0 * $mad);
    $lowMad = $med - $madBand;
    $highMad = $med + $madBand;

    $low = max($lowIqr, $lowMad);
    $high = min($highIqr, $highMad);
    if ($low >= $high) return [$lowIqr, $highIqr];
    return [$low, $high];
}

function indicatorVisualBounds(string $code, string $unit): array
{
    $code = strtoupper(trim($code));
    if ($code === 'PIB_CONS_INMO') return [-15.0, 20.0];
    if ($code === 'PIB_TOTAL_REAL') return [-12.0, 14.0];
    if ($code === 'INFLACION_IPC') return [0.0, 18.0];
    if ($code === 'INFLACION_IPC_TRIM') return [0.0, 20.0];
    if ($code === 'IPC_INDICE_TRIM') return [0.0, 260.0];
    if ($code === 'TASA_BANREP') return [0.0, 16.0];
    if ($code === 'REMESAS_RECIBIDAS_COL') return [0.0, 12.0];
    if ($code === 'REMESAS_VALOR_USD_COL') return [0.0, null];
    if ($code === 'IED_NETA_COL') return [-8.0, 12.0];
    if ($code === 'ACCESIBILIDAD_VIVIENDA') return [40.0, 180.0];
    if ($code === 'DESIGUALDAD_INGRESOS_CART') return [25.0, 65.0];
    if ($code === 'DEFICIT_HABITACIONAL_CART') return [0.0, 40.0];
    if ($code === 'SATISFACCION_VIVIENDA_CART') return [0.0, 100.0];
    if ($code === 'VENTAS_VIVIENDAS_CART') return [0.0, null];
    if ($code === 'CREDITOS_HIPOTECARIOS') return [0.0, null];
    if ($code === 'CARTERA_CREDITO_HIPOTECARIO') return [0.0, null];
    if ($code === 'CRECIMIENTO_CARTERA_HIPOTECARIA') return [-40.0, 60.0];
    if ($code === 'MOROSIDAD_HIPOTECARIA') return [0.0, 25.0];
    if ($code === 'INCREMENTO_MOROSIDAD_HIPOTECARIA') return [-5.0, 5.0];
    if ($code === 'TASA_INTERES_HIPOTECARIA') return [0.0, 25.0];
    if ($code === 'REDUCCION_TASAS_HIPOTECARIAS') return [-5.0, 10.0];
    if ($code === 'MEDIDAS_GUB_VIVIENDA') return [0.0, 100.0];
    if ($code === 'IPVN') return [-6.0, 10.0];
    if ($code === 'IPVU') return [-6.0, 10.0];
    if (in_array($code, ['COSTO_MATERIALES', 'COSTO_TOTAL_EDIF_CART', 'COSTO_TOTAL_EDIF_CART_LOCAL', 'COSTO_CEMENTO_CART', 'COSTO_ACERO_CORR_CART', 'COSTO_CONCRETO_CART', 'COSTO_MANO_OBRA_CART'], true)) return [-15.0, 30.0];
    if ($code === 'VACANCIA') return [0.0, 50.0];
    if ($code === 'TIEMPO_PROM_ARRIENDO') return [0.0, 180.0];
    if ($code === 'TIEMPO_PROM_VENTA') return [0.0, 540.0];
    if ($code === 'VACANCIA_TUR_CART') return [0.0, 90.0];
    // Serie de demanda turistica: no fijar tope alto duro para evitar "aplastar" picos estacionales.
    if ($code === 'COMP_VIV_TUR_CART') return [0.0, null];
    if (str_contains($unit, '%')) return [-40.0, 40.0];
    return [null, null];
}

if (defined('MACRO_CONTEXT_LIB_ONLY') && MACRO_CONTEXT_LIB_ONLY === true) {
    return;
}

$forceSchemaBootstrap = (qv('bootstrap_schema') === '1');
$missingCoreSchema = !tableExists($mysqli, 'macro_indicadores') || !tableExists($mysqli, 'macro_indicadores_valores');
if ($forceSchemaBootstrap || $missingCoreSchema) {
    ensureMacroTables($mysqli);
}
ensureMacroIdColumns($mysqli);

$areas = fetchAreasCatalog($mysqli);
if (count($areas) === 0) {
    throw new RuntimeException('No se encontraron areas disponibles. Verifica tabla wp_jet_cct_areas_presupuesto o areas.');
}
$areasById = [];
foreach ($areas as $a) { $areasById[(int)$a['id']] = (string)$a['nombre']; }

$economicaAreaId = 0;
foreach ($areas as $a) {
    $name = (string)($a['nombre'] ?? '');
    if (isEconomicAreaName($name)) {
        $economicaAreaId = (int)($a['id'] ?? 0);
        break;
    }
}

if (qv('unlock_area') === '1') unset($_SESSION['locked_area_id']);
$requestedAreaId = (int)(pv('area_id') !== '' ? pv('area_id') : (qv('area_id') !== '' ? qv('area_id') : 0));
$lockAreaRequested = qv('lock_area') === '1' || pv('lock_area') === '1';
if ($lockAreaRequested && $requestedAreaId > 0 && isset($areasById[$requestedAreaId])) {
    $_SESSION['locked_area_id'] = $requestedAreaId;
}
$lockedAreaId = (int)($_SESSION['locked_area_id'] ?? 0);
$isAreaLocked = $lockedAreaId > 0 && isset($areasById[$lockedAreaId]);
$allowParallelSheet = qv('paralelo') === '1';

$defaultAreaId = 0;
if ($isAreaLocked) $defaultAreaId = $lockedAreaId;
elseif ($economicaAreaId > 0) $defaultAreaId = $economicaAreaId;
elseif (count($areas) > 0) $defaultAreaId = (int)$areas[0]['id'];

$areaId = $requestedAreaId > 0 ? $requestedAreaId : $defaultAreaId;
if ($isAreaLocked) $areaId = $lockedAreaId;
if ($areaId <= 0 || !isset($areasById[$areaId])) {
    http_response_code(400);
    exit('No hay area valida para cargar el contexto macroeconomico.');
}
// Modo seguro por defecto en area economica para evitar 503 en cargas GET pesadas.
// El usuario puede forzar safe=0 cuando necesite analitica completa.
$isMacroAreaContext = isEconomicAreaName((string)$areasById[$areaId]);
if (!$macroSafeExplicitOn && !$macroSafeExplicitOff && $_SERVER['REQUEST_METHOD'] !== 'POST' && $isMacroAreaContext) {
    $macroSafeMode = true;
}
if ($macroSafeExplicitOff) {
    $macroSafeMode = false;
}
if ($isAreaLocked) {
    $areas = array_values(array_filter(
        $areas,
        static fn(array $row): bool => (int)($row['id'] ?? 0) === $lockedAreaId
    ));
}
$areaName = (string)$areasById[$areaId];

$flash = $_SESSION['macro_flash'] ?? null;
unset($_SESSION['macro_flash']);
$showTechTools = qv('modo_tecnico') === '1' || pv('modo_tecnico') === '1';
$toolsModeRaw = pv('tools_mode') !== '' ? pv('tools_mode') : qv('tools_mode');
$toolsMode = strtolower(trim((string)$toolsModeRaw));
if (!in_array($toolsMode, ['directivo', 'completo'], true)) $toolsMode = 'completo';
$isToolsDirectivo = $toolsMode === 'directivo';
$creditosTabRaw = pv('creditos_tab') !== '' ? pv('creditos_tab') : qv('creditos_tab');
$creditosTab = strtolower(trim((string)$creditosTabRaw));
if (!in_array($creditosTab, ['resumen', 'detalle'], true)) $creditosTab = 'resumen';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = pv('action');
    $focusIndicatorAfter = (int)(pv('focus_indicator_id') !== '' ? pv('focus_indicator_id') : pv('indicator_id'));
    if ($action === 'refresh_all' && $macroSafeMode && $isMacroAreaContext) {
        $_SESSION['macro_flash'] = [
            'type' => 'warning',
            'text' => 'Modo seguro activo: Actualizar fuentes masivo esta deshabilitado para evitar 503. Sincroniza indicador por indicador o usa safe=0 solo cuando sea necesario.',
        ];
        $qsSafe = 'macro_contexto.php?area_id=' . urlencode((string)$areaId);
        if ($isAreaLocked) $qsSafe .= '&lock_area=1';
        if ($focusIndicatorAfter > 0) $qsSafe .= '&indicator_id=' . urlencode((string)$focusIndicatorAfter);
        if ($toolsMode === 'directivo') $qsSafe .= '&tools_mode=directivo';
        if ($showTechTools) $qsSafe .= '&modo_tecnico=1';
        if ($macroSafeMode) $qsSafe .= '&safe=1';
        if ($creditosTabRaw !== '') $qsSafe .= '&creditos_tab=' . urlencode($creditosTab);
        header('Location: ' . $qsSafe);
        exit;
    }
    $runtimeLock = null;
    if (in_array($action, ['seed_defaults', 'refresh_indicator', 'refresh_all'], true)) {
        $runtimeLock = acquireRuntimeLock('macro_sync_area_' . (string)$areaId);
        if ($runtimeLock === null) {
            $_SESSION['macro_flash'] = [
                'type' => 'warning',
                'text' => 'Ya hay una sincronizacion en curso para esta area. Espera 30-90 segundos y vuelve a intentar.',
            ];
            $qsBusy = 'macro_contexto.php?area_id=' . urlencode((string)$areaId);
            if ($isAreaLocked) $qsBusy .= '&lock_area=1';
            if ($focusIndicatorAfter > 0) $qsBusy .= '&indicator_id=' . urlencode((string)$focusIndicatorAfter);
            if ($toolsMode === 'directivo') $qsBusy .= '&tools_mode=directivo';
            if ($showTechTools) $qsBusy .= '&modo_tecnico=1';
            if ($macroSafeMode) $qsBusy .= '&safe=1';
            if ($creditosTabRaw !== '') $qsBusy .= '&creditos_tab=' . urlencode($creditosTab);
            header('Location: ' . $qsBusy);
            exit;
        }
    }
    try {
        if ($action === 'seed_defaults' && $isMacroAreaContext) {
            $n = seedAreaTwoIndicators($mysqli, $areaId);
            $flashType = 'success';
            $flashText = 'Catalogo base revisado. Nuevos creados: ' . $n . '.';

            $seedSyncFocus = pv('seed_sync_focus') === '1';
            if ($seedSyncFocus && $focusIndicatorAfter > 0) {
                $focusIndicator = fetchIndicatorById($mysqli, $focusIndicatorAfter, $areaId);
                if (is_array($focusIndicator)) {
                    $focusCode = strtoupper(trim((string)($focusIndicator['codigo'] ?? '')));
                    $focusName = (string)($focusIndicator['nombre'] ?? ('Indicador ' . (string)$focusIndicatorAfter));
                    $focusSource = strtolower(trim((string)($focusIndicator['fuente_tipo'] ?? 'manual')));
                    $allowedQuickSyncCodes = ['ICC_CONSUMIDOR', 'TASA_DESEMPLEO', 'RIESGO_PAIS'];
                    if ($focusSource === 'fred_csv' && in_array($focusCode, $allowedQuickSyncCodes, true)) {
                        try {
                            if ($focusCode === 'RIESGO_PAIS') {
                                $sync = syncCountryRiskSpreadIndicator($mysqli, $focusIndicator);
                            } else {
                                $sync = syncFredCsvIndicatorSeries($mysqli, $focusIndicator);
                            }
                            touchLatestIndicatorObserved(
                                $mysqli,
                                (int)($focusIndicator['id'] ?? 0),
                                (string)($sync['source_url_direct'] ?? ($focusIndicator['fuente_url'] ?? ''))
                            );
                            registerMacroSyncAttempt(
                                $mysqli,
                                $focusIndicator,
                                'seed_defaults',
                                (bool)($sync['has_new_period'] ?? false) ? 'ok' : 'warning',
                                'Sincronizacion inicial de indicador actual tras cargar catalogo.',
                                null,
                                resolveSyncDirectUrl($focusIndicator, $sync),
                                (string)($sync['latest_label'] ?? ''),
                                (int)($sync['inserted'] ?? 0),
                                (int)($sync['updated'] ?? 0),
                                (int)($sync['unchanged'] ?? 0)
                            );
                            $flashText .= ' Dato inicial sincronizado para ' . $focusName
                                . ' (nuevos: ' . (int)($sync['inserted'] ?? 0)
                                . ', actualizados: ' . (int)($sync['updated'] ?? 0)
                                . ', sin cambio: ' . (int)($sync['unchanged'] ?? 0) . ').';
                        } catch (Throwable $eSeed) {
                            $flashType = 'warning';
                            $flashText .= ' Catalogo listo, pero la sincronizacion inicial de ' . $focusName
                                . ' fallo: ' . $eSeed->getMessage()
                                . '. Usa el boton "Sincronizar indicador".';
                        }
                    } else {
                        $flashText .= ' Catalogo listo. Para cargar datos de este indicador usa "Sincronizar indicador".';
                    }
                }
            }

            $_SESSION['macro_flash'] = ['type' => $flashType, 'text' => $flashText];
        } elseif ($action === 'save_indicator') {
            $indicatorId = (int)pv('indicator_id');
            $codigo = strtoupper(trim((string)(preg_replace('/[^A-Z0-9_]+/', '_', pv('codigo')) ?? pv('codigo'))));
            $codigo = trim($codigo, '_');
            $nombre = pv('nombre');
            $categoria = pv('categoria');
            $periodicidad = pv('periodicidad');
            $unidad = pv('unidad');
            $fuenteNombre = pv('fuente_nombre');
            $fuenteUrl = pv('fuente_url');
            $fuenteTipo = pv('fuente_tipo');
            $jsonRowsPath = pv('json_rows_path');
            $jsonValuePath = pv('json_value_path');
            $jsonDatePath = pv('json_date_path');
            $regexValor = pv('regex_valor');
            $regexFecha = pv('regex_fecha');
            $notas = pv('notas');
            $ordenVis = (int)pv('orden_vis');
            $activo = pv('activo') === '1' ? 1 : 0;

            if ($codigo === '' || $nombre === '') throw new RuntimeException('Codigo y nombre son obligatorios.');
            if (!in_array($periodicidad, ['mensual', 'trimestral', 'anual'], true)) $periodicidad = 'mensual';
            if (!in_array($fuenteTipo, ['manual', 'json', 'regex', 'dane_pib_xlsx', 'dane_ipvn_xlsx', 'dane_elic_xlsx', 'dane_icoced_xlsx', 'dane_fivi_mun_xlsx', 'fred_csv', 'banrep_dataserie'], true)) $fuenteTipo = 'manual';
            if ($categoria === '') $categoria = 'Macroeconomia';
            if ($unidad === '') $unidad = '%';
            if ($ordenVis <= 0) $ordenVis = 100;

            if ($indicatorId > 0) {
                $st = $mysqli->prepare(
                    'UPDATE macro_indicadores
                     SET codigo=?,nombre=?,categoria=?,periodicidad=?,unidad=?,fuente_nombre=?,fuente_url=?,fuente_tipo=?,json_rows_path=?,json_value_path=?,json_date_path=?,regex_valor=?,regex_fecha=?,notas=?,orden_vis=?,activo=?
                     WHERE id=? AND area_id=?'
                );
                $st->bind_param('ssssssssssssssiiii', $codigo, $nombre, $categoria, $periodicidad, $unidad, $fuenteNombre, $fuenteUrl, $fuenteTipo, $jsonRowsPath, $jsonValuePath, $jsonDatePath, $regexValor, $regexFecha, $notas, $ordenVis, $activo, $indicatorId, $areaId);
                $st->execute();
                $st->close();
                $_SESSION['macro_flash'] = ['type' => 'success', 'text' => 'Indicador actualizado.'];
            } else {
                $st = $mysqli->prepare(
                    'INSERT INTO macro_indicadores
                     (area_id,codigo,nombre,categoria,periodicidad,unidad,fuente_nombre,fuente_url,fuente_tipo,json_rows_path,json_value_path,json_date_path,regex_valor,regex_fecha,notas,orden_vis,activo)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
                );
                $st->bind_param('issssssssssssssii', $areaId, $codigo, $nombre, $categoria, $periodicidad, $unidad, $fuenteNombre, $fuenteUrl, $fuenteTipo, $jsonRowsPath, $jsonValuePath, $jsonDatePath, $regexValor, $regexFecha, $notas, $ordenVis, $activo);
                $st->execute();
                $focusIndicatorAfter = (int)$st->insert_id;
                $st->close();
                $_SESSION['macro_flash'] = ['type' => 'success', 'text' => 'Indicador creado.'];
            }
        } elseif ($action === 'delete_indicator') {
            $indicatorId = (int)pv('indicator_id');
            if ($indicatorId <= 0) throw new RuntimeException('Indicador invalido.');
            $st = $mysqli->prepare('DELETE FROM macro_indicadores WHERE id=? AND area_id=?');
            $st->bind_param('ii', $indicatorId, $areaId);
            $st->execute();
            $st->close();
            $_SESSION['macro_flash'] = ['type' => 'success', 'text' => 'Indicador eliminado.'];
            $focusIndicatorAfter = 0;
        } elseif ($action === 'save_access_city_value') {
            $indicatorId = (int)pv('indicator_id');
            $indicator = fetchIndicatorById($mysqli, $indicatorId, $areaId);
            if ($indicator === null) throw new RuntimeException('Indicador no encontrado para esta area.');
            $indicatorCode = strtoupper(trim((string)($indicator['codigo'] ?? '')));
            if (!supportsManualCityBenchmarkInputCode($indicatorCode)) {
                throw new RuntimeException('Este indicador no usa comparativo por ciudades.');
            }
            if (!tableExists($mysqli, 'macro_accesibilidad_ciudad_anual')) {
                throw new RuntimeException('No existe tabla de comparativo anual por ciudades.');
            }
            $year = (int)pv('periodo_anio_scope');
            if ($year < 2000 || $year > 2100) throw new RuntimeException('Ano fuera de rango.');
            $scopeCodeRaw = strtoupper(trim((string)(preg_replace('/[^A-Z0-9_]+/', '_', pv('scope_code')) ?? '')));
            $scopeCode = trim($scopeCodeRaw, '_');
            $scopeMap = cityBenchmarkScopesForIndicator($indicatorCode);
            if ($scopeCode === '' || !isset($scopeMap[$scopeCode])) {
                throw new RuntimeException('Ciudad/alcance invalido.');
            }
            $value = parseFloatLoose(pv('valor_scope'));
            if ($value === null || !is_finite($value)) throw new RuntimeException('Valor invalido para comparativo.');
            $obs = trim(pv('observaciones_scope'));
            $scopeName = (string)$scopeMap[$scopeCode];
            $st = $mysqli->prepare(
                "INSERT INTO macro_accesibilidad_ciudad_anual
                 (indicador_id,periodo_anio,scope_code,scope_nombre,valor,observaciones)
                 VALUES (?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE
                   scope_nombre=VALUES(scope_nombre),
                   valor=VALUES(valor),
                   observaciones=VALUES(observaciones),
                   updated_at=CURRENT_TIMESTAMP"
            );
            $st->bind_param('iissds', $indicatorId, $year, $scopeCode, $scopeName, $value, $obs);
            $st->execute();
            $st->close();
            $syncText = '';
            $sync = [];
            if (shouldSyncAccessibilityFromBenchmark($indicatorCode, (string)($indicator['fuente_tipo'] ?? 'manual'))) {
                $sync = syncAccessibilityCityBenchmarkCartagenaSeries($mysqli, $indicator);
                $primaryScopeName = (string)($sync['primary_scope_name'] ?? 'Principal');
                $hasPrimaryScopeRows = (bool)($sync['has_primary_scope_rows'] ?? ($sync['has_cartagena_rows'] ?? false));
                $syncText = ' Serie principal (' . $primaryScopeName . '): nuevas ' . (string)$sync['inserted']
                    . ', actualizadas ' . (string)$sync['updated']
                    . ', sin cambio ' . (string)$sync['unchanged'] . '.';
                if (!$hasPrimaryScopeRows) {
                    $syncText = ' Aun no hay filas de ' . $primaryScopeName . ' en el comparativo; el historico principal no se actualizo.';
                }
            }
            $_SESSION['macro_flash'] = [
                'type' => 'success',
                'text' => 'Comparativo por ciudad guardado (' . $scopeName . ', ' . (string)$year . ').' . $syncText,
            ];
            registerMacroSyncAttempt(
                $mysqli,
                $indicator,
                'save_access_city_value',
                'ok',
                'Guardado manual de comparativo por ciudad.',
                null,
                resolveSyncDirectUrl($indicator, $sync),
                (string)($sync['latest_label'] ?? ((string)$year)),
                (int)($sync['inserted'] ?? 0),
                (int)($sync['updated'] ?? 1),
                (int)($sync['unchanged'] ?? 0)
            );
            $focusIndicatorAfter = $indicatorId;
        } elseif ($action === 'import_access_city_csv') {
            $indicatorId = (int)pv('indicator_id');
            $indicator = fetchIndicatorById($mysqli, $indicatorId, $areaId);
            if ($indicator === null) throw new RuntimeException('Indicador no encontrado para esta area.');
            $indicatorCode = strtoupper(trim((string)($indicator['codigo'] ?? '')));
            if (!supportsManualCityBenchmarkInputCode($indicatorCode)) {
                throw new RuntimeException('Este indicador no usa comparativo por ciudades.');
            }
            if (!tableExists($mysqli, 'macro_accesibilidad_ciudad_anual')) {
                throw new RuntimeException('No existe tabla de comparativo anual por ciudades.');
            }
            if (!isset($_FILES['access_city_csv']) || !is_array($_FILES['access_city_csv'])) {
                throw new RuntimeException('No se recibio archivo CSV.');
            }
            $csvFile = $_FILES['access_city_csv'];
            $csvError = (int)($csvFile['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($csvError !== UPLOAD_ERR_OK) {
                throw new RuntimeException('No se pudo subir el CSV (codigo ' . (string)$csvError . ').');
            }
            $tmpName = trim((string)($csvFile['tmp_name'] ?? ''));
            if ($tmpName === '' || !is_uploaded_file($tmpName)) {
                throw new RuntimeException('Archivo CSV temporal invalido.');
            }
            $fh = @fopen($tmpName, 'rb');
            if (!is_resource($fh)) throw new RuntimeException('No se pudo abrir el archivo CSV.');
            try {
                $headerRaw = null;
                while (($line = fgets($fh)) !== false) {
                    $line = trim((string)$line);
                    if ($line === '') continue;
                    $headerRaw = $line;
                    break;
                }
                if ($headerRaw === null) throw new RuntimeException('El CSV esta vacio.');
                $delimiter = detectCsvDelimiter($headerRaw);
                $headerCols = str_getcsv($headerRaw, $delimiter);
                if (!is_array($headerCols) || count($headerCols) < 3) {
                    throw new RuntimeException('Encabezado CSV invalido. Minimo: anio, ciudad/scope, valor.');
                }
                if (isset($headerCols[0])) {
                    $headerCols[0] = preg_replace('/^\xEF\xBB\xBF/u', '', (string)$headerCols[0]) ?? (string)$headerCols[0];
                }
                $headerMap = [];
                foreach ($headerCols as $idx => $name) {
                    $norm = normalizeKey((string)$name);
                    if ($norm === '') continue;
                    $headerMap[$norm] = (int)$idx;
                }
                $findIdx = static function (array $map, array $aliases): int {
                    foreach ($aliases as $a) {
                        $key = normalizeKey((string)$a);
                        if ($key !== '' && array_key_exists($key, $map)) return (int)$map[$key];
                    }
                    return -1;
                };
                $idxYear = $findIdx($headerMap, ['anio', 'ano', 'year', 'periodo_anio']);
                $idxScope = $findIdx($headerMap, ['scope_code', 'scope', 'ciudad', 'ciudad_alcance', 'municipio', 'alcance']);
                $idxValue = $findIdx($headerMap, ['valor', 'value', 'dato', 'indicador']);
                $idxObs = $findIdx($headerMap, ['observaciones', 'observacion', 'obs', 'nota', 'fuente', 'comentarios']);
                if ($idxYear < 0 || $idxScope < 0 || $idxValue < 0) {
                    throw new RuntimeException('Faltan columnas requeridas. Usa: anio;scope_code;valor;observaciones');
                }
                $scopeMap = cityBenchmarkScopesForIndicator($indicatorCode);

                $rowsParsed = [];
                $lineNum = 1;
                $errors = [];
                while (($cols = fgetcsv($fh, 0, $delimiter)) !== false) {
                    $lineNum++;
                    if (!is_array($cols)) continue;
                    $rawYear = trim((string)($cols[$idxYear] ?? ''));
                    $rawScope = trim((string)($cols[$idxScope] ?? ''));
                    $rawValue = trim((string)($cols[$idxValue] ?? ''));
                    $rawObs = $idxObs >= 0 ? trim((string)($cols[$idxObs] ?? '')) : '';
                    if ($rawYear === '' && $rawScope === '' && $rawValue === '') continue;

                    $year = (int)$rawYear;
                    if ($year < 2000 || $year > 2100) {
                        if (count($errors) < 12) $errors[] = 'Linea ' . (string)$lineNum . ': ano invalido.';
                        continue;
                    }
                    $scopeCode = cityScopeCodeFromText($rawScope, $scopeMap);
                    if ($scopeCode === null || !isset($scopeMap[$scopeCode])) {
                        if (count($errors) < 12) $errors[] = 'Linea ' . (string)$lineNum . ': ciudad/alcance invalido (' . $rawScope . ').';
                        continue;
                    }
                    $value = parseFloatLoose($rawValue);
                    if ($value === null || !is_finite($value)) {
                        if (count($errors) < 12) $errors[] = 'Linea ' . (string)$lineNum . ': valor invalido.';
                        continue;
                    }
                    $key = $year . '|' . $scopeCode;
                    $rowsParsed[$key] = [
                        'year' => $year,
                        'scope_code' => $scopeCode,
                        'scope_name' => (string)$scopeMap[$scopeCode],
                        'value' => (float)$value,
                        'obs' => $rawObs,
                    ];
                }
                if (count($rowsParsed) === 0) {
                    $msg = 'No se encontraron filas validas para importar.';
                    if (count($errors) > 0) $msg .= ' ' . implode(' | ', $errors);
                    throw new RuntimeException($msg);
                }

                $existingRows = [];
                $stPrev = $mysqli->prepare(
                    'SELECT periodo_anio,scope_code,valor
                     FROM macro_accesibilidad_ciudad_anual
                     WHERE indicador_id=?'
                );
                $stPrev->bind_param('i', $indicatorId);
                $stPrev->execute();
                $existingRows = $stPrev->get_result()->fetch_all(MYSQLI_ASSOC);
                $stPrev->close();
                $existingMap = [];
                foreach ($existingRows as $er) {
                    $yk = (int)($er['periodo_anio'] ?? 0);
                    $sk = strtoupper(trim((string)($er['scope_code'] ?? '')));
                    if ($yk <= 0 || $sk === '') continue;
                    $existingMap[$yk . '|' . $sk] = (float)($er['valor'] ?? 0.0);
                }

                $inserted = 0;
                $updated = 0;
                $unchanged = 0;
                $stUpsert = $mysqli->prepare(
                    "INSERT INTO macro_accesibilidad_ciudad_anual
                     (indicador_id,periodo_anio,scope_code,scope_nombre,valor,observaciones)
                     VALUES (?,?,?,?,?,?)
                     ON DUPLICATE KEY UPDATE
                       scope_nombre=VALUES(scope_nombre),
                       valor=VALUES(valor),
                       observaciones=VALUES(observaciones),
                       updated_at=CURRENT_TIMESTAMP"
                );
                foreach ($rowsParsed as $rk => $r) {
                    $hasPrev = array_key_exists($rk, $existingMap);
                    if ($hasPrev && abs((float)$existingMap[$rk] - (float)$r['value']) < 0.000001) {
                        $unchanged++;
                        continue;
                    }
                    $yy = (int)$r['year'];
                    $sc = (string)$r['scope_code'];
                    $sn = (string)$r['scope_name'];
                    $vv = (float)$r['value'];
                    $oo = (string)$r['obs'];
                    $stUpsert->bind_param('iissds', $indicatorId, $yy, $sc, $sn, $vv, $oo);
                    $stUpsert->execute();
                    if ($hasPrev) $updated++;
                    else $inserted++;
                }
                $stUpsert->close();

                $text = 'CSV importado. Filas validas: ' . (string)count($rowsParsed)
                    . '. Nuevas: ' . (string)$inserted
                    . ', actualizadas: ' . (string)$updated
                    . ', sin cambio: ' . (string)$unchanged . '.';
                $sync = [];
                if (shouldSyncAccessibilityFromBenchmark($indicatorCode, (string)($indicator['fuente_tipo'] ?? 'manual'))) {
                    $sync = syncAccessibilityCityBenchmarkCartagenaSeries($mysqli, $indicator);
                    $primaryScopeName = (string)($sync['primary_scope_name'] ?? 'Principal');
                    $hasPrimaryScopeRows = (bool)($sync['has_primary_scope_rows'] ?? ($sync['has_cartagena_rows'] ?? false));
                    if ($hasPrimaryScopeRows) {
                        $text .= ' Serie principal (' . $primaryScopeName . '): nuevas ' . (string)$sync['inserted']
                            . ', actualizadas ' . (string)$sync['updated']
                            . ', sin cambio ' . (string)$sync['unchanged'] . '.';
                    } else {
                        $text .= ' No se encontro ' . $primaryScopeName . ' en el CSV/comparativo; el historico principal no tuvo cambios.';
                        $scopeInfo = trim((string)($sync['available_scopes_text'] ?? ''));
                        if ($scopeInfo !== '') $text .= ' Alcances detectados: ' . $scopeInfo . '.';
                    }
                }
                $flashType = 'success';
                if (count($errors) > 0) {
                    $text .= ' Filas omitidas: ' . (string)count($errors) . '. ' . implode(' | ', $errors);
                    $flashType = 'warning';
                }
                if (
                    shouldSyncAccessibilityFromBenchmark($indicatorCode, (string)($indicator['fuente_tipo'] ?? 'manual'))
                    && !(bool)($sync['has_primary_scope_rows'] ?? ($sync['has_cartagena_rows'] ?? false))
                ) {
                    $flashType = 'warning';
                }
                $_SESSION['macro_flash'] = ['type' => $flashType, 'text' => $text];
                registerMacroSyncAttempt(
                    $mysqli,
                    $indicator,
                    'import_access_city_csv',
                    $flashType === 'success' ? 'ok' : 'warning',
                    'Importacion CSV comparativo por ciudades.',
                    count($errors) > 0 ? implode(' | ', array_slice($errors, 0, 5)) : null,
                    resolveSyncDirectUrl($indicator, $sync),
                    (string)($sync['latest_label'] ?? ''),
                    shouldSyncAccessibilityFromBenchmark($indicatorCode, (string)($indicator['fuente_tipo'] ?? 'manual')) ? (int)($sync['inserted'] ?? 0) : (int)$inserted,
                    shouldSyncAccessibilityFromBenchmark($indicatorCode, (string)($indicator['fuente_tipo'] ?? 'manual')) ? (int)($sync['updated'] ?? 0) : (int)$updated,
                    shouldSyncAccessibilityFromBenchmark($indicatorCode, (string)($indicator['fuente_tipo'] ?? 'manual')) ? (int)($sync['unchanged'] ?? 0) : (int)$unchanged
                );
                $focusIndicatorAfter = $indicatorId;
            } finally {
                if (is_resource($fh)) fclose($fh);
            }
        } elseif ($action === 'delete_access_city_value') {
            $rowId = (int)pv('scope_value_id');
            if ($rowId <= 0) throw new RuntimeException('Registro de comparativo invalido.');
            $st = $mysqli->prepare(
                'DELETE ac FROM macro_accesibilidad_ciudad_anual ac
                 INNER JOIN macro_indicadores mi ON mi.id = ac.indicador_id
                 WHERE ac.id=? AND mi.area_id=?'
            );
            $st->bind_param('ii', $rowId, $areaId);
            $st->execute();
            $st->close();
            $_SESSION['macro_flash'] = ['type' => 'success', 'text' => 'Registro de comparativo por ciudad eliminado.'];
        } elseif ($action === 'save_value') {
            $indicatorId = (int)pv('indicator_id');
            $indicator = fetchIndicatorById($mysqli, $indicatorId, $areaId);
            if ($indicator === null) throw new RuntimeException('Indicador no encontrado para esta area.');
            $periodicity = (string)($indicator['periodicidad'] ?? 'mensual');
            $year = (int)pv('periodo_anio');
            $month = pv('periodo_mes') !== '' ? (int)pv('periodo_mes') : null;
            $quarter = pv('periodo_trimestre') !== '' ? (int)pv('periodo_trimestre') : null;
            $value = parseFloatLoose(pv('valor'));
            $dateRef = parseMaybeDate(pv('fecha_referencia'));
            $obs = pv('observaciones_value');
            $sourceUrl = pv('fuente_url_value');
            if ($sourceUrl === '') $sourceUrl = trim((string)($indicator['fuente_url'] ?? ''));
            $sourceDetail = pv('fuente_detalle_value');
            if ($sourceDetail === '') $sourceDetail = 'Carga manual';
            if ($year < 2000 || $year > 2100) throw new RuntimeException('Ano fuera de rango.');
            if ($value === null) throw new RuntimeException('Valor invalido.');
            if ($periodicity === 'mensual' && ($month === null || $month < 1 || $month > 12)) throw new RuntimeException('Mes invalido.');
            if ($periodicity === 'trimestral' && ($quarter === null || $quarter < 1 || $quarter > 4)) throw new RuntimeException('Trimestre invalido.');
            if ($periodicity === 'anual') { $month = null; $quarter = null; }
            upsertMacroValue($mysqli, $indicatorId, $periodicity, $year, $month, $quarter, $value, $dateRef, $sourceUrl, $sourceDetail, $obs);
            $_SESSION['macro_flash'] = ['type' => 'success', 'text' => 'Dato guardado para ' . periodLabel($year, $month, $quarter, $periodicity) . '.'];
        } elseif ($action === 'delete_value') {
            $valueId = (int)pv('value_id');
            if ($valueId <= 0) throw new RuntimeException('Registro invalido.');
            $st = $mysqli->prepare(
                'DELETE mv FROM macro_indicadores_valores mv
                 INNER JOIN macro_indicadores mi ON mi.id = mv.indicador_id
                 WHERE mv.id=? AND mi.area_id=?'
            );
            $st->bind_param('ii', $valueId, $areaId);
            $st->execute();
            $st->close();
            $_SESSION['macro_flash'] = ['type' => 'success', 'text' => 'Dato eliminado.'];
        } elseif ($action === 'refresh_indicator') {
            $indicatorId = (int)pv('indicator_id');
            $indicator = fetchIndicatorById($mysqli, $indicatorId, $areaId);
            if ($indicator === null) throw new RuntimeException('Indicador no encontrado.');
            $focusIndicatorAfter = $indicatorId;
            $fuenteTipo = (string)($indicator['fuente_tipo'] ?? '');
            $indicatorCode = strtoupper(trim((string)($indicator['codigo'] ?? '')));
            if ($fuenteTipo === 'dane_fivi_mun_xlsx') {
                $sync = syncDaneFiviMunicipalCreditosIndicator($mysqli, $indicator);
                touchLatestIndicatorObserved($mysqli, (int)($indicator['id'] ?? 0), (string)($sync['xlsx_url'] ?? ($indicator['fuente_url'] ?? '')));
                $text = 'DANE FIVI municipal sincronizado. Ultimo periodo Cartagena: ' . (string)$sync['latest_label'] . '. ';
                $text .= 'Nuevos: ' . (int)$sync['inserted'] . ', actualizados: ' . (int)$sync['updated'] . ', sin cambio: ' . (int)$sync['unchanged'] . '. ';
                $text .= 'Comparativo anual por ciudades actualizado: ' . (int)($sync['benchmark_rows'] ?? 0) . ' filas.';
                $syncChanges = (int)($sync['inserted'] ?? 0) + (int)($sync['updated'] ?? 0);
                $flashType = $syncChanges > 0 ? 'success' : 'warning';
                if (!(bool)($sync['has_new_period'] ?? false)) {
                    $text .= ' Aun no hay trimestre nuevo frente al historico local.';
                    if ($flashType !== 'success') $flashType = 'warning';
                }
                $_SESSION['macro_flash'] = ['type' => $flashType, 'text' => $text];
                registerMacroSyncAttempt(
                    $mysqli,
                    $indicator,
                    'refresh_indicator',
                    $flashType === 'success' ? 'ok' : 'warning',
                    'Sincronizacion DANE FIVI municipal (creditos hipotecarios + comparativo ciudades).',
                    null,
                    resolveSyncDirectUrl($indicator, $sync),
                    (string)($sync['latest_label'] ?? ''),
                    (int)($sync['inserted'] ?? 0),
                    (int)($sync['updated'] ?? 0),
                    (int)($sync['unchanged'] ?? 0)
                );
            } elseif (shouldSyncAccessibilityFromBenchmark($indicatorCode, $fuenteTipo)) {
                $benchmarkSync = null;
                $benchmarkLabel = '';
                if ($indicatorCode === 'DEFICIT_HABITACIONAL_CART') {
                    $benchmarkSync = syncDaneEcvDeficitAnnualBenchmark($mysqli, $indicator, 20);
                    $benchmarkLabel = 'Benchmark deficit ECV (DANE)';
                } elseif ($indicatorCode === 'SATISFACCION_VIVIENDA_CART') {
                    $benchmarkSync = syncDaneEcvSatisfaccionAnnualBenchmark($mysqli, $indicator, 10);
                    $benchmarkLabel = 'Benchmark satisfaccion residencial (proxy ECV)';
                } elseif ($indicatorCode === 'VENTAS_VIVIENDAS_CART') {
                    $benchmarkSync = syncDaneFiviMunicipalVentasAnnualBenchmark($mysqli, $indicator, 6);
                    $benchmarkLabel = 'Benchmark ventas (proxy FIVI)';
                }
                $sync = syncAccessibilityCityBenchmarkCartagenaSeries($mysqli, $indicator);
                $observedUrl = (string)($indicator['fuente_url'] ?? '');
                if ($benchmarkSync !== null) {
                    $benchUrlObserved = trim((string)($benchmarkSync['benchmark_last_url'] ?? ''));
                    if ($benchUrlObserved !== '') $observedUrl = $benchUrlObserved;
                }
                touchLatestIndicatorObserved($mysqli, (int)($indicator['id'] ?? 0), $observedUrl);
                $primaryScopeName = (string)($sync['primary_scope_name'] ?? 'principal');
                $hasPrimaryScopeRows = (bool)($sync['has_primary_scope_rows'] ?? ($sync['has_cartagena_rows'] ?? false));
                if ($hasPrimaryScopeRows) {
                    $text = 'Serie anual ' . $primaryScopeName . ' sincronizada desde comparativo por ciudades. ';
                    $text .= 'Ultimo periodo disponible: ' . (string)$sync['latest_label'] . '. ';
                    $text .= 'Nuevos: ' . (int)$sync['inserted'] . ', actualizados: ' . (int)$sync['updated'] . ', sin cambio: ' . (int)$sync['unchanged'] . '.';
                    if ($benchmarkSync !== null) {
                        $text .= ' ' . $benchmarkLabel . ': '
                            . (int)($benchmarkSync['benchmark_rows'] ?? 0) . ' filas'
                            . ', anos ' . (int)($benchmarkSync['benchmark_years'] ?? 0)
                            . ', alcances ' . (int)($benchmarkSync['benchmark_scopes'] ?? 0) . '.';
                        if ((bool)($benchmarkSync['benchmark_incremental'] ?? false)) {
                            $text .= ' Modo incremental seguro activo (anexos procesados en esta corrida: '
                                . (int)($benchmarkSync['benchmark_files_fetched'] ?? 0) . ').';
                        }
                        $benchErr = trim((string)($benchmarkSync['benchmark_errors'] ?? ''));
                        if ($benchErr !== '') $text .= ' Nota tecnica: ' . $benchErr . '.';
                    }
                    $_SESSION['macro_flash'] = ['type' => ((int)$sync['inserted'] + (int)$sync['updated']) > 0 ? 'success' : 'warning', 'text' => $text];
                    $detail = 'Sincronizacion comparativo por ciudades (' . $primaryScopeName . ').';
                    $directUrl = resolveSyncDirectUrl($indicator, $sync);
                    if ($benchmarkSync !== null) {
                        $detail .= ' ' . $benchmarkLabel . ': filas ' . (int)($benchmarkSync['benchmark_rows'] ?? 0)
                            . ', anos ' . (int)($benchmarkSync['benchmark_years'] ?? 0)
                            . ', alcances ' . (int)($benchmarkSync['benchmark_scopes'] ?? 0) . '.';
                        if ((bool)($benchmarkSync['benchmark_incremental'] ?? false)) {
                            $detail .= ' Modo incremental seguro (anexos procesados: '
                                . (int)($benchmarkSync['benchmark_files_fetched'] ?? 0) . ').';
                        }
                        $benchErr = trim((string)($benchmarkSync['benchmark_errors'] ?? ''));
                        if ($benchErr !== '') $detail .= ' Nota: ' . $benchErr . '.';
                        $benchUrl = trim((string)($benchmarkSync['benchmark_last_url'] ?? ''));
                        if ($benchUrl !== '') $directUrl = $benchUrl;
                    }
                    registerMacroSyncAttempt(
                        $mysqli,
                        $indicator,
                        'refresh_indicator',
                        ((int)$sync['inserted'] + (int)$sync['updated']) > 0 ? 'ok' : 'warning',
                        $detail,
                        null,
                        $directUrl,
                        (string)($sync['latest_label'] ?? ''),
                        (int)($sync['inserted'] ?? 0),
                        (int)($sync['updated'] ?? 0),
                        (int)($sync['unchanged'] ?? 0)
                    );
                } else {
                    $textWarn = 'No hay filas de ' . $primaryScopeName . ' en el comparativo por ciudades para sincronizar este indicador.';
                    $scopeInfo = trim((string)($sync['available_scopes_text'] ?? ''));
                    if ($scopeInfo !== '') $textWarn .= ' Alcances detectados: ' . $scopeInfo . '.';
                    if ($benchmarkSync !== null) {
                        $textWarn .= ' ' . $benchmarkLabel . ': filas ' . (int)($benchmarkSync['benchmark_rows'] ?? 0)
                            . ', anos ' . (int)($benchmarkSync['benchmark_years'] ?? 0)
                            . ', alcances ' . (int)($benchmarkSync['benchmark_scopes'] ?? 0) . '.';
                        if ((bool)($benchmarkSync['benchmark_incremental'] ?? false)) {
                            $textWarn .= ' Modo incremental seguro (anexos procesados: '
                                . (int)($benchmarkSync['benchmark_files_fetched'] ?? 0) . ').';
                        }
                        $benchErr = trim((string)($benchmarkSync['benchmark_errors'] ?? ''));
                        if ($benchErr !== '') $textWarn .= ' Nota tecnica: ' . $benchErr . '.';
                    }
                    $_SESSION['macro_flash'] = ['type' => 'warning', 'text' => $textWarn];
                    $detailWarn = $scopeInfo !== ''
                        ? ('Sincronizacion comparativo sin ' . $primaryScopeName . '. Alcances: ' . $scopeInfo . '.')
                        : ('Sincronizacion comparativo por ciudades sin filas ' . $primaryScopeName . '.');
                    $directUrlWarn = resolveSyncDirectUrl($indicator, $sync);
                    if ($benchmarkSync !== null) {
                        $detailWarn .= ' ' . $benchmarkLabel . ': filas ' . (int)($benchmarkSync['benchmark_rows'] ?? 0)
                            . ', anos ' . (int)($benchmarkSync['benchmark_years'] ?? 0)
                            . ', alcances ' . (int)($benchmarkSync['benchmark_scopes'] ?? 0) . '.';
                        if ((bool)($benchmarkSync['benchmark_incremental'] ?? false)) {
                            $detailWarn .= ' Modo incremental seguro (anexos procesados: '
                                . (int)($benchmarkSync['benchmark_files_fetched'] ?? 0) . ').';
                        }
                        $benchErr = trim((string)($benchmarkSync['benchmark_errors'] ?? ''));
                        if ($benchErr !== '') $detailWarn .= ' Nota: ' . $benchErr . '.';
                        $benchUrl = trim((string)($benchmarkSync['benchmark_last_url'] ?? ''));
                        if ($benchUrl !== '') $directUrlWarn = $benchUrl;
                    }
                    registerMacroSyncAttempt(
                        $mysqli,
                        $indicator,
                        'refresh_indicator',
                        'warning',
                        $detailWarn,
                        null,
                        $directUrlWarn,
                        (string)($sync['latest_label'] ?? ''),
                        (int)($sync['inserted'] ?? 0),
                        (int)($sync['updated'] ?? 0),
                        (int)($sync['unchanged'] ?? 0)
                    );
                }
            } elseif ($indicatorCode === 'ACCESIBILIDAD_VIVIENDA') {
                $sync = syncAccessibilityHousingIndicator($mysqli, $indicator);
                touchLatestIndicatorObserved($mysqli, (int)($indicator['id'] ?? 0), (string)($indicator['fuente_url'] ?? ''));
                $text = 'Indice de accesibilidad sincronizado (IPVN + PIB real + tasa BanRep). ';
                $text .= 'Ultimo periodo disponible: ' . (string)$sync['latest_label'] . '. ';
                $text .= 'Nuevos: ' . (int)$sync['inserted'] . ', actualizados: ' . (int)$sync['updated'] . ', sin cambio: ' . (int)$sync['unchanged'] . '.';
                if (!(bool)$sync['has_new_period']) {
                    $text .= ' Aun no hay trimestre nuevo frente al historico local.';
                }
                $_SESSION['macro_flash'] = ['type' => (bool)$sync['has_new_period'] ? 'success' : 'warning', 'text' => $text];
                registerMacroSyncAttempt(
                    $mysqli,
                    $indicator,
                    'refresh_indicator',
                    (bool)($sync['has_new_period'] ?? false) ? 'ok' : 'warning',
                    'Sincronizacion indice de accesibilidad.',
                    null,
                    resolveSyncDirectUrl($indicator, $sync),
                    (string)($sync['latest_label'] ?? ''),
                    (int)($sync['inserted'] ?? 0),
                    (int)($sync['updated'] ?? 0),
                    (int)($sync['unchanged'] ?? 0)
                );
            } elseif (($derivedSpec = getDerivedIndicatorSyncSpec($indicatorCode)) !== null) {
                try {
                    $sync = syncDerivedIndicatorFromBase(
                        $mysqli,
                        $areaId,
                        $indicator,
                        (string)$derivedSpec['base_code'],
                        (string)$derivedSpec['mode']
                    );
                    touchLatestIndicatorObserved($mysqli, (int)($indicator['id'] ?? 0), (string)($sync['source_url_direct'] ?? ($indicator['fuente_url'] ?? '')));
                    $syncChanges = (int)($sync['inserted'] ?? 0) + (int)($sync['updated'] ?? 0);
                    $flashType = $syncChanges > 0 ? 'success' : 'warning';
                    $text = 'Serie derivada sincronizada desde ' . (string)($sync['base_code'] ?? (string)$derivedSpec['base_code']) . '. ';
                    $text .= 'Ultimo periodo disponible: ' . (string)($sync['latest_label'] ?? 'N/D') . '. ';
                    $text .= 'Nuevos: ' . (int)($sync['inserted'] ?? 0) . ', actualizados: ' . (int)($sync['updated'] ?? 0) . ', sin cambio: ' . (int)($sync['unchanged'] ?? 0) . '.';
                    if (!(bool)($sync['has_new_period'] ?? false)) {
                        $text .= ' Aun no hay periodo nuevo frente al historico local.';
                    }
                    $_SESSION['macro_flash'] = ['type' => $flashType, 'text' => $text];
                    registerMacroSyncAttempt(
                        $mysqli,
                        $indicator,
                        'refresh_indicator',
                        $flashType === 'success' ? 'ok' : 'warning',
                        'Sincronizacion automatica de indicador derivado.',
                        null,
                        resolveSyncDirectUrl($indicator, $sync),
                        (string)($sync['latest_label'] ?? ''),
                        (int)($sync['inserted'] ?? 0),
                        (int)($sync['updated'] ?? 0),
                        (int)($sync['unchanged'] ?? 0)
                    );
                } catch (Throwable $eDerived) {
                    $derivedMsg = trim($eDerived->getMessage());
                    if (!isDerivedInsufficientDataMessage($derivedMsg)) {
                        throw $eDerived;
                    }
                    $baseCodeWarn = strtoupper(trim((string)$derivedSpec['base_code']));
                    $baseIndicatorWarn = fetchIndicatorByCode($mysqli, $areaId, $baseCodeWarn);
                    $baseUrlWarn = trim((string)($baseIndicatorWarn['fuente_url'] ?? ''));
                    $hintWarn = derivedIndicatorRequirementHint((string)$derivedSpec['mode']);
                    $_SESSION['macro_flash'] = [
                        'type' => 'warning',
                        'text' => 'Indicador derivado pendiente. Base requerida: ' . $baseCodeWarn . '. ' . $hintWarn,
                    ];
                    registerMacroSyncAttempt(
                        $mysqli,
                        $indicator,
                        'refresh_indicator',
                        'warning',
                        'Sincronizacion derivada pendiente por base insuficiente.',
                        $derivedMsg,
                        $baseUrlWarn !== '' ? $baseUrlWarn : resolveSyncDirectUrl($indicator, []),
                        '',
                        0,
                        0,
                        0
                    );
                }
            } elseif ($fuenteTipo === 'dane_pib_xlsx') {
                $sync = syncDanePibSectorIndicator($mysqli, $indicator);
                touchLatestIndicatorObserved($mysqli, (int)($indicator['id'] ?? 0), (string)($sync['xlsx_url'] ?? ($indicator['fuente_url'] ?? '')));
                $text = 'DANE sincronizado. Ultimo periodo disponible: ' . (string)$sync['latest_label'] . '. ';
                $text .= 'Nuevos: ' . (int)$sync['inserted'] . ', actualizados: ' . (int)$sync['updated'] . ', sin cambio: ' . (int)$sync['unchanged'] . '.';
                if (!(bool)$sync['has_new_period']) {
                    $text .= ' Aun no hay trimestre nuevo publicado (o no cambio frente a la ultima carga).';
                }
                $_SESSION['macro_flash'] = ['type' => (bool)$sync['has_new_period'] ? 'success' : 'warning', 'text' => $text];
                registerMacroSyncAttempt(
                    $mysqli,
                    $indicator,
                    'refresh_indicator',
                    (bool)($sync['has_new_period'] ?? false) ? 'ok' : 'warning',
                    'Sincronizacion DANE PIB sectorial.',
                    null,
                    resolveSyncDirectUrl($indicator, $sync),
                    (string)($sync['latest_label'] ?? ''),
                    (int)($sync['inserted'] ?? 0),
                    (int)($sync['updated'] ?? 0),
                    (int)($sync['unchanged'] ?? 0)
                );
            } elseif ($fuenteTipo === 'dane_ipvn_xlsx') {
                $sync = syncDaneIpvnIndicator($mysqli, $indicator);
                touchLatestIndicatorObserved($mysqli, (int)($indicator['id'] ?? 0), (string)($sync['xlsx_url'] ?? ($indicator['fuente_url'] ?? '')));
                $text = 'DANE IPVN sincronizado. Ultimo periodo disponible: ' . (string)$sync['latest_label'] . '. ';
                $text .= 'Nuevos: ' . (int)$sync['inserted'] . ', actualizados: ' . (int)$sync['updated'] . ', sin cambio: ' . (int)$sync['unchanged'] . '.';
                $benchRows = (int)($sync['benchmark_rows'] ?? 0);
                if ($benchRows > 0) {
                    $text .= ' Comparativo ciudades (IPVN anual): filas ' . $benchRows
                        . ', anos ' . (int)($sync['benchmark_years'] ?? 0)
                        . ', alcances ' . (int)($sync['benchmark_scopes'] ?? 0) . '.';
                }
                $benchErr = trim((string)($sync['benchmark_errors'] ?? ''));
                if ($benchErr !== '') {
                    $text .= ' Nota comparativo ciudades: ' . $benchErr . '.';
                }
                if (!(bool)$sync['has_new_period']) {
                    $text .= ' Aun no hay trimestre nuevo publicado (o no cambio frente a la ultima carga).';
                }
                $_SESSION['macro_flash'] = ['type' => (bool)$sync['has_new_period'] ? 'success' : 'warning', 'text' => $text];
                registerMacroSyncAttempt(
                    $mysqli,
                    $indicator,
                    'refresh_indicator',
                    (bool)($sync['has_new_period'] ?? false) ? 'ok' : 'warning',
                    'Sincronizacion DANE IPVN.',
                    null,
                    resolveSyncDirectUrl($indicator, $sync),
                    (string)($sync['latest_label'] ?? ''),
                    (int)($sync['inserted'] ?? 0),
                    (int)($sync['updated'] ?? 0),
                    (int)($sync['unchanged'] ?? 0)
                );
            } elseif ($fuenteTipo === 'dane_elic_xlsx') {
                $sync = syncDaneElicLicenciasIndicator($mysqli, $indicator);
                touchLatestIndicatorObserved($mysqli, (int)($indicator['id'] ?? 0), (string)($sync['xlsx_url'] ?? ($indicator['fuente_url'] ?? '')));
                $text = 'DANE ELIC sincronizado. Ultimo periodo disponible: ' . (string)$sync['latest_label'] . '. ';
                $text .= 'Nuevos: ' . (int)$sync['inserted'] . ', actualizados: ' . (int)$sync['updated'] . ', sin cambio: ' . (int)$sync['unchanged'] . '.';
                $cycleRows = (int)($sync['cycle_rows'] ?? 0);
                if ($cycleRows > 0) {
                    $text .= ' Ciclo 41/42/43 + proxy Cartagena: filas ' . $cycleRows
                        . ', anos ' . (int)($sync['cycle_years'] ?? 0) . '.';
                }
                $cycleErr = trim((string)($sync['cycle_errors'] ?? ''));
                if ($cycleErr !== '') {
                    $text .= ' Nota ciclo: ' . $cycleErr . '.';
                }
                if (!(bool)$sync['has_new_period']) {
                    $text .= ' La fuente oficial aun no reporta mes nuevo.';
                }
                $_SESSION['macro_flash'] = ['type' => (bool)$sync['has_new_period'] ? 'success' : 'warning', 'text' => $text];
                registerMacroSyncAttempt(
                    $mysqli,
                    $indicator,
                    'refresh_indicator',
                    (bool)($sync['has_new_period'] ?? false) ? 'ok' : 'warning',
                    'Sincronizacion DANE ELIC.',
                    null,
                    resolveSyncDirectUrl($indicator, $sync),
                    (string)($sync['latest_label'] ?? ''),
                    (int)($sync['inserted'] ?? 0),
                    (int)($sync['updated'] ?? 0),
                    (int)($sync['unchanged'] ?? 0)
                );
            } elseif ($fuenteTipo === 'dane_icoced_xlsx') {
                $sync = syncDaneIcocedIndicator($mysqli, $indicator);
                touchLatestIndicatorObserved($mysqli, (int)($indicator['id'] ?? 0), (string)($sync['xlsx_url'] ?? ($indicator['fuente_url'] ?? '')));
                $text = 'DANE ICOCED sincronizado. Ultimo periodo disponible: ' . (string)$sync['latest_label'] . '. ';
                $text .= 'Nuevos: ' . (int)$sync['inserted'] . ', actualizados: ' . (int)$sync['updated'] . ', sin cambio: ' . (int)$sync['unchanged'] . '.';
                $componentText = trim((string)($sync['component_sync_text'] ?? ''));
                if ($componentText !== '') {
                    $text .= ' Capas actualizadas: ' . $componentText . '.';
                }
                $benchRows = (int)($sync['benchmark_rows'] ?? 0);
                if ($benchRows > 0) {
                    $text .= ' Comparativo ciudades (ICOCED anual): filas ' . $benchRows
                        . ', anos ' . (int)($sync['benchmark_years'] ?? 0)
                        . ', alcances ' . (int)($sync['benchmark_scopes'] ?? 0) . '.';
                }
                $benchErr = trim((string)($sync['benchmark_errors'] ?? ''));
                if ($benchErr !== '') {
                    $text .= ' Nota comparativo ciudades: ' . $benchErr . '.';
                }
                if (!(bool)$sync['has_new_period']) {
                    $text .= ' La fuente oficial aun no reporta mes nuevo.';
                }
                $_SESSION['macro_flash'] = ['type' => (bool)$sync['has_new_period'] ? 'success' : 'warning', 'text' => $text];
                registerMacroSyncAttempt(
                    $mysqli,
                    $indicator,
                    'refresh_indicator',
                    (bool)($sync['has_new_period'] ?? false) ? 'ok' : 'warning',
                    'Sincronizacion DANE ICOCED.',
                    null,
                    resolveSyncDirectUrl($indicator, $sync),
                    (string)($sync['latest_label'] ?? ''),
                    (int)($sync['inserted'] ?? 0),
                    (int)($sync['updated'] ?? 0),
                    (int)($sync['unchanged'] ?? 0)
                );
            } elseif ($fuenteTipo === 'json') {
                $sync = syncJsonIndicatorSeries($mysqli, $indicator);
                touchLatestIndicatorObserved($mysqli, (int)($indicator['id'] ?? 0), (string)($indicator['fuente_url'] ?? ''));
                $text = 'JSON sincronizado. Ultimo periodo: ' . (string)$sync['latest_label'] . '. ';
                $text .= 'Nuevos: ' . (int)$sync['inserted'] . ', actualizados: ' . (int)$sync['updated'] . ', sin cambio: ' . (int)$sync['unchanged'] . '.';
                $ipcCitySync = null;
                $giniCitySync = null;
                if (isIpcCityBenchmarkCode($indicatorCode)) {
                    $ipcCitySync = syncDaneIpcCityAnnualBenchmark($mysqli, $indicator, 8);
                    $text .= ' Benchmark anual ciudades (DANE) actualizado: '
                        . (int)($ipcCitySync['benchmark_rows'] ?? 0) . ' filas'
                        . ', anos ' . (int)($ipcCitySync['benchmark_years'] ?? 0)
                        . ', alcances ' . (int)($ipcCitySync['benchmark_scopes'] ?? 0) . '.';
                    $ipcErr = trim((string)($ipcCitySync['benchmark_errors'] ?? ''));
                    if ($ipcErr !== '') $text .= ' Nota tecnica: ' . $ipcErr . '.';
                }
                if ($indicatorCode === 'DESIGUALDAD_INGRESOS_CART') {
                    $giniCitySync = syncDanePmGiniCityAnnualBenchmark($mysqli, $indicator, 20);
                    $text .= ' Benchmark Gini por ciudades (DANE) actualizado: '
                        . (int)($giniCitySync['benchmark_rows'] ?? 0) . ' filas'
                        . ', anos ' . (int)($giniCitySync['benchmark_years'] ?? 0)
                        . ', alcances ' . (int)($giniCitySync['benchmark_scopes'] ?? 0) . '.';
                    $giniErr = trim((string)($giniCitySync['benchmark_errors'] ?? ''));
                    if ($giniErr !== '') $text .= ' Nota tecnica Gini: ' . $giniErr . '.';
                    if (!(bool)$sync['has_new_period']) {
                        $text .= ' Nota de publicacion: la serie nacional Gini suele tener rezago; el ultimo ano oficial puede ser anterior al ano en curso.';
                    }
                }
                if (!(bool)$sync['has_new_period']) {
                    $text .= ' La fuente aun no reporta un periodo nuevo.';
                }
                $flashType = (bool)$sync['has_new_period'] ? 'success' : 'warning';
                if ($ipcCitySync !== null && (int)($ipcCitySync['benchmark_rows'] ?? 0) <= 0) $flashType = 'warning';
                if ($giniCitySync !== null && (int)($giniCitySync['benchmark_rows'] ?? 0) <= 0) $flashType = 'warning';
                if ($indicatorCode === 'DESIGUALDAD_INGRESOS_CART' && $giniCitySync !== null && (int)($giniCitySync['benchmark_rows'] ?? 0) > 0) {
                    $flashType = 'success';
                }
                $_SESSION['macro_flash'] = ['type' => $flashType, 'text' => $text];
                $directUrl = resolveSyncDirectUrl($indicator, $sync);
                if ($ipcCitySync !== null) {
                    $benchUrl = trim((string)($ipcCitySync['benchmark_last_url'] ?? ''));
                    if ($benchUrl !== '') $directUrl = $benchUrl;
                }
                if ($giniCitySync !== null) {
                    $benchUrl = trim((string)($giniCitySync['benchmark_last_url'] ?? ''));
                    if ($benchUrl !== '') $directUrl = $benchUrl;
                }
                registerMacroSyncAttempt(
                    $mysqli,
                    $indicator,
                    'refresh_indicator',
                    $flashType === 'success' ? 'ok' : 'warning',
                    'Sincronizacion JSON.',
                    null,
                    $directUrl,
                    (string)($sync['latest_label'] ?? ''),
                    (int)($sync['inserted'] ?? 0),
                    (int)($sync['updated'] ?? 0),
                    (int)($sync['unchanged'] ?? 0)
                );
            } elseif ($fuenteTipo === 'fred_csv') {
                if ($indicatorCode === 'RIESGO_PAIS') {
                    $sync = syncCountryRiskSpreadIndicator($mysqli, $indicator);
                } else {
                    $sync = syncFredCsvIndicatorSeries($mysqli, $indicator);
                }
                touchLatestIndicatorObserved($mysqli, (int)($indicator['id'] ?? 0), (string)($indicator['fuente_url'] ?? ''));
                $text = $indicatorCode === 'RIESGO_PAIS'
                    ? 'Riesgo pais sincronizado (proxy spread COL-US 10Y). Ultimo periodo: ' . (string)$sync['latest_label'] . '. '
                    : 'FRED CSV sincronizado. Ultimo periodo: ' . (string)$sync['latest_label'] . '. ';
                $text .= 'Nuevos: ' . (int)$sync['inserted'] . ', actualizados: ' . (int)$sync['updated'] . ', sin cambio: ' . (int)$sync['unchanged'] . '.';
                if ($indicatorCode === 'INFLACION_IPC_TRIM') {
                    $ipcIndexInd = fetchIndicatorByCode($mysqli, (int)$areaId, 'IPC_INDICE_TRIM');
                    if (is_array($ipcIndexInd) && (string)($ipcIndexInd['fuente_tipo'] ?? '') === 'fred_csv') {
                        try {
                            $syncIdx = syncFredCsvIndicatorSeries($mysqli, $ipcIndexInd);
                            touchLatestIndicatorObserved($mysqli, (int)($ipcIndexInd['id'] ?? 0), (string)($ipcIndexInd['fuente_url'] ?? ''));
                            $text .= ' Base indice IPC (formula) actualizada: ultimo periodo '
                                . (string)($syncIdx['latest_label'] ?? 'N/D')
                                . ', nuevos ' . (int)($syncIdx['inserted'] ?? 0)
                                . ', actualizados ' . (int)($syncIdx['updated'] ?? 0) . '.';
                        } catch (Throwable $eIdx) {
                            $text .= ' Nota tecnica indice IPC: ' . trim($eIdx->getMessage()) . '.';
                        }
                    }
                }
                $ipcCitySync = null;
                if (isIpcCityBenchmarkCode($indicatorCode)) {
                    $ipcCitySync = syncDaneIpcCityAnnualBenchmark($mysqli, $indicator, 8);
                    $text .= ' Benchmark anual ciudades (DANE) actualizado: '
                        . (int)($ipcCitySync['benchmark_rows'] ?? 0) . ' filas'
                        . ', anos ' . (int)($ipcCitySync['benchmark_years'] ?? 0)
                        . ', alcances ' . (int)($ipcCitySync['benchmark_scopes'] ?? 0) . '.';
                    $ipcErr = trim((string)($ipcCitySync['benchmark_errors'] ?? ''));
                    if ($ipcErr !== '') $text .= ' Nota tecnica: ' . $ipcErr . '.';
                }
                if (!(bool)$sync['has_new_period']) {
                    $text .= ' La fuente aun no reporta un periodo nuevo.';
                }
                $flashType = (bool)$sync['has_new_period'] ? 'success' : 'warning';
                if ($ipcCitySync !== null && (int)($ipcCitySync['benchmark_rows'] ?? 0) <= 0) $flashType = 'warning';
                $_SESSION['macro_flash'] = ['type' => $flashType, 'text' => $text];
                $directUrl = resolveSyncDirectUrl($indicator, $sync);
                if ($ipcCitySync !== null) {
                    $benchUrl = trim((string)($ipcCitySync['benchmark_last_url'] ?? ''));
                    if ($benchUrl !== '') $directUrl = $benchUrl;
                }
                registerMacroSyncAttempt(
                    $mysqli,
                    $indicator,
                    'refresh_indicator',
                    $flashType === 'success' ? 'ok' : 'warning',
                    'Sincronizacion CSV.',
                    null,
                    $directUrl,
                    (string)($sync['latest_label'] ?? ''),
                    (int)($sync['inserted'] ?? 0),
                    (int)($sync['updated'] ?? 0),
                    (int)($sync['unchanged'] ?? 0)
                );
            } elseif ($fuenteTipo === 'banrep_dataserie') {
                $sync = syncBanrepDataSerieIndicator($mysqli, $indicator);
                touchLatestIndicatorObserved($mysqli, (int)($indicator['id'] ?? 0), (string)($indicator['fuente_url'] ?? ''));
                $text = 'BanRep DataSerie sincronizado. Ultimo periodo: ' . (string)$sync['latest_label'] . '. ';
                $text .= 'Nuevos: ' . (int)$sync['inserted'] . ', actualizados: ' . (int)$sync['updated'] . ', sin cambio: ' . (int)$sync['unchanged'] . '.';
                if (!(bool)$sync['has_new_period']) {
                    $modeBanrep = strtolower(trim((string)($indicator['json_date_path'] ?? '')));
                    $periodBanrep = strtolower(trim((string)($indicator['periodicidad'] ?? '')));
                    if (in_array($modeBanrep, ['change_points', 'change', 'eventos'], true)) {
                        $text .= ' Aun no se observa cambio nuevo en la serie oficial.';
                    } elseif ($periodBanrep === 'trimestral') {
                        $text .= ' La fuente oficial aun no reporta un trimestre nuevo.';
                    } else {
                        $text .= ' La fuente oficial aun no reporta un periodo nuevo.';
                    }
                }
                $_SESSION['macro_flash'] = ['type' => (bool)$sync['has_new_period'] ? 'success' : 'warning', 'text' => $text];
                registerMacroSyncAttempt(
                    $mysqli,
                    $indicator,
                    'refresh_indicator',
                    (bool)($sync['has_new_period'] ?? false) ? 'ok' : 'warning',
                    'Sincronizacion BanRep DataSerie.',
                    null,
                    resolveSyncDirectUrl($indicator, $sync),
                    (string)($sync['latest_label'] ?? ''),
                    (int)($sync['inserted'] ?? 0),
                    (int)($sync['updated'] ?? 0),
                    (int)($sync['unchanged'] ?? 0)
                );
            } else {
                $auto = extractAutoValue($indicator);
                $periodicity = (string)($indicator['periodicidad'] ?? 'mensual');
                [$year, $month, $quarter] = parsePeriodGuess($periodicity, (string)($auto['period'] ?? ''), (string)($auto['date'] ?? ''));
                $value = (float)$auto['value'];
                upsertMacroValue(
                    $mysqli,
                    $indicatorId,
                    $periodicity,
                    $year,
                    $month,
                    $quarter,
                    $value,
                    is_string($auto['date'] ?? null) ? (string)$auto['date'] : null,
                    trim((string)($indicator['fuente_url'] ?? '')),
                    'Actualizacion automatica',
                    'Actualizado desde fuente web'
                );
                $_SESSION['macro_flash'] = ['type' => 'success', 'text' => 'Actualizado ' . (string)$indicator['nombre'] . ' con valor ' . number_format($value, 4, ',', '.') . ' (' . periodLabel($year, $month, $quarter, $periodicity) . ').'];
                registerMacroSyncAttempt(
                    $mysqli,
                    $indicator,
                    'refresh_indicator',
                    'ok',
                    'Actualizacion automatica extractiva.',
                    null,
                    resolveSyncDirectUrl($indicator, []),
                    periodLabel($year, $month, $quarter, $periodicity),
                    0,
                    1,
                    0
                );
            }
        } elseif ($action === 'refresh_all') {
            $st = $mysqli->prepare('SELECT * FROM macro_indicadores WHERE area_id=? AND activo=1 ORDER BY orden_vis, nombre');
            $st->bind_param('i', $areaId);
            $st->execute();
            $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
            $st->close();
            $ok = 0;
            $err = [];
            $warn = [];
            foreach ($rows as $indicator) {
                try {
                    $fuenteTipo = (string)($indicator['fuente_tipo'] ?? 'manual');
                    $indicatorCode = strtoupper(trim((string)($indicator['codigo'] ?? '')));
                    if ($fuenteTipo === 'dane_fivi_mun_xlsx') {
                        $sync = syncDaneFiviMunicipalCreditosIndicator($mysqli, $indicator);
                        touchLatestIndicatorObserved($mysqli, (int)($indicator['id'] ?? 0), (string)($sync['xlsx_url'] ?? ($indicator['fuente_url'] ?? '')));
                        registerMacroSyncAttempt(
                            $mysqli,
                            $indicator,
                            'refresh_all',
                            (bool)($sync['has_new_period'] ?? false) ? 'ok' : 'warning',
                            'Actualizacion masiva: DANE FIVI municipal.',
                            null,
                            resolveSyncDirectUrl($indicator, $sync),
                            (string)($sync['latest_label'] ?? ''),
                            (int)($sync['inserted'] ?? 0),
                            (int)($sync['updated'] ?? 0),
                            (int)($sync['unchanged'] ?? 0)
                        );
                        $ok++;
                        continue;
                    }
                    if (shouldSyncAccessibilityFromBenchmark($indicatorCode, $fuenteTipo)) {
                        $benchmarkSync = null;
                        $benchmarkLabel = '';
                        if ($indicatorCode === 'DEFICIT_HABITACIONAL_CART') {
                            $benchmarkSync = syncDaneEcvDeficitAnnualBenchmark($mysqli, $indicator, 20);
                            $benchmarkLabel = 'Benchmark deficit ECV DANE';
                        } elseif ($indicatorCode === 'SATISFACCION_VIVIENDA_CART') {
                            $benchmarkSync = syncDaneEcvSatisfaccionAnnualBenchmark($mysqli, $indicator, 10);
                            $benchmarkLabel = 'Benchmark satisfaccion residencial (proxy ECV)';
                        } elseif ($indicatorCode === 'VENTAS_VIVIENDAS_CART') {
                            $benchmarkSync = syncDaneFiviMunicipalVentasAnnualBenchmark($mysqli, $indicator, 6);
                            $benchmarkLabel = 'Benchmark ventas (proxy FIVI)';
                        }
                        $sync = syncAccessibilityCityBenchmarkCartagenaSeries($mysqli, $indicator);
                        $observedUrl = (string)($indicator['fuente_url'] ?? '');
                        if ($benchmarkSync !== null) {
                            $benchUrlObserved = trim((string)($benchmarkSync['benchmark_last_url'] ?? ''));
                            if ($benchUrlObserved !== '') $observedUrl = $benchUrlObserved;
                        }
                        touchLatestIndicatorObserved($mysqli, (int)($indicator['id'] ?? 0), $observedUrl);
                        $detail = 'Actualizacion masiva: comparativo por ciudades.';
                        $directUrl = resolveSyncDirectUrl($indicator, $sync);
                        if ($benchmarkSync !== null) {
                            $detail .= ' ' . $benchmarkLabel . ': filas ' . (int)($benchmarkSync['benchmark_rows'] ?? 0)
                                . ', anos ' . (int)($benchmarkSync['benchmark_years'] ?? 0)
                                . ', alcances ' . (int)($benchmarkSync['benchmark_scopes'] ?? 0) . '.';
                            if ((bool)($benchmarkSync['benchmark_incremental'] ?? false)) {
                                $detail .= ' Modo incremental seguro (anexos procesados: '
                                    . (int)($benchmarkSync['benchmark_files_fetched'] ?? 0) . ').';
                            }
                            $benchErr = trim((string)($benchmarkSync['benchmark_errors'] ?? ''));
                            if ($benchErr !== '') $detail .= ' Nota: ' . $benchErr . '.';
                            $benchUrl = trim((string)($benchmarkSync['benchmark_last_url'] ?? ''));
                            if ($benchUrl !== '') $directUrl = $benchUrl;
                        }
                        registerMacroSyncAttempt(
                            $mysqli,
                            $indicator,
                            'refresh_all',
                            (bool)($sync['has_primary_scope_rows'] ?? ($sync['has_cartagena_rows'] ?? false)) ? 'ok' : 'warning',
                            $detail,
                            null,
                            $directUrl,
                            (string)($sync['latest_label'] ?? ''),
                            (int)($sync['inserted'] ?? 0),
                            (int)($sync['updated'] ?? 0),
                            (int)($sync['unchanged'] ?? 0)
                        );
                        $ok++;
                        continue;
                    }
                    if ($indicatorCode === 'ACCESIBILIDAD_VIVIENDA') {
                        $sync = syncAccessibilityHousingIndicator($mysqli, $indicator);
                        touchLatestIndicatorObserved($mysqli, (int)($indicator['id'] ?? 0), (string)($indicator['fuente_url'] ?? ''));
                        registerMacroSyncAttempt(
                            $mysqli,
                            $indicator,
                            'refresh_all',
                            (bool)($sync['has_new_period'] ?? false) ? 'ok' : 'warning',
                            'Actualizacion masiva: indice de accesibilidad.',
                            null,
                            resolveSyncDirectUrl($indicator, $sync),
                            (string)($sync['latest_label'] ?? ''),
                            (int)($sync['inserted'] ?? 0),
                            (int)($sync['updated'] ?? 0),
                            (int)($sync['unchanged'] ?? 0)
                        );
                        $ok++;
                        continue;
                    }
                    $derivedSpec = getDerivedIndicatorSyncSpec($indicatorCode);
                    if ($derivedSpec !== null) {
                        try {
                            $sync = syncDerivedIndicatorFromBase(
                                $mysqli,
                                $areaId,
                                $indicator,
                                (string)$derivedSpec['base_code'],
                                (string)$derivedSpec['mode']
                            );
                            touchLatestIndicatorObserved($mysqli, (int)($indicator['id'] ?? 0), (string)($sync['source_url_direct'] ?? ($indicator['fuente_url'] ?? '')));
                            $syncChanges = (int)($sync['inserted'] ?? 0) + (int)($sync['updated'] ?? 0);
                            registerMacroSyncAttempt(
                                $mysqli,
                                $indicator,
                                'refresh_all',
                                $syncChanges > 0 ? 'ok' : 'warning',
                                'Actualizacion masiva: indicador derivado.',
                                null,
                                resolveSyncDirectUrl($indicator, $sync),
                                (string)($sync['latest_label'] ?? ''),
                                (int)($sync['inserted'] ?? 0),
                                (int)($sync['updated'] ?? 0),
                                (int)($sync['unchanged'] ?? 0)
                            );
                            $ok++;
                            continue;
                        } catch (Throwable $eDerived) {
                            $derivedMsg = trim($eDerived->getMessage());
                            if (!isDerivedInsufficientDataMessage($derivedMsg)) {
                                throw $eDerived;
                            }
                            $baseCodeWarn = strtoupper(trim((string)$derivedSpec['base_code']));
                            $baseIndicatorWarn = fetchIndicatorByCode($mysqli, $areaId, $baseCodeWarn);
                            $baseUrlWarn = trim((string)($baseIndicatorWarn['fuente_url'] ?? ''));
                            $warn[] = (string)$indicator['codigo'] . ': base insuficiente (' . derivedIndicatorRequirementHint((string)$derivedSpec['mode']) . ')';
                            registerMacroSyncAttempt(
                                $mysqli,
                                $indicator,
                                'refresh_all',
                                'warning',
                                'Actualizacion masiva: derivado pendiente por base insuficiente.',
                                $derivedMsg,
                                $baseUrlWarn !== '' ? $baseUrlWarn : resolveSyncDirectUrl($indicator, []),
                                '',
                                0,
                                0,
                                0
                            );
                            $ok++;
                            continue;
                        }
                    }
                    if ($fuenteTipo === 'manual') {
                        registerMacroSyncAttempt(
                            $mysqli,
                            $indicator,
                            'refresh_all',
                            'warning',
                            'Indicador manual: no aplica sincronizacion automatica.',
                            null,
                            resolveSyncDirectUrl($indicator, []),
                            '',
                            0,
                            0,
                            0
                        );
                        continue;
                    }
                    if ($fuenteTipo === 'dane_pib_xlsx') {
                        $sync = syncDanePibSectorIndicator($mysqli, $indicator);
                        touchLatestIndicatorObserved($mysqli, (int)($indicator['id'] ?? 0), (string)($sync['xlsx_url'] ?? ($indicator['fuente_url'] ?? '')));
                        registerMacroSyncAttempt(
                            $mysqli,
                            $indicator,
                            'refresh_all',
                            (bool)($sync['has_new_period'] ?? false) ? 'ok' : 'warning',
                            'Actualizacion masiva: DANE PIB sectorial.',
                            null,
                            resolveSyncDirectUrl($indicator, $sync),
                            (string)($sync['latest_label'] ?? ''),
                            (int)($sync['inserted'] ?? 0),
                            (int)($sync['updated'] ?? 0),
                            (int)($sync['unchanged'] ?? 0)
                        );
                        $ok++;
                        continue;
                    }
                    if ($fuenteTipo === 'dane_ipvn_xlsx') {
                        $sync = syncDaneIpvnIndicator($mysqli, $indicator);
                        touchLatestIndicatorObserved($mysqli, (int)($indicator['id'] ?? 0), (string)($sync['xlsx_url'] ?? ($indicator['fuente_url'] ?? '')));
                        registerMacroSyncAttempt(
                            $mysqli,
                            $indicator,
                            'refresh_all',
                            (bool)($sync['has_new_period'] ?? false) ? 'ok' : 'warning',
                            'Actualizacion masiva: DANE IPVN.',
                            null,
                            resolveSyncDirectUrl($indicator, $sync),
                            (string)($sync['latest_label'] ?? ''),
                            (int)($sync['inserted'] ?? 0),
                            (int)($sync['updated'] ?? 0),
                            (int)($sync['unchanged'] ?? 0)
                        );
                        $ok++;
                        continue;
                    }
                    if ($fuenteTipo === 'dane_elic_xlsx') {
                        $sync = syncDaneElicLicenciasIndicator($mysqli, $indicator);
                        touchLatestIndicatorObserved($mysqli, (int)($indicator['id'] ?? 0), (string)($sync['xlsx_url'] ?? ($indicator['fuente_url'] ?? '')));
                        $detail = 'Actualizacion masiva: DANE ELIC.';
                        $cycleRows = (int)($sync['cycle_rows'] ?? 0);
                        if ($cycleRows > 0) {
                            $detail .= ' Ciclo 41/42/43 + proxy Cartagena: filas ' . $cycleRows
                                . ', anos ' . (int)($sync['cycle_years'] ?? 0) . '.';
                        }
                        $cycleErr = trim((string)($sync['cycle_errors'] ?? ''));
                        if ($cycleErr !== '') {
                            $detail .= ' Nota ciclo: ' . $cycleErr . '.';
                        }
                        registerMacroSyncAttempt(
                            $mysqli,
                            $indicator,
                            'refresh_all',
                            (bool)($sync['has_new_period'] ?? false) ? 'ok' : 'warning',
                            $detail,
                            null,
                            resolveSyncDirectUrl($indicator, $sync),
                            (string)($sync['latest_label'] ?? ''),
                            (int)($sync['inserted'] ?? 0),
                            (int)($sync['updated'] ?? 0),
                            (int)($sync['unchanged'] ?? 0)
                        );
                        $ok++;
                        continue;
                    }
                    if ($fuenteTipo === 'dane_icoced_xlsx') {
                        $sync = syncDaneIcocedIndicator($mysqli, $indicator);
                        touchLatestIndicatorObserved($mysqli, (int)($indicator['id'] ?? 0), (string)($sync['xlsx_url'] ?? ($indicator['fuente_url'] ?? '')));
                        $detail = 'Actualizacion masiva: DANE ICOCED.';
                        $componentText = trim((string)($sync['component_sync_text'] ?? ''));
                        if ($componentText !== '') {
                            $detail .= ' Capas: ' . $componentText . '.';
                        }
                        $benchRows = (int)($sync['benchmark_rows'] ?? 0);
                        if ($benchRows > 0) {
                            $detail .= ' Benchmark anual ciudades: filas ' . $benchRows
                                . ', anos ' . (int)($sync['benchmark_years'] ?? 0)
                                . ', alcances ' . (int)($sync['benchmark_scopes'] ?? 0) . '.';
                        }
                        $benchErr = trim((string)($sync['benchmark_errors'] ?? ''));
                        if ($benchErr !== '') {
                            $detail .= ' Nota: ' . $benchErr . '.';
                        }
                        registerMacroSyncAttempt(
                            $mysqli,
                            $indicator,
                            'refresh_all',
                            (bool)($sync['has_new_period'] ?? false) ? 'ok' : 'warning',
                            $detail,
                            null,
                            resolveSyncDirectUrl($indicator, $sync),
                            (string)($sync['latest_label'] ?? ''),
                            (int)($sync['inserted'] ?? 0),
                            (int)($sync['updated'] ?? 0),
                            (int)($sync['unchanged'] ?? 0)
                        );
                        $ok++;
                        continue;
                    }
                    if ($fuenteTipo === 'json') {
                        $sync = syncJsonIndicatorSeries($mysqli, $indicator);
                        touchLatestIndicatorObserved($mysqli, (int)($indicator['id'] ?? 0), (string)($indicator['fuente_url'] ?? ''));
                        $state = (bool)($sync['has_new_period'] ?? false) ? 'ok' : 'warning';
                        $detail = 'Actualizacion masiva: fuente JSON.';
                        $directUrl = resolveSyncDirectUrl($indicator, $sync);
                        if (isIpcCityBenchmarkCode($indicatorCode)) {
                            $bench = syncDaneIpcCityAnnualBenchmark($mysqli, $indicator, 8);
                            $detail .= ' Benchmark anual ciudades DANE: filas ' . (int)($bench['benchmark_rows'] ?? 0)
                                . ', anos ' . (int)($bench['benchmark_years'] ?? 0)
                                . ', alcances ' . (int)($bench['benchmark_scopes'] ?? 0) . '.';
                            $benchErr = trim((string)($bench['benchmark_errors'] ?? ''));
                            if ($benchErr !== '') {
                                $detail .= ' Nota: ' . $benchErr . '.';
                            }
                            if ((int)($bench['benchmark_rows'] ?? 0) <= 0) $state = 'warning';
                            $benchUrl = trim((string)($bench['benchmark_last_url'] ?? ''));
                            if ($benchUrl !== '') $directUrl = $benchUrl;
                        }
                        if ($indicatorCode === 'DESIGUALDAD_INGRESOS_CART') {
                            $bench = syncDanePmGiniCityAnnualBenchmark($mysqli, $indicator, 20);
                            $detail .= ' Benchmark Gini ciudades DANE: filas ' . (int)($bench['benchmark_rows'] ?? 0)
                                . ', anos ' . (int)($bench['benchmark_years'] ?? 0)
                                . ', alcances ' . (int)($bench['benchmark_scopes'] ?? 0) . '.';
                            $benchErr = trim((string)($bench['benchmark_errors'] ?? ''));
                            if ($benchErr !== '') {
                                $detail .= ' Nota: ' . $benchErr . '.';
                            }
                            if ((int)($bench['benchmark_rows'] ?? 0) <= 0) $state = 'warning';
                            if ((int)($bench['benchmark_rows'] ?? 0) > 0) $state = 'ok';
                            $benchUrl = trim((string)($bench['benchmark_last_url'] ?? ''));
                            if ($benchUrl !== '') $directUrl = $benchUrl;
                        }
                        registerMacroSyncAttempt(
                            $mysqli,
                            $indicator,
                            'refresh_all',
                            $state,
                            $detail,
                            null,
                            $directUrl,
                            (string)($sync['latest_label'] ?? ''),
                            (int)($sync['inserted'] ?? 0),
                            (int)($sync['updated'] ?? 0),
                            (int)($sync['unchanged'] ?? 0)
                        );
                        $ok++;
                        continue;
                    }
                    if ($fuenteTipo === 'fred_csv') {
                        if ($indicatorCode === 'RIESGO_PAIS') {
                            $sync = syncCountryRiskSpreadIndicator($mysqli, $indicator);
                        } else {
                            $sync = syncFredCsvIndicatorSeries($mysqli, $indicator);
                        }
                        touchLatestIndicatorObserved($mysqli, (int)($indicator['id'] ?? 0), (string)($indicator['fuente_url'] ?? ''));
                        $state = (bool)($sync['has_new_period'] ?? false) ? 'ok' : 'warning';
                        $detail = $indicatorCode === 'RIESGO_PAIS'
                            ? 'Actualizacion masiva: riesgo pais (proxy spread COL-US 10Y).'
                            : 'Actualizacion masiva: fuente CSV.';
                        $directUrl = resolveSyncDirectUrl($indicator, $sync);
                        if ($indicatorCode === 'INFLACION_IPC_TRIM') {
                            $ipcIndexInd = fetchIndicatorByCode($mysqli, (int)$areaId, 'IPC_INDICE_TRIM');
                            if (is_array($ipcIndexInd) && (string)($ipcIndexInd['fuente_tipo'] ?? '') === 'fred_csv') {
                                try {
                                    $syncIdx = syncFredCsvIndicatorSeries($mysqli, $ipcIndexInd);
                                    touchLatestIndicatorObserved($mysqli, (int)($ipcIndexInd['id'] ?? 0), (string)($ipcIndexInd['fuente_url'] ?? ''));
                                    $detail .= ' Base indice IPC actualizada: ultimo '
                                        . (string)($syncIdx['latest_label'] ?? 'N/D')
                                        . ', nuevos ' . (int)($syncIdx['inserted'] ?? 0)
                                        . ', actualizados ' . (int)($syncIdx['updated'] ?? 0) . '.';
                                } catch (Throwable $eIdx) {
                                    $detail .= ' Nota indice IPC: ' . trim($eIdx->getMessage()) . '.';
                                }
                            }
                        }
                        if (isIpcCityBenchmarkCode($indicatorCode)) {
                            $bench = syncDaneIpcCityAnnualBenchmark($mysqli, $indicator, 8);
                            $detail .= ' Benchmark anual ciudades DANE: filas ' . (int)($bench['benchmark_rows'] ?? 0)
                                . ', anos ' . (int)($bench['benchmark_years'] ?? 0)
                                . ', alcances ' . (int)($bench['benchmark_scopes'] ?? 0) . '.';
                            $benchErr = trim((string)($bench['benchmark_errors'] ?? ''));
                            if ($benchErr !== '') {
                                $detail .= ' Nota: ' . $benchErr . '.';
                            }
                            if ((int)($bench['benchmark_rows'] ?? 0) <= 0) $state = 'warning';
                            $benchUrl = trim((string)($bench['benchmark_last_url'] ?? ''));
                            if ($benchUrl !== '') $directUrl = $benchUrl;
                        }
                        registerMacroSyncAttempt(
                            $mysqli,
                            $indicator,
                            'refresh_all',
                            $state,
                            $detail,
                            null,
                            $directUrl,
                            (string)($sync['latest_label'] ?? ''),
                            (int)($sync['inserted'] ?? 0),
                            (int)($sync['updated'] ?? 0),
                            (int)($sync['unchanged'] ?? 0)
                        );
                        $ok++;
                        continue;
                    }
                    if ($fuenteTipo === 'banrep_dataserie') {
                        $sync = syncBanrepDataSerieIndicator($mysqli, $indicator);
                        touchLatestIndicatorObserved($mysqli, (int)($indicator['id'] ?? 0), (string)($indicator['fuente_url'] ?? ''));
                        registerMacroSyncAttempt(
                            $mysqli,
                            $indicator,
                            'refresh_all',
                            (bool)($sync['has_new_period'] ?? false) ? 'ok' : 'warning',
                            'Actualizacion masiva: BanRep DataSerie.',
                            null,
                            resolveSyncDirectUrl($indicator, $sync),
                            (string)($sync['latest_label'] ?? ''),
                            (int)($sync['inserted'] ?? 0),
                            (int)($sync['updated'] ?? 0),
                            (int)($sync['unchanged'] ?? 0)
                        );
                        $ok++;
                        continue;
                    }
                    $auto = extractAutoValue($indicator);
                    $periodicity = (string)($indicator['periodicidad'] ?? 'mensual');
                    [$year, $month, $quarter] = parsePeriodGuess($periodicity, (string)($auto['period'] ?? ''), (string)($auto['date'] ?? ''));
                    $value = (float)$auto['value'];
                    upsertMacroValue(
                        $mysqli,
                        (int)$indicator['id'],
                        $periodicity,
                        $year,
                        $month,
                        $quarter,
                        $value,
                        is_string($auto['date'] ?? null) ? (string)$auto['date'] : null,
                        trim((string)($indicator['fuente_url'] ?? '')),
                        'Actualizacion automatica lote',
                        'Actualizado desde fuente web'
                    );
                    registerMacroSyncAttempt(
                        $mysqli,
                        $indicator,
                        'refresh_all',
                        'ok',
                        'Actualizacion masiva extractiva.',
                        null,
                        resolveSyncDirectUrl($indicator, []),
                        periodLabel($year, $month, $quarter, $periodicity),
                        0,
                        1,
                        0
                    );
                    $ok++;
                } catch (Throwable $e) {
                    $err[] = (string)$indicator['codigo'] . ': ' . $e->getMessage();
                    registerMacroSyncAttempt(
                        $mysqli,
                        $indicator,
                        'refresh_all',
                        'error',
                        'Error en sincronizacion masiva.',
                        $e->getMessage(),
                        resolveSyncDirectUrl($indicator, []),
                        '',
                        0,
                        0,
                        0
                    );
                }
            }
            $text = 'Actualizacion masiva finalizada. Exitos: ' . $ok . '.';
            if (count($err) > 0) $text .= ' Errores: ' . count($err) . '. ' . implode(' | ', array_slice($err, 0, 3));
            if (count($warn) > 0) $text .= ' Advertencias: ' . count($warn) . '. ' . implode(' | ', array_slice($warn, 0, 3));
            $_SESSION['macro_flash'] = ['type' => (count($err) > 0 || count($warn) > 0) ? 'warning' : 'success', 'text' => $text];
        }
    } catch (Throwable $e) {
        if ($action === 'refresh_indicator') {
            $indicatorIdErr = (int)pv('indicator_id');
            if ($indicatorIdErr > 0) {
                $indicatorErr = fetchIndicatorById($mysqli, $indicatorIdErr, $areaId);
                if (is_array($indicatorErr)) {
                    registerMacroSyncAttempt(
                        $mysqli,
                        $indicatorErr,
                        'refresh_indicator',
                        'error',
                        'Error en sincronizacion individual.',
                        $e->getMessage(),
                        resolveSyncDirectUrl($indicatorErr, []),
                        '',
                        0,
                        0,
                        0
                    );
                }
            }
        }
        $_SESSION['macro_flash'] = ['type' => 'danger', 'text' => $e->getMessage()];
    }
    releaseRuntimeLock($runtimeLock);
    $qs = 'macro_contexto.php?area_id=' . urlencode((string)$areaId);
    if ($isAreaLocked) $qs .= '&lock_area=1';
    if ($focusIndicatorAfter > 0) $qs .= '&indicator_id=' . urlencode((string)$focusIndicatorAfter);
    if ($toolsMode === 'directivo') $qs .= '&tools_mode=directivo';
    if ($showTechTools) $qs .= '&modo_tecnico=1';
    if ($macroSafeMode) $qs .= '&safe=1';
    if ($creditosTabRaw !== '') $qs .= '&creditos_tab=' . urlencode($creditosTab);
    header('Location: ' . $qs);
    exit;
}

$indicators = [];
$stIndicators = $mysqli->prepare('SELECT * FROM macro_indicadores WHERE area_id=? AND activo=1 ORDER BY orden_vis, nombre');
$stIndicators->bind_param('i', $areaId);
$stIndicators->execute();
$indicators = $stIndicators->get_result()->fetch_all(MYSQLI_ASSOC);
$stIndicators->close();
if ($isMacroAreaContext && qv('auto_seed') === '1') {
    // Evita reprocesar seed en cada carga (reduce CPU/DB y previene 503 en hosting compartido).
    $seedSessionFlag = 'macro_ctx_seed_area_' . (string)$areaId . '_done_v10';
    $hasCoreCatalog =
        count($indicators) >= 20
        && findIndicatorIdByCode($indicators, 'PIB_CONS_INMO') > 0
        && findIndicatorIdByCode($indicators, 'IPVN') > 0
        && findIndicatorIdByCode($indicators, 'ACCESIBILIDAD_VIVIENDA') > 0
        && findIndicatorIdByCode($indicators, 'HERRAMIENTAS_MACRO') > 0
        && findIndicatorIdByCode($indicators, 'PIB_NOMINAL_USD_COL') > 0
        && findIndicatorIdByCode($indicators, 'ICC_CONSUMIDOR') > 0
        && findIndicatorIdByCode($indicators, 'TASA_DESEMPLEO') > 0
        && findIndicatorIdByCode($indicators, 'RIESGO_PAIS') > 0
        && findIndicatorIdByCode($indicators, 'REMESAS_RECIBIDAS_COL') > 0
        && findIndicatorIdByCode($indicators, 'REMESAS_VALOR_USD_COL') > 0
        && findIndicatorIdByCode($indicators, 'IED_NETA_COL') > 0
        && findIndicatorSourceTypeByCode($indicators, 'PIB_NOMINAL_USD_COL') === 'json'
        && findIndicatorSourceTypeByCode($indicators, 'ICC_CONSUMIDOR') === 'fred_csv'
        && findIndicatorSourceTypeByCode($indicators, 'TASA_DESEMPLEO') === 'fred_csv'
        && findIndicatorSourceTypeByCode($indicators, 'RIESGO_PAIS') === 'fred_csv'
        && findIndicatorSourceTypeByCode($indicators, 'REMESAS_RECIBIDAS_COL') === 'json'
        && findIndicatorSourceTypeByCode($indicators, 'REMESAS_VALOR_USD_COL') === 'json'
        && findIndicatorSourceTypeByCode($indicators, 'IED_NETA_COL') === 'json';
    if (!isset($_SESSION[$seedSessionFlag]) || $_SESSION[$seedSessionFlag] !== 1) {
        if (!$hasCoreCatalog) {
            try {
                seedAreaTwoIndicators($mysqli, $areaId);
            } catch (Throwable $e) {
                $_SESSION['macro_flash'] = [
                    'type' => 'warning',
                    'text' => 'No se pudo aplicar por completo la base sugerida: ' . $e->getMessage(),
                ];
            }
            $stIndicators = $mysqli->prepare('SELECT * FROM macro_indicadores WHERE area_id=? AND activo=1 ORDER BY orden_vis, nombre');
            $stIndicators->bind_param('i', $areaId);
            $stIndicators->execute();
            $indicators = $stIndicators->get_result()->fetch_all(MYSQLI_ASSOC);
            $stIndicators->close();
        }
        $_SESSION[$seedSessionFlag] = 1;
    }
}
if ($isMacroAreaContext) {
    // Salvaguarda: si faltan indicadores macro clave recientes, los reinyecta sin requerir query string.
    $mustHaveCodes = ['REMESAS_RECIBIDAS_COL', 'REMESAS_VALOR_USD_COL', 'IED_NETA_COL', 'PIB_NOMINAL_USD_COL'];
    $missingAny = false;
    foreach ($mustHaveCodes as $mustCode) {
        if (findIndicatorIdByCode($indicators, $mustCode) <= 0) {
            $missingAny = true;
            break;
        }
    }
    $needsRemesasNameRefresh = false;
    foreach ($indicators as $indRow) {
        $codeRow = strtoupper(trim((string)($indRow['codigo'] ?? '')));
        if ($codeRow !== 'REMESAS_RECIBIDAS_COL') continue;
        $nameRow = trim((string)($indRow['nombre'] ?? ''));
        if ($nameRow !== 'Remesas recibidas en Colombia (% PIB)') {
            $needsRemesasNameRefresh = true;
        }
        break;
    }
    if ($missingAny || $needsRemesasNameRefresh) {
        try {
            seedAreaTwoIndicators($mysqli, $areaId);
            $stIndicators = $mysqli->prepare('SELECT * FROM macro_indicadores WHERE area_id=? AND activo=1 ORDER BY orden_vis, nombre');
            $stIndicators->bind_param('i', $areaId);
            $stIndicators->execute();
            $indicators = $stIndicators->get_result()->fetch_all(MYSQLI_ASSOC);
            $stIndicators->close();
        } catch (Throwable $e) {
            // Evita bloquear la vista: conserva el catalogo disponible aunque no pueda resembrar.
        }
    }
}
$pibConsIndicatorId = $isMacroAreaContext ? findIndicatorIdByCode($indicators, 'PIB_CONS_INMO') : 0;
$pibTotalIndicatorId = $isMacroAreaContext ? findIndicatorIdByCode($indicators, 'PIB_TOTAL_REAL') : 0;
$inflacionTrimIndicatorId = $isMacroAreaContext ? findIndicatorIdByCode($indicators, 'INFLACION_IPC_TRIM') : 0;
$ipcIndiceTrimIndicatorId = $isMacroAreaContext ? findIndicatorIdByCode($indicators, 'IPC_INDICE_TRIM') : 0;
$tasaBanrepIndicatorId = $isMacroAreaContext ? findIndicatorIdByCode($indicators, 'TASA_BANREP') : 0;
$preferredRemesasAbsoluteId = 0;
if ($isMacroAreaContext) {
    $preferredRemesasAbsolute = findIndicatorInCatalogByCodesOrDetector($indicators, ['REMESAS_VALOR_USD_COL'], 'indicatorLooksLikeRemesasAbsolute');
    $preferredRemesasAbsoluteId = (int)($preferredRemesasAbsolute['id'] ?? 0);
}
$indicatorIndexGroups = [];
foreach ($indicators as $ind) {
    if (
        $isMacroAreaContext
        && $preferredRemesasAbsoluteId > 0
        && indicatorLooksLikeRemesasAbsolute($ind)
        && (int)($ind['id'] ?? 0) !== $preferredRemesasAbsoluteId
    ) {
        continue;
    }
    if (!shouldShowIndicatorInAreaIndex((int)$areaId, $ind)) continue;
    $cat = trim((string)($ind['categoria'] ?? ''));
    if ($cat === '') $cat = 'Sin categoria';
    if (!isset($indicatorIndexGroups[$cat])) $indicatorIndexGroups[$cat] = [];
    $indicatorIndexGroups[$cat][] = $ind;
}

$latestByIndicator = [];
$indicatorIds = [];
foreach ($indicators as $ind) {
    $sid = (int)($ind['id'] ?? 0);
    if ($sid > 0) $indicatorIds[] = $sid;
}
$latestByIndicator = latestValueRowsByIndicatorIds($mysqli, $indicatorIds);
$accessibilitySubIndicators = [];
if ($isMacroAreaContext) {
    $accessSubCodes = [
        'DESIGUALDAD_INGRESOS_CART',
        'DEFICIT_HABITACIONAL_CART',
        'SATISFACCION_VIVIENDA_CART',
        'VENTAS_VIVIENDAS_CART',
    ];
    foreach ($accessSubCodes as $subCode) {
        $subId = findIndicatorIdByCode($indicators, $subCode);
        if ($subId <= 0) continue;
        foreach ($indicators as $ind) {
            if ((int)($ind['id'] ?? 0) !== $subId) continue;
            $accessibilitySubIndicators[] = [
                'id' => $subId,
                'codigo' => (string)($ind['codigo'] ?? ''),
                'nombre' => (string)($ind['nombre'] ?? ''),
                'unidad' => (string)($ind['unidad'] ?? ''),
                'latest' => $latestByIndicator[$subId] ?? null,
            ];
            break;
        }
    }
}

$indicatorId = (int)(qv('indicator_id') !== '' ? qv('indicator_id') : 0);
if ($indicatorId <= 0 && $isMacroAreaContext) {
    $pibId = findIndicatorIdByCode($indicators, 'PIB_CONS_INMO');
    if ($pibId > 0) $indicatorId = $pibId;
}
if ($indicatorId <= 0 && count($indicators) > 0) {
    $indicatorId = (int)$indicators[0]['id'];
}
$focusIndicator = null;
foreach ($indicators as $ind) {
    if ((int)$ind['id'] === $indicatorId) {
        $focusIndicator = $ind;
        break;
    }
}
if ($focusIndicator === null && count($indicators) > 0) {
    $focusIndicator = $indicators[0];
    $indicatorId = (int)$focusIndicator['id'];
}

$seriesRowsDesc = [];
$seriesRowsAsc = [];
$seriesWindow = [];
$projectionRows = [];
$focusPeriodicity = 'mensual';
$focusUnit = '';
$focusCode = '';
$outlierHiddenCount = 0;
$execTexts = ['definicion' => '', 'incidencia' => ''];
$latestValue = null;
$latestLabel = 'N/D';
$previousValue = null;
$changeVsPrev = null;
$avgRecent = null;
$avgPrevWindow = null;
$trendDelta = null;
$trendLabel = 'Sin tendencia';
$trendTone = 'secondary';
$behaviorRows = [];
$focusAcademicNotes = [];
$focusAcademicExecutive = [
    'que_mide' => '',
    'lectura' => '',
    'regla' => '',
    'alert_tone' => 'secondary',
    'alert_title' => 'Sin dato',
    'alert_text' => '',
];
$compareAcademicNotes = [];
$latestObservedAt = '';
$latestDataUpdatedLabel = 'N/D';
$latestSourceUrl = '';
$latestSourceDetail = '';
$freshnessNote = '';
$showIpcInflationAcademy = false;
$showAccessibilityMethodBlock = false;
$accessibilityMethodData = null;
$showActionSemaforo = false;
$actionSemaforoData = null;
$showMacroStrategicSummary = false;
$macroStrategicSummary = null;
$showExternalFlowBlock = false;
$externalFlowRows = [];
$externalFlowRemesasCityRows = [];
$externalFlowRemesasCityYear = 0;
$externalFlowRemesasCitySourceCode = '';
$externalFlowRemesasCityIsPercent = false;
$showHerramientasSection = false;
$isHerramientasIndicator = false;
$herramientasData = null;
$showRealEstateAnnualBlock = false;
$annualRollingRows = [];
$annualYearRows = [];
$annualRollingLabels = [];
$annualRollingValues = [];
$annualYearLabels = [];
$annualYearValues = [];
$annualRollingYMin = null;
$annualRollingYMax = null;
$annualYearYMin = null;
$annualYearYMax = null;
$annualRollingTitle = 'Variacion Anual Acumulada (4 trimestres)';
$annualRollingFormula = 'Cada punto acumula los ultimos 4 trimestres consecutivos: (1+t1) x (1+t2) x (1+t3) x (1+t4) - 1.';
$annualRollingUse = 'Uso gerencial: permite ver la trayectoria anual sin perder la frecuencia trimestral del indicador.';
$annualYearTitle = 'Cierre Anual (ultimo trimestre de cada ano)';
$annualYearIntro = 'Resumen anual para comparar anos completos en una sola vista ejecutiva.';
$annualYearFoot = 'Nota academica: estos dos graficos se derivan del historico trimestral oficial del indicador seleccionado.';
$annualRollingUnit = '% anual (4T)';
$annualYearUnit = '% anual';
$showIpcLongTermBlock = false;
$ipcLongTermTitle = 'IPC variacion anual de largo plazo';
$ipcLongTermIntro = '';
$ipcLongTermLabels = [];
$ipcLongTermValues = [];
$ipcLongTermYMin = null;
$ipcLongTermYMax = null;
$ipcLongTermYears = 20;
$showIpcBase100Block = false;
$ipcBase100Title = 'IPC acumulado (base 100)';
$ipcBase100Intro = '';
$ipcBase100Labels = [];
$ipcBase100Series = [];
$ipcBase100YMin = null;
$ipcBase100YMax = null;
$ipcBase100Guide = [];
$showLicenciasBlock = false;
$licCartagenaAnnualRows = [];
$licAnnualLabels = [];
$licAnnualTotalM2 = [];
$licAnnualObjNuevoM2 = [];
$licAnnualObjModM2 = [];
$showLicenciasAnnual123 = false;
$showLicenciasAnnualNatCart = false;
$licAnnualNatCartLabels = [];
$licAnnualNatValues = [];
$licAnnualCartValues = [];
$licAnnualNatCartYMin = null;
$licAnnualNatCartYMax = null;
$licAnnualYoYLabels = [];
$licAnnualYoYValues = [];
$licAnnualCloseLabels = [];
$licAnnualCloseValues = [];
$licAnnualYoYYMin = null;
$licAnnualYoYYMax = null;
$licAnnualCloseYMin = null;
$licAnnualCloseYMax = null;
$licBenchmarkLabels = [];
$licBenchmarkSeries = [];
$licBenchmarkYMin = null;
$licBenchmarkYMax = null;
$licTramiteYMin = null;
$licTramiteYMax = null;
$showLicenciasCycleBlock = false;
$licCycleNatLabels = [];
$licCycleNatSeries = [];
$licCycleNatYMin = null;
$licCycleNatYMax = null;
$licCycleProxyLabels = [];
$licCycleProxySeries = [];
$licCycleProxyYMin = null;
$licCycleProxyYMax = null;
$licCycleQualityRows = [];
$licCycleSemaforoLabel = 'Sin dato';
$licCycleSemaforoTone = 'secondary';
$licCycleSemaforoDetail = 'No hay datos suficientes para evaluar alineacion de ciclo.';
$licCycleSemaforoYear = null;
$licCycleSemaforoGap = null;
$showAccessBenchmarkBlock = false;
$accessBenchmarkRowsDesc = [];
$accessCartagenaAnnualRows = [];
$accessPrimaryScopeCode = 'CARTAGENA';
$accessPrimaryScopeName = 'Cartagena';
$accessBenchmarkSubtitle = 'Cartagena vs ciudades benchmark y Bolivar total';
$accessBenchmarkLabels = [];
$accessBenchmarkSeries = [];
$accessBenchmarkYMin = null;
$accessBenchmarkYMax = null;
$accessBenchmarkMissingScopes = [];
$showIcocedLayersBlock = false;
$icocedLayerLabels = [];
$icocedLayerSeries = [];
$icocedLayerYMin = null;
$icocedLayerYMax = null;
$showIcocedUnifiedBlock = false;
$icocedUnifiedLabels = [];
$icocedUnifiedSeries = [];
$icocedUnifiedYMin = null;
$icocedUnifiedYMax = null;
$icocedUnifiedMissingSeries = [];
$icocedUnifiedCurrentYearLabel = '';
$icocedUnifiedCurrentYearIsPartial = false;
$showIcocedCityBarBlock = false;
$icocedCityBarLabels = [];
$icocedCityBarSeries = [];
$icocedCityBarYMin = null;
$icocedCityBarYMax = null;
$icocedCityBarMissingSeries = [];
$showGiniAcademicBlock = false;
$giniLatestOfficialYear = null;
$giniPendingYears = [];
$giniPendingYearsText = 'N/D';
$giniClosedYearReference = (int)date('Y') - 1;
$giniCurrentYear = (int)date('Y');
$giniPublicationLagYears = null;
$showCreditosMasterBlock = false;
$creditosSemaforoRows = [];
$creditosSemaforoGlobal = ['tone' => 'secondary', 'label' => 'Sin dato', 'score' => null];
$creditosCityCoverage = [
    'desembolsos' => false,
    'cartera' => false,
    'crecimiento' => false,
    'morosidad' => false,
    'tasa' => false,
];
$creditosCarteraLabels = [];
$creditosCarteraValues = [];
$creditosCarteraYMin = null;
$creditosCarteraYMax = null;
$creditosCrecLabels = [];
$creditosCrecValues = [];
$creditosCrecYMin = null;
$creditosCrecYMax = null;
$creditosMoraLabels = [];
$creditosMoraValues = [];
$creditosMoraYMin = null;
$creditosMoraYMax = null;
$creditosTasaLabels = [];
$creditosTasaValues = [];
$creditosTasaYMin = null;
$creditosTasaYMax = null;
if ($focusIndicator !== null) {
    $seriesFetchLimit = $macroSafeMode ? 96 : 240;
    $stS = $mysqli->prepare('SELECT * FROM macro_indicadores_valores WHERE indicador_id=? ORDER BY periodo_orden DESC, id DESC LIMIT ' . (int)$seriesFetchLimit);
    $stS->bind_param('i', $indicatorId);
    $stS->execute();
    $seriesRowsDesc = $stS->get_result()->fetch_all(MYSQLI_ASSOC);
    $stS->close();
    $focusPeriodicity = (string)($focusIndicator['periodicidad'] ?? 'mensual');
    $focusUnit = (string)($focusIndicator['unidad'] ?? '');
    $focusCode = (string)($focusIndicator['codigo'] ?? '');
    $enableAutoRepairOnLoad = false;
    if (
        $enableAutoRepairOnLoad
        &&
        strtoupper($focusCode) === 'PIB_CONS_INMO'
        && (string)($focusIndicator['fuente_tipo'] ?? '') === 'dane_pib_xlsx'
        && qv('auto_fix') !== '1'
        && $_SERVER['REQUEST_METHOD'] !== 'POST'
    ) {
        $validQuarterPoints = 0;
        $cutYear = (int)date('Y') - 10;
        foreach ($seriesRowsDesc as $r) {
            $y = (int)($r['periodo_anio'] ?? 0);
            $q = (int)($r['periodo_trimestre'] ?? 0);
            if ($y >= $cutYear && $q >= 1 && $q <= 4) $validQuarterPoints++;
        }
        if ($validQuarterPoints < 24) {
            try {
                $sync = syncDanePibSectorIndicator($mysqli, $focusIndicator);
                $_SESSION['macro_flash'] = [
                    'type' => 'info',
                    'text' => 'Se reconstruyo automaticamente la serie trimestral PIB de construccion/inmobiliario desde DANE. Ultimo periodo: ' . (string)($sync['latest_label'] ?? 'N/D') . '.',
                ];
            } catch (Throwable $e) {
                $_SESSION['macro_flash'] = [
                    'type' => 'warning',
                    'text' => 'No se pudo reconstruir automaticamente la serie PIB trimestral: ' . $e->getMessage(),
                ];
            }
            $qs = 'macro_contexto.php?area_id=' . urlencode((string)$areaId) . '&indicator_id=' . urlencode((string)$indicatorId) . '&auto_fix=1';
            if ($isAreaLocked) $qs .= '&lock_area=1';
            if ($showTechTools) $qs .= '&modo_tecnico=1';
            header('Location: ' . $qs);
            exit;
        }
    }
    if (
        $enableAutoRepairOnLoad
        &&
        strtoupper($focusCode) === 'IPVN'
        && (string)($focusIndicator['fuente_tipo'] ?? '') === 'dane_ipvn_xlsx'
        && qv('auto_fix') !== '1'
        && $_SERVER['REQUEST_METHOD'] !== 'POST'
    ) {
        $validQuarterPoints = 0;
        $cutYear = (int)date('Y') - 10;
        foreach ($seriesRowsDesc as $r) {
            $y = (int)($r['periodo_anio'] ?? 0);
            $q = (int)($r['periodo_trimestre'] ?? 0);
            if ($y >= $cutYear && $q >= 1 && $q <= 4) $validQuarterPoints++;
        }
        if ($validQuarterPoints < 24) {
            try {
                $sync = syncDaneIpvnIndicator($mysqli, $focusIndicator);
                $_SESSION['macro_flash'] = [
                    'type' => 'info',
                    'text' => 'Se reconstruyo automaticamente la serie trimestral IPVN desde DANE. Ultimo periodo: ' . (string)($sync['latest_label'] ?? 'N/D') . '.',
                ];
            } catch (Throwable $e) {
                $_SESSION['macro_flash'] = [
                    'type' => 'warning',
                    'text' => 'No se pudo reconstruir automaticamente la serie IPVN trimestral: ' . $e->getMessage(),
                ];
            }
            $qs = 'macro_contexto.php?area_id=' . urlencode((string)$areaId) . '&indicator_id=' . urlencode((string)$indicatorId) . '&auto_fix=1';
            if ($isAreaLocked) $qs .= '&lock_area=1';
            if ($showTechTools) $qs .= '&modo_tecnico=1';
            header('Location: ' . $qs);
            exit;
        }
    }
    if (
        $enableAutoRepairOnLoad
        &&
        strtoupper($focusCode) === 'IPVU'
        && (string)($focusIndicator['fuente_tipo'] ?? '') === 'banrep_dataserie'
        && qv('auto_fix') !== '1'
        && $_SERVER['REQUEST_METHOD'] !== 'POST'
    ) {
        $validQuarterPoints = 0;
        $cutYear = (int)date('Y') - 10;
        foreach ($seriesRowsDesc as $r) {
            $y = (int)($r['periodo_anio'] ?? 0);
            $q = (int)($r['periodo_trimestre'] ?? 0);
            if ($y >= $cutYear && $q >= 1 && $q <= 4) $validQuarterPoints++;
        }
        if ($validQuarterPoints < 24) {
            try {
                $sync = syncBanrepDataSerieIndicator($mysqli, $focusIndicator);
                $_SESSION['macro_flash'] = [
                    'type' => 'info',
                    'text' => 'Se reconstruyo automaticamente la serie trimestral IPVU desde BanRep. Ultimo periodo: ' . (string)($sync['latest_label'] ?? 'N/D') . '.',
                ];
            } catch (Throwable $e) {
                $_SESSION['macro_flash'] = [
                    'type' => 'warning',
                    'text' => 'No se pudo reconstruir automaticamente la serie IPVU trimestral: ' . $e->getMessage(),
                ];
            }
            $qs = 'macro_contexto.php?area_id=' . urlencode((string)$areaId) . '&indicator_id=' . urlencode((string)$indicatorId) . '&auto_fix=1';
            if ($isAreaLocked) $qs .= '&lock_area=1';
            if ($showTechTools) $qs .= '&modo_tecnico=1';
            header('Location: ' . $qs);
            exit;
        }
    }
    // Libera el lock de sesion en lecturas GET para evitar bloqueos entre pestanas.
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' && session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $seriesRowsAsc = array_reverse($seriesRowsDesc);
    foreach ($seriesRowsAsc as &$sr) {
        $sr['periodo_label'] = periodLabel((int)$sr['periodo_anio'], isset($sr['periodo_mes']) ? (int)$sr['periodo_mes'] : null, isset($sr['periodo_trimestre']) ? (int)$sr['periodo_trimestre'] : null, $focusPeriodicity);
    }
    unset($sr);

    $seriesWindow = selectHistoryWindow($seriesRowsAsc, $focusPeriodicity, $focusCode);
    $projectionRows = buildProjection($seriesWindow, $focusPeriodicity, $focusPeriodicity === 'anual' ? 2 : 4, $focusUnit);
    $execTexts = indicatorExecutiveTexts((string)($focusIndicator['codigo'] ?? ''), (string)($focusIndicator['nombre'] ?? ''));

    $nW = count($seriesWindow);
    if ($nW > 0) {
        $last = $seriesWindow[$nW - 1];
        $latestValue = (float)($last['valor'] ?? 0.0);
        $latestLabel = (string)($last['periodo_label'] ?? 'N/D');
        $latestObservedAt = trim((string)($last['observado_en'] ?? ''));
        if ($latestObservedAt !== '') {
            $tsObs = strtotime($latestObservedAt);
            $latestDataUpdatedLabel = $tsObs !== false
                ? date('Y-m-d H:i', $tsObs)
                : (string)$latestObservedAt;
        } else {
            $rawRef = trim((string)($last['fecha_referencia'] ?? ''));
            if ($rawRef !== '') {
                $tsRef = strtotime($rawRef);
                $latestDataUpdatedLabel = $tsRef !== false
                    ? date('Y-m-d', $tsRef)
                    : substr($rawRef, 0, 10);
            }
        }
        $latestSourceUrl = trim((string)($last['fuente_url'] ?? ''));
        $latestSourceDetail = trim((string)($last['fuente_detalle'] ?? ''));
        $latestOrderValue = periodOrder(
            (int)($last['periodo_anio'] ?? 0),
            isset($last['periodo_mes']) ? (int)$last['periodo_mes'] : null,
            isset($last['periodo_trimestre']) ? (int)$last['periodo_trimestre'] : null,
            $focusPeriodicity
        );
        $expectedMeta = expectedClosedPeriod($focusPeriodicity);
        $expectedOrder = (int)($expectedMeta['order'] ?? 0);
        $isBanrepDecisionSeries = strtoupper($focusCode) === 'TASA_BANREP'
            && (string)($focusIndicator['fuente_tipo'] ?? '') === 'banrep_dataserie';
        if (!$isBanrepDecisionSeries && $expectedOrder > 0 && $latestOrderValue < $expectedOrder) {
            $freshnessNote = 'No aparece ' . (string)($expectedMeta['label'] ?? '') . ' en historico porque la fuente oficial aun no publica ese cierre. Ultimo periodo disponible: ' . $latestLabel . '.';
            if (
                strtoupper(trim((string)$focusCode)) === 'INFLACION_IPC_TRIM'
                && (string)($focusIndicator['fuente_tipo'] ?? '') === 'fred_csv'
            ) {
                $freshnessNote .= ' Validacion tecnica: FRED/OECD para esta serie trimestral actualmente reporta hasta ' . $latestLabel . '.';
            }
        } elseif ($isBanrepDecisionSeries) {
            $freshnessNote = 'En tasa BanRep, el historico refleja periodos con decision/cambio observable de politica monetaria. Si no hay cambio, puede no aparecer un periodo nuevo.';
        }
        if ($nW >= 2) {
            $prev = $seriesWindow[$nW - 2];
            $previousValue = (float)($prev['valor'] ?? 0.0);
            $changeVsPrev = $latestValue - $previousValue;
        }
        $vals = array_map(static fn(array $r): float => (float)($r['valor'] ?? 0.0), $seriesWindow);
        $recentSlice = array_slice($vals, -4);
        if (count($recentSlice) > 0) $avgRecent = array_sum($recentSlice) / count($recentSlice);
        if (count($vals) >= 8) {
            $prevSlice = array_slice($vals, -8, 4);
            if (count($prevSlice) > 0) $avgPrevWindow = array_sum($prevSlice) / count($prevSlice);
        }
        if ($avgRecent !== null && $avgPrevWindow !== null) {
            $trendDelta = $avgRecent - $avgPrevWindow;
        } elseif ($changeVsPrev !== null) {
            $trendDelta = $changeVsPrev;
        }
        $trendLabel = classifyTrend($trendDelta, $avgRecent);
        $trendTone = $trendLabel === 'Acelerando' ? 'success' : ($trendLabel === 'Desacelerando' ? 'danger' : 'secondary');
    }

    $recentDesc = array_reverse(array_slice($seriesWindow, -8));
    for ($i = 0; $i < count($recentDesc); $i++) {
        $cur = $recentDesc[$i];
        $older = $recentDesc[$i + 1] ?? null;
        $delta = null;
        if (is_array($older)) {
            $delta = (float)($cur['valor'] ?? 0.0) - (float)($older['valor'] ?? 0.0);
        }
    $behaviorRows[] = [
            'periodo' => (string)($cur['periodo_label'] ?? ''),
            'valor' => (float)($cur['valor'] ?? 0.0),
            'delta' => $delta,
        ];
    }
    $focusAcademicNotes = academicChartNotes($focusCode, $focusPeriodicity, $focusUnit, $latestValue);
    $focusAcademicExecutive = indicatorAcademicExecutiveSummary(
        $focusCode,
        $focusPeriodicity,
        $focusUnit,
        $latestValue,
        $changeVsPrev,
        $avgRecent
    );
    $focusCodeUpper = strtoupper(trim($focusCode));
    $isHerramientasIndicator = ($focusCodeUpper === 'HERRAMIENTAS_MACRO');
    $showIpcInflationAcademy = in_array($focusCodeUpper, ['INFLACION_IPC_TRIM', 'INFLACION_IPC', 'IPC_INDICE_TRIM'], true);
    if ($focusCodeUpper === 'DESIGUALDAD_INGRESOS_CART') {
        $showGiniAcademicBlock = true;
        $latestOfficialYear = 0;
        foreach ($seriesRowsAsc as $srYear) {
            $yy = (int)($srYear['periodo_anio'] ?? 0);
            $vv = parseFloatLoose((string)($srYear['valor'] ?? ''));
            if ($yy <= 0 || $vv === null || !is_finite((float)$vv)) continue;
            $latestOfficialYear = max($latestOfficialYear, $yy);
        }
        if ($latestOfficialYear > 0) {
            $giniLatestOfficialYear = $latestOfficialYear;
            if ($giniClosedYearReference > $latestOfficialYear) {
                for ($yy = $latestOfficialYear + 1; $yy <= $giniClosedYearReference; $yy++) {
                    $giniPendingYears[] = (int)$yy;
                }
            }
            $giniPublicationLagYears = max(0, $giniClosedYearReference - $latestOfficialYear);
        }
        if (count($giniPendingYears) > 0) {
            $giniPendingYearsText = implode(', ', array_map(static fn(int $y): string => (string)$y, $giniPendingYears));
        } else {
            $giniPendingYearsText = 'Sin anos pendientes frente al ultimo ano cerrado.';
        }
    }
    if (!$macroSafeMode && $focusCodeUpper === 'ACCESIBILIDAD_VIVIENDA') {
        $accessibilityMethodData = buildAccessibilityConstructionData($mysqli, (int)$areaId);
        $showAccessibilityMethodBlock = is_array($accessibilityMethodData);
    }
    if (!$macroSafeMode) {
        $actionSemaforoData = buildMacroActionSemaforo($mysqli, (int)$areaId);
        $showActionSemaforo = is_array($actionSemaforoData) && $isMacroAreaContext && $isHerramientasIndicator;
        $herramientasData = buildMacroToolsSummary(
            $actionSemaforoData,
            (string)$focusCode,
            $latestValue,
            $changeVsPrev,
            $trendLabel,
            $latestLabel,
            $freshnessNote
        );
        $showHerramientasSection = is_array($herramientasData) && $isMacroAreaContext && $isHerramientasIndicator;
    }
    $macroStrategicSummary = buildRealEstateStrategicSummary($mysqli, (int)$areaId, $actionSemaforoData);
    $showMacroStrategicSummary = is_array($macroStrategicSummary) && $isMacroAreaContext;
    if ($isMacroAreaContext) {
        $focusCodeForExternal = strtoupper(trim((string)$focusCode));
        $focusLooksLikeExternalFlow = in_array($focusCodeForExternal, ['REMESAS_RECIBIDAS_COL', 'REMESAS_VALOR_USD_COL', 'IED_NETA_COL', 'PIB_NOMINAL_USD_COL', 'HERRAMIENTAS_MACRO'], true);
        if (!$focusLooksLikeExternalFlow && is_array($focusIndicator)) {
            $focusLooksLikeExternalFlow = indicatorLooksLikeAnyRemesas($focusIndicator)
                || indicatorLooksLikeIedPercent($focusIndicator)
                || indicatorLooksLikePibNominalUsd($focusIndicator);
        }
        if ($focusLooksLikeExternalFlow) {
            $remesasPctIndicatorRef = findIndicatorInCatalogByCodesOrDetector($indicators, ['REMESAS_RECIBIDAS_COL'], 'indicatorLooksLikeRemesasPercent');
            $remesasAbsIndicatorRef = findIndicatorInCatalogByCodesOrDetector($indicators, ['REMESAS_VALOR_USD_COL'], 'indicatorLooksLikeRemesasAbsolute');
            $iedIndicatorRef = findIndicatorInCatalogByCodesOrDetector($indicators, ['IED_NETA_COL'], 'indicatorLooksLikeIedPercent');
            $pibNominalIndicatorRef = findIndicatorInCatalogByCodesOrDetector($indicators, ['PIB_NOMINAL_USD_COL'], 'indicatorLooksLikePibNominalUsd');

            $remesasPctCode = strtoupper(trim((string)($remesasPctIndicatorRef['codigo'] ?? '')));
            $remesasAbsCode = strtoupper(trim((string)($remesasAbsIndicatorRef['codigo'] ?? '')));
            $iedCode = strtoupper(trim((string)($iedIndicatorRef['codigo'] ?? '')));
            $pibNominalCode = strtoupper(trim((string)($pibNominalIndicatorRef['codigo'] ?? '')));

            $remesasPctMap = $remesasPctCode !== '' ? annualSeriesByCode($mysqli, (int)$areaId, $remesasPctCode, 10) : [];
            $remesasUsdMap = $remesasAbsCode !== '' ? annualSeriesByCode($mysqli, (int)$areaId, $remesasAbsCode, 10) : [];
            $iedMap = $iedCode !== '' ? annualSeriesByCode($mysqli, (int)$areaId, $iedCode, 10) : [];
            $pibNominalMap = $pibNominalCode !== '' ? annualSeriesByCode($mysqli, (int)$areaId, $pibNominalCode, 10) : [];
            $yearsSet = [];
            foreach ([$remesasPctMap, $remesasUsdMap, $iedMap, $pibNominalMap] as $mapRows) {
                foreach (array_keys($mapRows) as $yy) $yearsSet[(int)$yy] = true;
            }
            $years = array_keys($yearsSet);
            rsort($years, SORT_NUMERIC);
            foreach ($years as $yy) {
                $remPctVal = isset($remesasPctMap[$yy]['value']) ? (float)$remesasPctMap[$yy]['value'] : null;
                $remUsdVal = isset($remesasUsdMap[$yy]['value']) ? (float)$remesasUsdMap[$yy]['value'] : null;
                $iedVal = isset($iedMap[$yy]['value']) ? (float)$iedMap[$yy]['value'] : null;
                $pibNominalVal = isset($pibNominalMap[$yy]['value']) ? (float)$pibNominalMap[$yy]['value'] : null;
                if ($remPctVal === null && $remUsdVal === null && $iedVal === null && $pibNominalVal === null) continue;
                if ($remPctVal === null && $remUsdVal !== null && $pibNominalVal !== null && abs((float)$pibNominalVal) > 0.000001) {
                    $remPctVal = ((float)$remUsdVal / (float)$pibNominalVal) * 100.0;
                }
                $externalFlowRows[] = [
                    'year' => (int)$yy,
                    'remesas_pct' => $remPctVal,
                    'remesas_usd' => $remUsdVal,
                    'pib_nominal_usd' => $pibNominalVal,
                    'ied_pct' => $iedVal,
                ];
            }

            $citySnapshot = ['year' => 0, 'rows' => []];
            $remesasAbsIndicator = is_array($remesasAbsIndicatorRef) ? $remesasAbsIndicatorRef : null;
            if (!is_array($remesasAbsIndicator) && $remesasAbsCode !== '') {
                $remesasAbsIndicator = findMacroIndicatorByAreaAndCode($mysqli, (int)$areaId, $remesasAbsCode);
            }
            $remesasAbsIndicatorId = (int)($remesasAbsIndicator['id'] ?? 0);
            if ($remesasAbsIndicatorId > 0) {
                $citySnapshot = latestCityBenchmarkRowsByIndicatorId($mysqli, $remesasAbsIndicatorId, 12);
                $externalFlowRemesasCitySourceCode = $remesasAbsCode !== '' ? $remesasAbsCode : 'REMESAS_VALOR_USD_COL';
                $externalFlowRemesasCityIsPercent = false;
            }
            $cityRowsTmp = is_array($citySnapshot['rows'] ?? null) ? (array)$citySnapshot['rows'] : [];
            if (count($cityRowsTmp) === 0) {
                $remesasPctIndicator = is_array($remesasPctIndicatorRef) ? $remesasPctIndicatorRef : null;
                if (!is_array($remesasPctIndicator) && $remesasPctCode !== '') {
                    $remesasPctIndicator = findMacroIndicatorByAreaAndCode($mysqli, (int)$areaId, $remesasPctCode);
                }
                $remesasPctIndicatorId = (int)($remesasPctIndicator['id'] ?? 0);
                if ($remesasPctIndicatorId > 0) {
                    $citySnapshotPct = latestCityBenchmarkRowsByIndicatorId($mysqli, $remesasPctIndicatorId, 12);
                    $cityRowsPct = is_array($citySnapshotPct['rows'] ?? null) ? (array)$citySnapshotPct['rows'] : [];
                    if (count($cityRowsPct) > 0) {
                        $citySnapshot = $citySnapshotPct;
                        $cityRowsTmp = $cityRowsPct;
                        $externalFlowRemesasCitySourceCode = $remesasPctCode !== '' ? $remesasPctCode : 'REMESAS_RECIBIDAS_COL';
                        $externalFlowRemesasCityIsPercent = true;
                    }
                }
            }
            $externalFlowRemesasCityYear = (int)($citySnapshot['year'] ?? 0);
            $externalFlowRemesasCityRows = $cityRowsTmp;

            $showExternalFlowBlock = true;
        }
    }

    if (!$macroSafeMode && $focusCodeUpper === 'CREDITOS_HIPOTECARIOS') {
        $showCreditosMasterBlock = true;
        $creditosDetailMode = $creditosTab === 'detalle';
        $creditosLimit = $creditosDetailMode ? 220 : 48;
        $creditosWindow = $creditosDetailMode ? 84 : 16;

        $serieDesembolsos = buildIndicatorMiniSeriesByCode($mysqli, (int)$areaId, 'CREDITOS_HIPOTECARIOS', $creditosLimit, $creditosWindow);
        $serieCartera = buildIndicatorMiniSeriesByCode($mysqli, (int)$areaId, 'CARTERA_CREDITO_HIPOTECARIO', $creditosLimit, $creditosWindow);
        $serieCrecimiento = buildIndicatorMiniSeriesByCode($mysqli, (int)$areaId, 'CRECIMIENTO_CARTERA_HIPOTECARIA', $creditosLimit, $creditosWindow);
        $serieMorosidad = buildIndicatorMiniSeriesByCode($mysqli, (int)$areaId, 'MOROSIDAD_HIPOTECARIA', $creditosLimit, $creditosWindow);
        $serieTasa = buildIndicatorMiniSeriesByCode($mysqli, (int)$areaId, 'TASA_INTERES_HIPOTECARIA', $creditosLimit, $creditosWindow);
        $serieDeltaMora = buildIndicatorMiniSeriesByCode($mysqli, (int)$areaId, 'INCREMENTO_MOROSIDAD_HIPOTECARIA', $creditosLimit, $creditosWindow);

        $creditosCarteraLabels = (array)($serieCartera['labels'] ?? []);
        $creditosCarteraValues = (array)($serieCartera['values'] ?? []);
        $creditosCarteraYMin = isset($serieCartera['y_min']) && is_numeric((string)$serieCartera['y_min']) ? (float)$serieCartera['y_min'] : null;
        $creditosCarteraYMax = isset($serieCartera['y_max']) && is_numeric((string)$serieCartera['y_max']) ? (float)$serieCartera['y_max'] : null;

        $creditosCrecLabels = (array)($serieCrecimiento['labels'] ?? []);
        $creditosCrecValues = (array)($serieCrecimiento['values'] ?? []);
        $creditosCrecYMin = isset($serieCrecimiento['y_min']) && is_numeric((string)$serieCrecimiento['y_min']) ? (float)$serieCrecimiento['y_min'] : null;
        $creditosCrecYMax = isset($serieCrecimiento['y_max']) && is_numeric((string)$serieCrecimiento['y_max']) ? (float)$serieCrecimiento['y_max'] : null;

        // Si la serie derivada de crecimiento no existe aun, la aproximamos desde cartera (YoY por mismo mes).
        if (count($creditosCrecLabels) === 0 && count((array)($serieCartera['points'] ?? [])) > 0) {
            $cPts = (array)$serieCartera['points'];
            $baseMap = [];
            foreach ($cPts as $pt) {
                $yy = (int)($pt['y'] ?? 0);
                $mm = (int)($pt['m'] ?? 0);
                $vv = isset($pt['v']) && is_numeric((string)$pt['v']) ? (float)$pt['v'] : null;
                if ($yy <= 0 || $mm < 1 || $mm > 12 || $vv === null || !is_finite($vv)) continue;
                $baseMap[$yy . '|' . $mm] = $vv;
            }
            $tmpVals = [];
            foreach ($cPts as $pt) {
                $yy = (int)($pt['y'] ?? 0);
                $mm = (int)($pt['m'] ?? 0);
                $vv = isset($pt['v']) && is_numeric((string)$pt['v']) ? (float)$pt['v'] : null;
                if ($yy <= 0 || $mm < 1 || $mm > 12 || $vv === null || !is_finite($vv)) continue;
                $kPrev = ($yy - 1) . '|' . $mm;
                if (!isset($baseMap[$kPrev])) continue;
                $base = (float)$baseMap[$kPrev];
                if (!is_finite($base) || abs($base) <= 0.000001) continue;
                $yoy = (($vv / $base) - 1.0) * 100.0;
                $creditosCrecLabels[] = (string)($pt['l'] ?? '');
                $creditosCrecValues[] = (float)$yoy;
                $tmpVals[] = (float)$yoy;
            }
            if (count($creditosCrecLabels) > 48) {
                $creditosCrecLabels = array_slice($creditosCrecLabels, -48);
                $creditosCrecValues = array_slice($creditosCrecValues, -48);
                $tmpVals = $creditosCrecValues;
            }
            if (count($tmpVals) > 0) {
                [$creditosCrecYMin, $creditosCrecYMax] = computeChartBounds($tmpVals, true, -40.0, 60.0);
            }
        }

        $creditosMoraLabels = (array)($serieMorosidad['labels'] ?? []);
        $creditosMoraValues = (array)($serieMorosidad['values'] ?? []);
        $creditosMoraYMin = isset($serieMorosidad['y_min']) && is_numeric((string)$serieMorosidad['y_min']) ? (float)$serieMorosidad['y_min'] : null;
        $creditosMoraYMax = isset($serieMorosidad['y_max']) && is_numeric((string)$serieMorosidad['y_max']) ? (float)$serieMorosidad['y_max'] : null;

        $creditosTasaLabels = (array)($serieTasa['labels'] ?? []);
        $creditosTasaValues = (array)($serieTasa['values'] ?? []);
        $creditosTasaYMin = isset($serieTasa['y_min']) && is_numeric((string)$serieTasa['y_min']) ? (float)$serieTasa['y_min'] : null;
        $creditosTasaYMax = isset($serieTasa['y_max']) && is_numeric((string)$serieTasa['y_max']) ? (float)$serieTasa['y_max'] : null;

        $desYoY = isset($serieDesembolsos['yoy_pct']) && is_numeric((string)$serieDesembolsos['yoy_pct']) ? (float)$serieDesembolsos['yoy_pct'] : null;
        $carYoY = isset($serieCrecimiento['latest_value']) && is_numeric((string)$serieCrecimiento['latest_value'])
            ? (float)$serieCrecimiento['latest_value']
            : (isset($serieCartera['yoy_pct']) && is_numeric((string)$serieCartera['yoy_pct']) ? (float)$serieCartera['yoy_pct'] : null);
        $moraPct = isset($serieMorosidad['latest_value']) && is_numeric((string)$serieMorosidad['latest_value']) ? (float)$serieMorosidad['latest_value'] : null;
        $deltaMora = isset($serieDeltaMora['latest_value']) && is_numeric((string)$serieDeltaMora['latest_value']) ? (float)$serieDeltaMora['latest_value'] : null;
        $tasaPct = isset($serieTasa['latest_value']) && is_numeric((string)$serieTasa['latest_value']) ? (float)$serieTasa['latest_value'] : null;

        $semDes = semaforoByThreshold($desYoY, 5.0, 0.0, true);
        $semCar = semaforoByThreshold($carYoY, 6.0, 1.0, true);
        $semMora = semaforoByThreshold($moraPct, 4.0, 6.0, false);
        $semDeltaMora = semaforoByThreshold($deltaMora, 0.0, 0.40, false);
        $semTasa = semaforoByThreshold($tasaPct, 11.0, 14.0, false);

        $creditosSemaforoRows = [
            [
                'name' => 'Desembolsos hipotecarios (YoY)',
                'value' => $desYoY !== null ? number_format($desYoY, 2, ',', '.') . '%' : 'N/D',
                'tone' => (string)$semDes['tone'],
                'state' => (string)$semDes['label'],
                'note' => 'Mide traccion anual de colocacion financiada.',
                'score' => (int)$semDes['score'],
            ],
            [
                'name' => 'Crecimiento cartera hipotecaria',
                'value' => $carYoY !== null ? number_format($carYoY, 2, ',', '.') . '%' : 'N/D',
                'tone' => (string)$semCar['tone'],
                'state' => (string)$semCar['label'],
                'note' => 'Evalua profundidad y expansion del credito.',
                'score' => (int)$semCar['score'],
            ],
            [
                'name' => 'Morosidad hipotecaria',
                'value' => $moraPct !== null ? number_format($moraPct, 2, ',', '.') . '%' : 'N/D',
                'tone' => (string)$semMora['tone'],
                'state' => (string)$semMora['label'],
                'note' => 'Deterioro de cartera: mayor mora implica mayor riesgo.',
                'score' => (int)$semMora['score'],
            ],
            [
                'name' => 'Incremento de morosidad',
                'value' => $deltaMora !== null ? number_format($deltaMora, 2, ',', '.') . ' pp' : 'N/D',
                'tone' => (string)$semDeltaMora['tone'],
                'state' => (string)$semDeltaMora['label'],
                'note' => 'Alerta temprana de deterioro reciente.',
                'score' => (int)$semDeltaMora['score'],
            ],
            [
                'name' => 'Tasa de interes hipotecaria',
                'value' => $tasaPct !== null ? number_format($tasaPct, 2, ',', '.') . '%' : 'N/D',
                'tone' => (string)$semTasa['tone'],
                'state' => (string)$semTasa['label'],
                'note' => 'Costo financiero que afecta accesibilidad y conversion.',
                'score' => (int)$semTasa['score'],
            ],
        ];

        $scores = [];
        foreach ($creditosSemaforoRows as $srSem) {
            if (isset($srSem['score']) && is_numeric((string)$srSem['score'])) $scores[] = (int)$srSem['score'];
        }
        if (count($scores) > 0) {
            $avgScore = array_sum($scores) / count($scores);
            if ($avgScore >= 1.6) {
                $creditosSemaforoGlobal = ['tone' => 'success', 'label' => 'Riesgo controlado', 'score' => round($avgScore, 2)];
            } elseif ($avgScore >= 1.0) {
                $creditosSemaforoGlobal = ['tone' => 'warning', 'label' => 'Riesgo medio', 'score' => round($avgScore, 2)];
            } else {
                $creditosSemaforoGlobal = ['tone' => 'danger', 'label' => 'Riesgo alto', 'score' => round($avgScore, 2)];
            }
        }

        if (tableExists($mysqli, 'macro_accesibilidad_ciudad_anual')) {
            $coverageCodes = [
                'desembolsos' => 'CREDITOS_HIPOTECARIOS',
                'cartera' => 'CARTERA_CREDITO_HIPOTECARIO',
                'crecimiento' => 'CRECIMIENTO_CARTERA_HIPOTECARIA',
                'morosidad' => 'MOROSIDAD_HIPOTECARIA',
                'tasa' => 'TASA_INTERES_HIPOTECARIA',
            ];
            $stCov = $mysqli->prepare('SELECT 1 FROM macro_accesibilidad_ciudad_anual WHERE indicador_id=? LIMIT 1');
            if ($stCov) {
                foreach ($coverageCodes as $keyCov => $codeCov) {
                    $indCov = findMacroIndicatorByAreaAndCode($mysqli, (int)$areaId, (string)$codeCov);
                    $idCov = is_array($indCov) ? (int)($indCov['id'] ?? 0) : 0;
                    if ($idCov <= 0) continue;
                    $stCov->bind_param('i', $idCov);
                    $stCov->execute();
                    $rCov = $stCov->get_result()->fetch_assoc();
                    $creditosCityCoverage[$keyCov] = is_array($rCov);
                }
                $stCov->close();
            }
        }
    }
}

$chartLabels = [];
$chartValues = [];
$projLabels = [];
$projValues = [];
foreach ($seriesWindow as $sr) {
    $v = (float)($sr['valor'] ?? 0.0);
    if (str_contains($focusUnit, '%') && abs($v) > 100) {
        $chartLabels[] = (string)($sr['periodo_label'] ?? '');
        $chartValues[] = null;
        $outlierHiddenCount++;
        continue;
    }
    $chartLabels[] = (string)($sr['periodo_label'] ?? '');
    $chartValues[] = $v;
}
foreach ($projectionRows as $pr) {
    $projLabels[] = (string)($pr['periodo_label'] ?? '');
    $pv = (float)($pr['valor'] ?? 0.0);
    if (str_contains($focusUnit, '%') && abs($pv) > 100) {
        $projValues[] = null;
        continue;
    }
    $projValues[] = $pv;
}

$visualLow = null;
$visualHigh = null;
[$visualLow, $visualHigh] = indicatorVisualBounds($focusCode, $focusUnit);

$chartLabelsClean = [];
$chartValuesClean = [];
for ($i = 0; $i < count($chartValues); $i++) {
    $v = $chartValues[$i] ?? null;
    if ($v === null) continue;
    $chartLabelsClean[] = (string)($chartLabels[$i] ?? '');
    $chartValuesClean[] = (float)$v;
}
if (count($chartValuesClean) > 0) {
    $chartLabels = $chartLabelsClean;
    $chartValues = $chartValuesClean;
}

$projLabelsClean = [];
$projValuesClean = [];
for ($i = 0; $i < count($projValues); $i++) {
    $v = $projValues[$i] ?? null;
    if ($v === null) continue;
    $projLabelsClean[] = (string)($projLabels[$i] ?? '');
    $projValuesClean[] = (float)$v;
}
$projLabels = $projLabelsClean;
$projValues = $projValuesClean;

$chartAll = [];
foreach ($chartValues as $v) if ($v !== null) $chartAll[] = (float)$v;
foreach ($projValues as $v) if ($v !== null) $chartAll[] = (float)$v;
$chartYMin = null;
$chartYMax = null;
$chartMinValue = null;
$chartMaxValue = null;
$chartAvgValue = null;
if (count($chartAll) > 0) {
    $minV = min($chartAll);
    $maxV = max($chartAll);
    $hasVisualLow = $visualLow !== null;
    $hasVisualHigh = $visualHigh !== null;
    $hasVisualBound = $hasVisualLow || $hasVisualHigh;
    if ($hasVisualLow) $minV = max((float)$visualLow, $minV);
    if ($hasVisualHigh) $maxV = min((float)$visualHigh, $maxV);
    if (!$hasVisualBound && str_contains($focusUnit, '%')) {
        $minV = max(-100.0, $minV);
        $maxV = min(100.0, $maxV);
    }
    if ($minV >= $maxV) {
        if ($hasVisualLow && $hasVisualHigh) {
            $minV = (float)$visualLow;
            $maxV = (float)$visualHigh;
        } else {
            $center = ($minV + $maxV) / 2.0;
            $minV = $center - 0.5;
            $maxV = $center + 0.5;
        }
    }
    $spread = max(0.01, $maxV - $minV);
    $pad = $spread * 0.15;
    $chartYMin = $minV - $pad;
    $chartYMax = $maxV + $pad;
    if ($hasVisualLow) $chartYMin = max((float)$visualLow, $chartYMin);
    if ($hasVisualHigh) $chartYMax = min((float)$visualHigh, $chartYMax);
    if (str_contains($focusUnit, '%')) {
        $chartYMin = min($chartYMin, 0.0);
        $chartYMax = max($chartYMax, 0.0);
    }
    if (($chartYMax - $chartYMin) < 1.0) {
        $center = ($chartYMax + $chartYMin) / 2.0;
        $chartYMin = $center - 0.5;
        $chartYMax = $center + 0.5;
    }
    $chartMinValue = $minV;
    $chartMaxValue = $maxV;
    $chartAvgValue = array_sum($chartAll) / max(1, count($chartAll));
}
$hasMainChartData = count($chartLabels) > 0 && count($chartValues) > 0;

if ($focusIndicator !== null && strtoupper((string)($focusIndicator['codigo'] ?? '')) === 'COSTO_TOTAL_EDIF_CART' && count($seriesWindow) > 0) {
    $areaForIcoced = (int)($focusIndicator['area_id'] ?? $areaId);
    $periodOrders = [];
    $nationalValues = [];
    foreach ($seriesWindow as $sr) {
        $year = (int)($sr['periodo_anio'] ?? 0);
        $month = (int)($sr['periodo_mes'] ?? 0);
        $order = (int)($sr['periodo_orden'] ?? 0);
        if ($order <= 0) $order = periodOrder($year, $month, null, 'mensual');
        if ($order <= 0) continue;
        $periodOrders[] = $order;
        $icocedLayerLabels[] = (string)($sr['periodo_label'] ?? '');
        $nationalValues[] = (float)($sr['valor'] ?? 0.0);
    }

    if (count($periodOrders) > 0) {
        $layerDefs = [
            ['code' => 'COSTO_TOTAL_EDIF_CART', 'name' => 'Total Nacional', 'values' => $nationalValues],
            ['code' => 'COSTO_TOTAL_EDIF_CART_LOCAL', 'name' => 'Total Cartagena'],
            ['code' => 'COSTO_MANO_OBRA_CART', 'name' => 'Mano de obra Cartagena'],
            ['code' => 'COSTO_MATERIALES', 'name' => 'Materiales Cartagena'],
            ['code' => 'COSTO_CEMENTO_CART', 'name' => 'Cemento Cartagena'],
            ['code' => 'COSTO_ACERO_CORR_CART', 'name' => 'Acero corrugado Cartagena'],
            ['code' => 'COSTO_CONCRETO_CART', 'name' => 'Concreto comun Cartagena'],
        ];
        $allLayerValues = [];
        foreach ($layerDefs as $def) {
            $values = [];
            if (isset($def['values']) && is_array($def['values'])) {
                $values = $def['values'];
            } else {
                $ind = findMacroIndicatorByAreaAndCode($mysqli, $areaForIcoced, (string)$def['code']);
                if (is_array($ind)) {
                    $map = indicatorValueMapByOrder($mysqli, (int)($ind['id'] ?? 0), 320);
                    foreach ($periodOrders as $ord) {
                        $values[] = array_key_exists($ord, $map) ? (float)$map[$ord] : null;
                    }
                } else {
                    foreach ($periodOrders as $_) $values[] = null;
                }
            }
            $validCount = 0;
            foreach ($values as $v) {
                if ($v === null || !is_numeric((string)$v) || !is_finite((float)$v)) continue;
                $allLayerValues[] = (float)$v;
                $validCount++;
            }
            if ($validCount > 0) {
                $icocedLayerSeries[] = [
                    'code' => (string)$def['code'],
                    'name' => (string)$def['name'],
                    'values' => $values,
                ];
            }
        }
        if (count($icocedLayerSeries) > 0 && count($allLayerValues) > 0) {
            [$icocedLayerYMin, $icocedLayerYMax] = computeChartBounds($allLayerValues, true, -20.0, 35.0);
            $showIcocedLayersBlock = true;
        }
    }
}

$compareIndicator = null;
$compareSeriesRowsDesc = [];
$compareSeriesWindow = [];
$compareProjectionRows = [];
$compareChartLabels = [];
$compareChartValues = [];
$compareProjLabels = [];
$compareProjValues = [];
$compareChartYMin = null;
$compareChartYMax = null;
$comparePeriodicity = '';
$compareUnit = '';
$compareLatestValue = null;
$compareLatestLabel = 'N/D';
if (!$macroSafeMode && $allowParallelSheet && $focusIndicator !== null && $isMacroAreaContext) {
    $focusCodeUpper = strtoupper(trim((string)($focusIndicator['codigo'] ?? '')));
    $compareCode = compareCodeForIndicator($focusCodeUpper);
    $compareId = $compareCode !== null ? findIndicatorIdByCode($indicators, $compareCode) : 0;
    if ($compareId > 0 && (int)$focusIndicator['id'] !== $compareId) {
        foreach ($indicators as $indCmp) {
            if ((int)($indCmp['id'] ?? 0) === $compareId) {
                $compareIndicator = $indCmp;
                break;
            }
        }
        if ($compareIndicator !== null) {
                $comparePeriodicity = (string)($compareIndicator['periodicidad'] ?? 'mensual');
                $compareUnit = (string)($compareIndicator['unidad'] ?? '');
                $stCmp = $mysqli->prepare('SELECT * FROM macro_indicadores_valores WHERE indicador_id=? ORDER BY periodo_orden DESC, id DESC LIMIT 240');
                $stCmp->bind_param('i', $compareId);
                $stCmp->execute();
                $compareSeriesRowsDesc = $stCmp->get_result()->fetch_all(MYSQLI_ASSOC);
                $stCmp->close();
                $compareSeriesRowsAsc = array_reverse($compareSeriesRowsDesc);
                foreach ($compareSeriesRowsAsc as &$cmpRow) {
                    $cmpRow['periodo_label'] = periodLabel(
                        (int)$cmpRow['periodo_anio'],
                        isset($cmpRow['periodo_mes']) ? (int)$cmpRow['periodo_mes'] : null,
                        isset($cmpRow['periodo_trimestre']) ? (int)$cmpRow['periodo_trimestre'] : null,
                        $comparePeriodicity
                    );
                }
                unset($cmpRow);
                $compareSeriesWindow = selectHistoryWindow($compareSeriesRowsAsc, $comparePeriodicity, (string)($compareIndicator['codigo'] ?? ''));
                $compareProjectionRows = buildProjection(
                    $compareSeriesWindow,
                    $comparePeriodicity,
                    $comparePeriodicity === 'anual' ? 2 : 4,
                    $compareUnit
                );
                foreach ($compareSeriesWindow as $sr) {
                    $v = (float)($sr['valor'] ?? 0.0);
                    if (str_contains($compareUnit, '%') && abs($v) > 120.0) continue;
                    $compareChartLabels[] = (string)($sr['periodo_label'] ?? '');
                    $compareChartValues[] = $v;
                }
                foreach ($compareProjectionRows as $pr) {
                    $pv = (float)($pr['valor'] ?? 0.0);
                    if (str_contains($compareUnit, '%') && abs($pv) > 120.0) continue;
                    $compareProjLabels[] = (string)($pr['periodo_label'] ?? '');
                    $compareProjValues[] = $pv;
                }
                $compareVisualLow = null;
                $compareVisualHigh = null;
                [$compareVisualLow, $compareVisualHigh] = indicatorVisualBounds((string)($compareIndicator['codigo'] ?? ''), $compareUnit);
                $compareChartAll = [];
                foreach ($compareChartValues as $v) $compareChartAll[] = (float)$v;
                foreach ($compareProjValues as $v) $compareChartAll[] = (float)$v;
                if (count($compareChartAll) > 0) {
                    $minV = min($compareChartAll);
                    $maxV = max($compareChartAll);
                    $hasCompareVisualLow = $compareVisualLow !== null;
                    $hasCompareVisualHigh = $compareVisualHigh !== null;
                    $hasCompareVisualBound = $hasCompareVisualLow || $hasCompareVisualHigh;
                    if ($hasCompareVisualLow) $minV = max((float)$compareVisualLow, $minV);
                    if ($hasCompareVisualHigh) $maxV = min((float)$compareVisualHigh, $maxV);
                    if (!$hasCompareVisualBound && str_contains($compareUnit, '%')) {
                        $minV = max(-100.0, $minV);
                        $maxV = min(100.0, $maxV);
                    }
                    if ($minV >= $maxV) {
                        if ($hasCompareVisualLow && $hasCompareVisualHigh) {
                            $minV = (float)$compareVisualLow;
                            $maxV = (float)$compareVisualHigh;
                        } else {
                            $center = ($minV + $maxV) / 2.0;
                            $minV = $center - 0.5;
                            $maxV = $center + 0.5;
                        }
                    }
                    $spread = max(0.01, $maxV - $minV);
                    $pad = $spread * 0.15;
                    $compareChartYMin = $minV - $pad;
                    $compareChartYMax = $maxV + $pad;
                    if ($hasCompareVisualLow) $compareChartYMin = max((float)$compareVisualLow, $compareChartYMin);
                    if ($hasCompareVisualHigh) $compareChartYMax = min((float)$compareVisualHigh, $compareChartYMax);
                    if (str_contains($compareUnit, '%')) {
                        $compareChartYMin = min($compareChartYMin, 0.0);
                        $compareChartYMax = max($compareChartYMax, 0.0);
                    }
                    if (($compareChartYMax - $compareChartYMin) < 1.0) {
                        $center = ($compareChartYMax + $compareChartYMin) / 2.0;
                        $compareChartYMin = $center - 0.5;
                        $compareChartYMax = $center + 0.5;
                    }
                }
                if (count($compareSeriesWindow) > 0) {
                    $lastCmp = $compareSeriesWindow[count($compareSeriesWindow) - 1];
                    $compareLatestValue = (float)($lastCmp['valor'] ?? 0.0);
                    $compareLatestLabel = (string)($lastCmp['periodo_label'] ?? 'N/D');
                }
                $compareAcademicNotes = academicChartNotes((string)($compareIndicator['codigo'] ?? ''), $comparePeriodicity, $compareUnit, $compareLatestValue);
        }
    }
}

if ($focusIndicator !== null && !$macroSafeMode) {
    $focusCodeUpper = strtoupper(trim((string)($focusIndicator['codigo'] ?? '')));
    if ($focusPeriodicity === 'trimestral') {
        $annualViews = ['rolling' => [], 'yearly' => []];
        if (in_array($focusCodeUpper, ['IPVN', 'IPVU'], true)) {
            $annualViews = buildAnnualViewsFromQuarterlyRates($seriesWindow);
            $annualRollingTitle = 'Variacion Anual Acumulada (4 trimestres)';
            $annualRollingFormula = 'Cada punto acumula los ultimos 4 trimestres consecutivos: (1+t1) x (1+t2) x (1+t3) x (1+t4) - 1.';
            $annualRollingUse = 'Uso gerencial: permite ver la trayectoria anual sin perder la frecuencia trimestral del indicador.';
            $annualYearTitle = 'Cierre Anual (ultimo trimestre de cada ano)';
            $annualYearIntro = 'Resumen anual para comparar anos completos en una sola vista ejecutiva.';
            $annualYearFoot = 'Nota academica: estos dos graficos se derivan del historico trimestral oficial del indicador seleccionado.';
            $annualRollingUnit = '% anual (4T)';
            $annualYearUnit = '% anual';
        } elseif ($focusCodeUpper === 'INFLACION_IPC_TRIM') {
            $annualViews = buildAnnualViewsFromQuarterlyYoY($seriesWindow);
            $annualRollingTitle = 'Variacion anual movil (promedio 4 trimestres)';
            $annualRollingFormula = 'Cada punto promedia las 4 lecturas trimestrales recientes de inflacion interanual: (t1 + t2 + t3 + t4) / 4.';
            $annualRollingUse = 'Uso gerencial: suaviza ruido trimestral y muestra direccion anual del ciclo de precios.';
            $annualYearTitle = 'Cierre anual de inflacion (T4 de cada ano)';
            $annualYearIntro = 'Se toma el ultimo trimestre disponible de cada ano para comparacion ejecutiva interanual.';
            $annualYearFoot = 'Nota academica: en inflacion trimestral YoY, la lectura anual se resume con promedio movil 4T y cierre T4.';
            $annualRollingUnit = '% YoY promedio 4T';
            $annualYearUnit = '% YoY (T4)';
        } elseif ($focusCodeUpper === 'IPC_INDICE_TRIM') {
            $annualViews = buildAnnualViewsFromQuarterlyIndex($seriesWindow);
            $annualRollingTitle = 'Variacion anual derivada del IPC (4 trimestres)';
            $annualRollingFormula = 'Se deriva del indice trimestral con formula interanual: ((IPC_t / IPC_t-4) - 1) x 100.';
            $annualRollingUse = 'Uso gerencial: convierte nivel de indice en ritmo anual comparable con inflacion y contratos.';
            $annualYearTitle = 'Cierre anual de variacion IPC (T4 de cada ano)';
            $annualYearIntro = 'Resumen anual usando la variacion interanual derivada del ultimo trimestre de cada ano.';
            $annualYearFoot = 'Nota academica: aunque el indicador base es nivel de indice, esta vista anual se expresa en variacion interanual (%).';
            $annualRollingUnit = '% YoY derivado';
            $annualYearUnit = '% YoY (T4)';
        }

        $annualRollingRows = is_array($annualViews['rolling'] ?? null) ? $annualViews['rolling'] : [];
        $annualYearRows = is_array($annualViews['yearly'] ?? null) ? $annualViews['yearly'] : [];
        foreach ($annualRollingRows as $row) {
            $annualRollingLabels[] = (string)($row['periodo_label'] ?? '');
            $annualRollingValues[] = (float)($row['valor'] ?? 0.0);
        }
        foreach ($annualYearRows as $row) {
            $annualYearLabels[] = (string)($row['periodo_label'] ?? '');
            $annualYearValues[] = (float)($row['valor'] ?? 0.0);
        }
        if (in_array($focusCodeUpper, ['IPVN', 'IPVU'], true)) {
            [$annualRollingYMin, $annualRollingYMax] = computeChartBounds($annualRollingValues, true, -40.0, 40.0);
            [$annualYearYMin, $annualYearYMax] = computeChartBounds($annualYearValues, true, -40.0, 40.0);
        } else {
            [$annualRollingYMin, $annualRollingYMax] = computeChartBounds($annualRollingValues, true, -10.0, 30.0);
            [$annualYearYMin, $annualYearYMax] = computeChartBounds($annualYearValues, true, -10.0, 30.0);
        }
        $showRealEstateAnnualBlock = count($annualRollingValues) > 0 || count($annualYearValues) > 0;

        if ($focusCodeUpper === 'INFLACION_IPC_TRIM') {
            $idxRowsAsc = [];
            $idxIndicatorId = (int)$ipcIndiceTrimIndicatorId;
            if ($idxIndicatorId <= 0) {
                $idxIndicator = fetchIndicatorByCode($mysqli, (int)$areaId, 'IPC_INDICE_TRIM');
                $idxIndicatorId = (int)($idxIndicator['id'] ?? 0);
            }
            if ($idxIndicatorId > 0) {
                $stIdx = $mysqli->prepare(
                    'SELECT periodo_anio,periodo_trimestre,valor
                     FROM macro_indicadores_valores
                     WHERE indicador_id=?
                     ORDER BY periodo_orden ASC, id ASC
                     LIMIT 1200'
                );
                if ($stIdx) {
                    $stIdx->bind_param('i', $idxIndicatorId);
                    $stIdx->execute();
                    $idxRowsAsc = $stIdx->get_result()->fetch_all(MYSQLI_ASSOC);
                    $stIdx->close();
                }
            }

            $idxAnnualRows = buildAnnualCloseFromQuarterlyRows($idxRowsAsc, 40);
            $idxAnnualMap = [];
            foreach ($idxAnnualRows as $ar) {
                $yy = (int)($ar['periodo_anio'] ?? 0);
                $vv = parseFloatLoose((string)($ar['valor'] ?? ''));
                if ($yy < 1900 || $vv === null || !is_finite($vv) || $vv <= 0.0) continue;
                $idxAnnualMap[$yy] = (float)$vv;
            }
            if (count($idxAnnualMap) > 0) {
                ksort($idxAnnualMap);
                $currentYear = (int)date('Y');
                $start20 = $currentYear - 19;
                $yearKeys = array_values(array_filter(array_map('intval', array_keys($idxAnnualMap)), static fn(int $y): bool => $y >= $start20));
                sort($yearKeys);
                if (count($yearKeys) > 0) {
                    $ipcBase100Labels = array_map(static fn(int $y): string => (string)$y, $yearKeys);
                    $baseDefs = [
                        ['years' => 20, 'code' => 'BASE_20', 'color' => '#1f3b73'],
                        ['years' => 15, 'code' => 'BASE_15', 'color' => '#0f766e'],
                        ['years' => 10, 'code' => 'BASE_10', 'color' => '#b45309'],
                    ];
                    $allBaseVals = [];
                    foreach ($baseDefs as $def) {
                        $h = (int)$def['years'];
                        $startY = $currentYear - ($h - 1);
                        $windowYears = array_values(array_filter($yearKeys, static fn(int $y) => $y >= $startY));
                        if (count($windowYears) < 2) continue;
                        $baseYear = (int)$windowYears[0];
                        $baseValue = (float)($idxAnnualMap[$baseYear] ?? 0.0);
                        if (!is_finite($baseValue) || $baseValue <= 0.0) continue;
                        $vals = [];
                        $valid = 0;
                        foreach ($yearKeys as $yy) {
                            if ($yy < $baseYear || !isset($idxAnnualMap[$yy])) {
                                $vals[] = null;
                                continue;
                            }
                            $idxVal = (float)$idxAnnualMap[$yy];
                            if (!is_finite($idxVal) || $idxVal <= 0.0) {
                                $vals[] = null;
                                continue;
                            }
                            $base100 = ($idxVal / $baseValue) * 100.0;
                            $vals[] = $base100;
                            $allBaseVals[] = $base100;
                            $valid++;
                        }
                        if ($valid > 0) {
                            $ipcBase100Series[] = [
                                'code' => (string)$def['code'],
                                'name' => 'Base 100 (' . $h . ' anos, inicio ' . $baseYear . ')',
                                'color' => (string)$def['color'],
                                'values' => $vals,
                            ];
                        }
                    }
                    if (count($ipcBase100Series) > 0) {
                        $showIpcBase100Block = true;
                        [$ipcBase100YMin, $ipcBase100YMax] = computeChartBounds($allBaseVals, false, 95.0, null);
                        $ipcBase100Title = 'IPC acumulado (base 100: 10, 15 y 20 anos)';
                        $ipcBase100Intro = 'Cada curva reescala el IPC a 100 en su ano inicial para mostrar crecimiento acumulado hasta hoy sin mezclar niveles absolutos.';
                        $ipcBase100Guide = [
                            'Regla tactica: prioriza ventana base 100 de 10 anos para decisiones comerciales (canon, precio y presupuesto anual).',
                            'Regla estructural: usa ventana base 100 de 20 anos para contexto de ciclo largo y riesgos de indexacion.',
                            'Control analitico: si 10 anos acelera mucho frente a 20 anos, hay presion de corto plazo sobre costos y flujo de caja.',
                        ];
                    }
                }
            }

            $yoyQuarterRows = buildQuarterlyYoYSeriesFromQuarterlyIndex($idxRowsAsc);
            if (count($yoyQuarterRows) === 0) {
                $fallback = [];
                foreach ($seriesRowsAsc as $sr) {
                    $y = (int)($sr['periodo_anio'] ?? 0);
                    $q = (int)($sr['periodo_trimestre'] ?? 0);
                    $v = parseFloatLoose((string)($sr['valor'] ?? ''));
                    if ($y < 1900 || $q < 1 || $q > 4 || $v === null || !is_finite($v)) continue;
                    $fallback[] = [
                        'periodo_anio' => $y,
                        'periodo_trimestre' => $q,
                        'periodo_label' => periodLabel($y, null, $q, 'trimestral'),
                        'valor' => (float)$v,
                    ];
                }
                $yoyQuarterRows = $fallback;
            }

            $annualLongRows = buildAnnualCloseFromQuarterlyRows($yoyQuarterRows, $ipcLongTermYears);
            foreach ($annualLongRows as $r) {
                $ipcLongTermLabels[] = (string)($r['periodo_label'] ?? '');
                $ipcLongTermValues[] = (float)($r['valor'] ?? 0.0);
            }
            [$ipcLongTermYMin, $ipcLongTermYMax] = computeChartBounds($ipcLongTermValues, true, -10.0, 30.0);
            $showIpcLongTermBlock = count($ipcLongTermValues) > 0;
            $ipcLongTermTitle = 'IPC variacion anual de largo plazo (' . (int)$ipcLongTermYears . ' anos)';
            $ipcLongTermIntro = 'Serie anual derivada desde el indice IPC con formula interanual trimestral: Inflacion % = ((IPC_t / IPC_t-4) - 1) x 100, tomando cierre anual (T4 o ultimo trimestre disponible).';
        }
    }
}

if ($focusIndicator !== null && strtoupper((string)($focusIndicator['codigo'] ?? '')) === 'LICENCIAS') {
    $startYearLic = (int)date('Y') - 5;
    $licRows = [];
    if (tableExists($mysqli, 'macro_licencias_mensual')) {
        $stLic = $mysqli->prepare(
            'SELECT * FROM macro_licencias_mensual
             WHERE indicador_id=? AND periodo_anio>=?
             ORDER BY periodo_anio,periodo_mes'
        );
        if ($stLic) {
            $stLic->bind_param('ii', $indicatorId, $startYearLic);
            $stLic->execute();
            $licRows = $stLic->get_result()->fetch_all(MYSQLI_ASSOC);
            $stLic->close();
        } elseif ($freshnessNote === '') {
            $freshnessNote = 'No se pudo consultar la tabla local de licencias. Ejecuta Sincronizar indicador para inicializarla.';
        }
    } elseif ($freshnessNote === '') {
        $freshnessNote = 'El detalle local de licencias aun no esta inicializado. Usa Sincronizar indicador.';
    }

    if (count($licRows) > 0) {
        $showLicenciasBlock = true;
        $byScopeYear = [];
        $benchmarkScopes = ['CARTAGENA', 'BARRANQUILLA', 'SANTAMARTA', 'BOGOTA', 'MEDELLIN', 'BOLIVAR_TOTAL'];
        $benchmarkNames = [
            'CARTAGENA' => 'Cartagena',
            'BARRANQUILLA' => 'Barranquilla',
            'SANTAMARTA' => 'Santa Marta',
            'BOGOTA' => 'Bogota',
            'MEDELLIN' => 'Medellin',
            'BOLIVAR_TOTAL' => 'Bolivar total',
        ];
        foreach ($licRows as $row) {
            $scope = strtoupper(trim((string)($row['scope_code'] ?? '')));
            $year = (int)($row['periodo_anio'] ?? 0);
            if ($scope === '' || $year < $startYearLic) continue;
            if (!isset($byScopeYear[$scope])) $byScopeYear[$scope] = [];
            if (!isset($byScopeYear[$scope][$year])) {
                $byScopeYear[$scope][$year] = [
                    'm2_total' => 0.0,
                    'lic_total' => 0.0,
                    'm2_obj_nuevo' => 0.0,
                    'm2_obj_modificacion' => 0.0,
                ];
            }
            $byScopeYear[$scope][$year]['m2_total'] += (float)($row['m2_total'] ?? 0.0);
            $byScopeYear[$scope][$year]['lic_total'] += (float)($row['lic_total'] ?? 0.0);
            $byScopeYear[$scope][$year]['m2_obj_nuevo'] += (float)($row['m2_obj_nuevo'] ?? 0.0);
            $byScopeYear[$scope][$year]['m2_obj_modificacion'] += (float)($row['m2_obj_modificacion'] ?? 0.0);
        }

        $cart = $byScopeYear['CARTAGENA'] ?? [];
        $nationalAnnual = $byScopeYear['NACIONAL'] ?? [];
        ksort($cart);
        ksort($nationalAnnual);

        $yearsNatCart = array_values(array_unique(array_merge(array_keys($nationalAnnual), array_keys($cart))));
        sort($yearsNatCart);
        $natCartAll = [];
        foreach ($yearsNatCart as $year) {
            $natM2 = isset($nationalAnnual[$year]) ? (float)($nationalAnnual[$year]['m2_total'] ?? 0.0) : null;
            $cartM2 = isset($cart[$year]) ? (float)($cart[$year]['m2_total'] ?? 0.0) : null;
            if ($natM2 === null && $cartM2 === null) continue;
            $licAnnualNatCartLabels[] = (string)$year;
            $licAnnualNatValues[] = $natM2;
            $licAnnualCartValues[] = $cartM2;
            if ($natM2 !== null && is_finite((float)$natM2)) $natCartAll[] = (float)$natM2;
            if ($cartM2 !== null && is_finite((float)$cartM2)) $natCartAll[] = (float)$cartM2;
        }
        if (count($natCartAll) > 0) {
            [$licAnnualNatCartYMin, $licAnnualNatCartYMax] = computeChartBounds($natCartAll, false, 0.0, null);
            $showLicenciasAnnualNatCart = count($licAnnualNatCartLabels) > 0;
        }

        $prevM2 = null;
        foreach ($cart as $year => $vals) {
            $m2 = (float)($vals['m2_total'] ?? 0.0);
            $lic = (float)($vals['lic_total'] ?? 0.0);
            $objNuevo = (float)($vals['m2_obj_nuevo'] ?? 0.0);
            $objMod = (float)($vals['m2_obj_modificacion'] ?? 0.0);
            $natM2 = (float)($nationalAnnual[$year]['m2_total'] ?? 0.0);
            $shareNational = $natM2 > 0.000001 ? (($m2 / $natM2) * 100.0) : null;
            $yoy = null;
            if ($prevM2 !== null && abs((float)$prevM2) > 0.000001) {
                $yoy = (($m2 / (float)$prevM2) - 1.0) * 100.0;
            }
            $licCartagenaAnnualRows[] = [
                'year' => (int)$year,
                'm2_total' => $m2,
                'lic_total' => $lic,
                'm2_obj_nuevo' => $objNuevo,
                'm2_obj_modificacion' => $objMod,
                'yoy' => $yoy,
                'share_nacional' => $shareNational,
            ];
            $licAnnualLabels[] = (string)$year;
            $licAnnualTotalM2[] = $m2;
            $licAnnualObjNuevoM2[] = $objNuevo;
            $licAnnualObjModM2[] = $objMod;
            $licAnnualYoYLabels[] = (string)$year;
            $licAnnualYoYValues[] = $yoy;
            $licAnnualCloseLabels[] = (string)$year;
            $licAnnualCloseValues[] = $m2;
            $prevM2 = $m2;
        }
        $licYoYClean = [];
        foreach ($licAnnualYoYValues as $v) {
            if ($v === null) continue;
            if (!is_numeric((string)$v) || !is_finite((float)$v)) continue;
            $licYoYClean[] = (float)$v;
        }
        [$licAnnualYoYYMin, $licAnnualYoYYMax] = computeChartBounds($licYoYClean, true, -60.0, 120.0);
        [$licAnnualCloseYMin, $licAnnualCloseYMax] = computeChartBounds($licAnnualCloseValues, false, 0.0, null);
        $showLicenciasAnnual123 = count($licAnnualCloseValues) > 0 || count($licYoYClean) > 0;

        $yearsSet = [];
        foreach ($benchmarkScopes as $sc) {
            foreach (($byScopeYear[$sc] ?? []) as $year => $_) $yearsSet[(int)$year] = true;
        }
        $years = array_keys($yearsSet);
        sort($years);
        $licBenchmarkLabels = array_map(static fn(int $y): string => (string)$y, $years);
        foreach ($benchmarkScopes as $sc) {
            $serie = [];
            foreach ($years as $y) {
                $serie[] = (float)(($byScopeYear[$sc][$y]['m2_total'] ?? 0.0));
            }
            $licBenchmarkSeries[] = [
                'code' => $sc,
                'name' => (string)($benchmarkNames[$sc] ?? $sc),
                'values' => $serie,
            ];
        }

        $licBenchAll = [];
        foreach ($licBenchmarkSeries as $s) {
            foreach ((array)($s['values'] ?? []) as $v) $licBenchAll[] = (float)$v;
        }
        [$licBenchmarkYMin, $licBenchmarkYMax] = computeChartBounds($licBenchAll, false, 0.0, null);
        $tramiteAll = array_merge($licAnnualObjNuevoM2, $licAnnualObjModM2);
        [$licTramiteYMin, $licTramiteYMax] = computeChartBounds($tramiteAll, false, 0.0, null);

        $cycleRows = [];
        $startYearCycle = (int)date('Y') - 9;
        if (tableExists($mysqli, 'macro_construccion_ciclo_anual')) {
            $stCycle = $mysqli->prepare(
                'SELECT periodo_anio,serie_code,serie_nombre,grupo_code,valor,calidad_tag,calidad_detalle
                 FROM macro_construccion_ciclo_anual
                 WHERE indicador_id=? AND periodo_anio>=?
                 ORDER BY periodo_anio ASC, serie_code ASC'
            );
            if ($stCycle) {
                $stCycle->bind_param('ii', $indicatorId, $startYearCycle);
                $stCycle->execute();
                $cycleRows = $stCycle->get_result()->fetch_all(MYSQLI_ASSOC);
                $stCycle->close();
            }
        }

        if (count($cycleRows) > 0) {
            $showLicenciasCycleBlock = true;
            $natDefs = [
                'NAT_41' => 'Div. 41 Edificaciones',
                'NAT_42' => 'Div. 42 Obras civiles',
                'NAT_43' => 'Div. 43 Especializadas',
            ];
            $proxyDefs = [
                'PRX_41' => 'Proxy Div. 41 Cartagena',
                'PRX_42' => 'Proxy Div. 42 Cartagena',
                'PRX_43' => 'Proxy Div. 43 Cartagena',
            ];
            $proxyWeights = [
                'ALTA' => 1.00,
                'MEDIA' => 0.65,
                'BAJA' => 0.35,
                'OFICIAL' => 1.00,
            ];

            $natSeriesMap = [];
            $proxySeriesMap = [];
            $natYearsSet = [];
            $proxyYearsSet = [];
            $proxyQualityMap = [];
            foreach ($cycleRows as $r) {
                $year = (int)($r['periodo_anio'] ?? 0);
                $serie = strtoupper(trim((string)($r['serie_code'] ?? '')));
                $grupo = strtoupper(trim((string)($r['grupo_code'] ?? '')));
                $val = parseFloatLoose((string)($r['valor'] ?? ''));
                if ($year < $startYearCycle || $serie === '' || $val === null || !is_finite($val)) continue;
                if ($grupo === 'NACIONAL' && isset($natDefs[$serie])) {
                    if (!isset($natSeriesMap[$serie])) $natSeriesMap[$serie] = [];
                    $natSeriesMap[$serie][$year] = (float)$val;
                    $natYearsSet[$year] = true;
                } elseif ($grupo === 'CART_PROXY' && isset($proxyDefs[$serie])) {
                    if (!isset($proxySeriesMap[$serie])) $proxySeriesMap[$serie] = [];
                    $proxySeriesMap[$serie][$year] = (float)$val;
                    $proxyYearsSet[$year] = true;
                    if (!isset($proxyQualityMap[$serie])) {
                        $proxyQualityMap[$serie] = [
                            'tag' => trim((string)($r['calidad_tag'] ?? '')),
                            'detail' => trim((string)($r['calidad_detalle'] ?? '')),
                        ];
                    }
                }
            }

            $natYears = array_keys($natYearsSet);
            sort($natYears, SORT_NUMERIC);
            $proxyYears = array_keys($proxyYearsSet);
            sort($proxyYears, SORT_NUMERIC);
            $licCycleNatLabels = array_map(static fn(int $y): string => (string)$y, $natYears);
            $licCycleProxyLabels = array_map(static fn(int $y): string => (string)$y, $proxyYears);

            $natAll = [];
            foreach ($natDefs as $code => $name) {
                $vals = [];
                $hasData = false;
                foreach ($natYears as $yy) {
                    if (isset($natSeriesMap[$code][$yy])) {
                        $vv = (float)$natSeriesMap[$code][$yy];
                        $vals[] = $vv;
                        $natAll[] = $vv;
                        $hasData = true;
                    } else {
                        $vals[] = null;
                    }
                }
                if ($hasData) {
                    $licCycleNatSeries[] = [
                        'code' => $code,
                        'name' => $name,
                        'values' => $vals,
                    ];
                }
            }
            if (count($natAll) > 0) {
                [$licCycleNatYMin, $licCycleNatYMax] = computeChartBounds($natAll, true, -35.0, 35.0);
            }

            $proxyAll = [];
            foreach ($proxyDefs as $code => $name) {
                $vals = [];
                $hasData = false;
                foreach ($proxyYears as $yy) {
                    if (isset($proxySeriesMap[$code][$yy])) {
                        $vv = (float)$proxySeriesMap[$code][$yy];
                        $vals[] = $vv;
                        $proxyAll[] = $vv;
                        $hasData = true;
                    } else {
                        $vals[] = null;
                    }
                }
                if ($hasData) {
                    $tag = strtoupper(trim((string)($proxyQualityMap[$code]['tag'] ?? '')));
                    $detail = trim((string)($proxyQualityMap[$code]['detail'] ?? ''));
                    $licCycleProxySeries[] = [
                        'code' => $code,
                        'name' => $name,
                        'values' => $vals,
                        'quality_tag' => $tag,
                        'quality_detail' => $detail,
                    ];
                    $licCycleQualityRows[] = [
                        'code' => $code,
                        'name' => $name,
                        'tag' => $tag !== '' ? $tag : 'N/D',
                        'detail' => $detail !== '' ? $detail : 'Sin nota metodologica cargada.',
                    ];
                }
            }
            if (count($proxyAll) > 0) {
                [$licCycleProxyYMin, $licCycleProxyYMax] = computeChartBounds($proxyAll, true, -60.0, 80.0);
            }

            $candidateYears = array_values(array_unique(array_merge($natYears, $proxyYears)));
            sort($candidateYears, SORT_NUMERIC);
            $bestYear = null;
            $bestNat = null;
            $bestProxy = null;
            foreach ($candidateYears as $yy) {
                $natVals = [];
                foreach (array_keys($natDefs) as $code) {
                    if (isset($natSeriesMap[$code][$yy])) $natVals[] = (float)$natSeriesMap[$code][$yy];
                }
                if (count($natVals) < 2) continue;
                $natAvg = array_sum($natVals) / count($natVals);

                $wSum = 0.0;
                $vxw = 0.0;
                $proxyCount = 0;
                foreach (array_keys($proxyDefs) as $code) {
                    if (!isset($proxySeriesMap[$code][$yy])) continue;
                    $v = (float)$proxySeriesMap[$code][$yy];
                    $tag = strtoupper(trim((string)($proxyQualityMap[$code]['tag'] ?? 'MEDIA')));
                    $w = (float)($proxyWeights[$tag] ?? 0.50);
                    if (!is_finite($v) || $w <= 0.0) continue;
                    $wSum += $w;
                    $vxw += ($v * $w);
                    $proxyCount++;
                }
                if ($proxyCount < 2 || $wSum <= 0.0) continue;
                $proxyAvg = $vxw / $wSum;

                $bestYear = (int)$yy;
                $bestNat = (float)$natAvg;
                $bestProxy = (float)$proxyAvg;
            }

            if ($bestYear !== null && $bestNat !== null && $bestProxy !== null) {
                $licCycleSemaforoYear = (int)$bestYear;
                $licCycleSemaforoGap = abs((float)$bestNat - (float)$bestProxy);
                $sameDirection = (($bestNat >= 0.0 && $bestProxy >= 0.0) || ($bestNat < 0.0 && $bestProxy < 0.0));
                if ($sameDirection && $licCycleSemaforoGap <= 6.0) {
                    $licCycleSemaforoLabel = 'Alineado';
                    $licCycleSemaforoTone = 'success';
                    $licCycleSemaforoDetail = 'Ultimo ano comparable: ' . $bestYear
                        . '. Promedio nacional 41/42/43: ' . number_format((float)$bestNat, 2, ',', '.') . '%. '
                        . 'Proxy Cartagena ponderado por calidad: ' . number_format((float)$bestProxy, 2, ',', '.') . '%.';
                } else {
                    $licCycleSemaforoLabel = 'Divergente';
                    $licCycleSemaforoTone = 'danger';
                    $licCycleSemaforoDetail = 'Ultimo ano comparable: ' . $bestYear
                        . '. Brecha: ' . number_format((float)$licCycleSemaforoGap, 2, ',', '.')
                        . ' pp entre nacional y proxy Cartagena.';
                }
            }
        }

        usort($licCartagenaAnnualRows, static fn(array $a, array $b): int => ((int)$b['year']) <=> ((int)$a['year']));
    }
}

if ($focusIndicator !== null && usesCityBenchmarkBlockCode((string)($focusIndicator['codigo'] ?? ''))) {
    $focusCodeForBenchmark = strtoupper(trim((string)($focusIndicator['codigo'] ?? '')));
    $accessPrimaryScopeCode = accessibilityPrimaryScopeCodeForIndicator($focusCodeForBenchmark);
    $accessPrimaryScopeName = accessibilityPrimaryScopeLabelForIndicator($focusCodeForBenchmark);
    $windowYearsAccess = accessibilityBenchmarkWindowYearsForIndicator($focusCodeForBenchmark);
    $startYearAccess = (int)date('Y') - max(1, $windowYearsAccess - 1);
    if (tableExists($mysqli, 'macro_accesibilidad_ciudad_anual')) {
        $stAcc = $mysqli->prepare(
            'SELECT *
             FROM macro_accesibilidad_ciudad_anual
             WHERE indicador_id=? AND periodo_anio>=?
             ORDER BY periodo_anio DESC, scope_nombre ASC'
        );
        if ($stAcc) {
            $stAcc->bind_param('ii', $indicatorId, $startYearAccess);
            $stAcc->execute();
            $accessBenchmarkRowsDesc = $stAcc->get_result()->fetch_all(MYSQLI_ASSOC);
            $stAcc->close();
        } elseif ($freshnessNote === '') {
            $freshnessNote = 'No se pudo consultar la tabla local de comparativo por ciudades.';
        }
    } elseif ($freshnessNote === '') {
        $freshnessNote = 'No existe tabla local de comparativo por ciudades para este indicador.';
    }

    $isExecCityBenchmark = isExecutiveCityBenchmarkCode($focusCodeForBenchmark);
    if (count($accessBenchmarkRowsDesc) > 0 || $isExecCityBenchmark) {
        $showAccessBenchmarkBlock = true;
        $scopeMap = cityBenchmarkScopesForIndicator($focusCodeForBenchmark);
        $benchmarkScopes = array_keys($scopeMap);
        $accessBenchmarkSubtitle = $accessPrimaryScopeName . ' vs ciudades benchmark';
        if (!$isExecCityBenchmark && in_array('BOLIVAR_TOTAL', $benchmarkScopes, true)) {
            $accessBenchmarkSubtitle .= ' y Bolivar total';
        }
        $accessBenchmarkSubtitle .= ' (anual)';
        $byScopeYear = [];
        foreach ($accessBenchmarkRowsDesc as $row) {
            $scope = strtoupper(trim((string)($row['scope_code'] ?? '')));
            $year = (int)($row['periodo_anio'] ?? 0);
            $value = parseFloatLoose((string)($row['valor'] ?? ''));
            if ($scope === '' || $year < $startYearAccess || $value === null || !is_finite($value)) continue;
            if (!isset($scopeMap[$scope])) {
                $scopeLabel = trim((string)($row['scope_nombre'] ?? ''));
                $scopeMap[$scope] = $scopeLabel !== '' ? $scopeLabel : $scope;
                $benchmarkScopes[] = $scope;
            }
            if (!isset($byScopeYear[$scope])) $byScopeYear[$scope] = [];
            $byScopeYear[$scope][$year] = (float)$value;
        }

        if ($isExecCityBenchmark && $focusCodeForBenchmark !== 'CREDITOS_HIPOTECARIOS' && count($annualYearRows) > 0) {
            if (!isset($scopeMap['NACIONAL'])) $scopeMap['NACIONAL'] = 'Nacional';
            if (!in_array('NACIONAL', $benchmarkScopes, true)) $benchmarkScopes[] = 'NACIONAL';
            foreach ($annualYearRows as $yr) {
                $yy = (int)($yr['periodo_anio'] ?? 0);
                $vv = parseFloatLoose((string)($yr['valor'] ?? ''));
                if ($yy < $startYearAccess || $vv === null || !is_finite($vv)) continue;
                if (!isset($byScopeYear['NACIONAL'])) $byScopeYear['NACIONAL'] = [];
                $byScopeYear['NACIONAL'][$yy] = (float)$vv;
            }
        }

        if ($isExecCityBenchmark) {
            $priorityScopes = ['CARTAGENA', 'BARRANQUILLA', 'MONTERIA', 'BOGOTA', 'MEDELLIN', 'NACIONAL'];
            $orderedScopes = [];
            foreach ($priorityScopes as $ps) {
                if (in_array($ps, $benchmarkScopes, true)) $orderedScopes[] = $ps;
            }
            foreach ($benchmarkScopes as $sc) {
                if (!in_array($sc, $orderedScopes, true)) $orderedScopes[] = $sc;
            }
            $benchmarkScopes = $orderedScopes;
        }

        $hasDataByScope = [];
        foreach ($benchmarkScopes as $sc) {
            $hasData = false;
            foreach (($byScopeYear[$sc] ?? []) as $yy => $vv) {
                if ((int)$yy < $startYearAccess) continue;
                if (is_numeric((string)$vv) && is_finite((float)$vv)) {
                    $hasData = true;
                    break;
                }
            }
            $hasDataByScope[$sc] = $hasData;
        }

        $chartScopes = [];
        if ($isExecCityBenchmark) {
            $priorityScopes = ['CARTAGENA', 'BARRANQUILLA', 'MONTERIA', 'BOGOTA', 'MEDELLIN', 'NACIONAL'];
            foreach ($priorityScopes as $ps) {
                if (($hasDataByScope[$ps] ?? false) === true) $chartScopes[] = $ps;
            }
            foreach ($benchmarkScopes as $sc) {
                if (($hasDataByScope[$sc] ?? false) !== true) {
                    $accessBenchmarkMissingScopes[] = (string)($scopeMap[$sc] ?? $sc);
                }
            }
            $accessBenchmarkMissingScopes = array_values(array_unique($accessBenchmarkMissingScopes));
        } else {
            foreach ($benchmarkScopes as $sc) {
                if (($hasDataByScope[$sc] ?? false) === true) $chartScopes[] = $sc;
            }
        }

        $yearsSet = [];
        foreach ($chartScopes as $sc) {
            foreach (($byScopeYear[$sc] ?? []) as $yy => $_) $yearsSet[(int)$yy] = true;
        }
        $years = array_keys($yearsSet);
        sort($years);
        $accessBenchmarkLabels = array_map(static fn(int $y): string => (string)$y, $years);
        $accAll = [];
        foreach ($chartScopes as $sc) {
            $serie = [];
            foreach ($years as $y) {
                if (isset($byScopeYear[$sc][$y])) {
                    $val = (float)$byScopeYear[$sc][$y];
                    $serie[] = $val;
                    $accAll[] = $val;
                } else {
                    $serie[] = null;
                }
            }
            $accessBenchmarkSeries[] = [
                'code' => $sc,
                'name' => (string)($scopeMap[$sc] ?? $sc),
                'values' => $serie,
            ];
        }
        $isPercentUnit = str_contains((string)$focusUnit, '%') || isIpcCityBenchmarkCode($focusCodeForBenchmark);
        if ($isPercentUnit) {
            [$accessBenchmarkYMin, $accessBenchmarkYMax] = computeChartBounds($accAll, true, 0.0, 100.0);
        } else {
            [$accessBenchmarkYMin, $accessBenchmarkYMax] = computeChartBounds($accAll, false, 0.0, null);
        }

        if ($focusCodeForBenchmark === 'COSTO_TOTAL_EDIF_CART') {
            $startYearUnified = (int)date('Y') - 4;
            $endYearUnified = (int)date('Y');
            $yearsUnified = [];
            for ($yy = $startYearUnified; $yy <= $endYearUnified; $yy++) {
                $yearsUnified[] = (int)$yy;
            }

            $layerSeries = [];
            $allUnifiedValues = [];
            $nationalFallbackMap = indicatorAnnualCloseMap($mysqli, (int)$indicatorId, $startYearUnified, $endYearUnified);
            $cityDefs = [
                ['code' => 'NACIONAL', 'name' => 'Nacional'],
                ['code' => 'CARTAGENA', 'name' => 'Cartagena'],
                ['code' => 'BARRANQUILLA', 'name' => 'Barranquilla'],
                ['code' => 'MONTERIA', 'name' => 'Monteria'],
                ['code' => 'BOGOTA', 'name' => 'Bogota'],
                ['code' => 'MEDELLIN', 'name' => 'Medellin'],
            ];
            foreach ($cityDefs as $def) {
                $code = (string)$def['code'];
                $values = [];
                $valid = 0;
                foreach ($yearsUnified as $yy) {
                    if (isset($byScopeYear[$code][$yy]) && is_finite((float)$byScopeYear[$code][$yy])) {
                        $v = (float)$byScopeYear[$code][$yy];
                        $values[] = $v;
                        $allUnifiedValues[] = $v;
                        $valid++;
                    } elseif ($code === 'NACIONAL' && isset($nationalFallbackMap[$yy]['value']) && is_finite((float)$nationalFallbackMap[$yy]['value'])) {
                        $v = (float)$nationalFallbackMap[$yy]['value'];
                        $values[] = $v;
                        $allUnifiedValues[] = $v;
                        $valid++;
                    } else {
                        $values[] = null;
                    }
                }
                if ($valid > 0) {
                    $layerSeries[] = [
                        'code' => $code,
                        'name' => (string)$def['name'],
                        'values' => $values,
                    ];
                } else {
                    $icocedUnifiedMissingSeries[] = (string)$def['name'];
                }
            }

            if (!isset($byScopeYear['CARTAGENA']) || count((array)($byScopeYear['CARTAGENA'] ?? [])) === 0) {
                $cartLocalInd = findMacroIndicatorByAreaAndCode($mysqli, (int)$areaId, 'COSTO_TOTAL_EDIF_CART_LOCAL');
                $cartLocalId = (int)($cartLocalInd['id'] ?? 0);
                if ($cartLocalId > 0) {
                    $cartLocalMap = indicatorAnnualCloseMap($mysqli, $cartLocalId, $startYearUnified, $endYearUnified);
                    $values = [];
                    $valid = 0;
                    foreach ($yearsUnified as $yy) {
                        if (isset($cartLocalMap[$yy]['value']) && is_finite((float)$cartLocalMap[$yy]['value'])) {
                            $v = (float)$cartLocalMap[$yy]['value'];
                            $values[] = $v;
                            $allUnifiedValues[] = $v;
                            $valid++;
                        } else {
                            $values[] = null;
                        }
                    }
                    if ($valid > 0) {
                        $layerSeries[] = [
                            'code' => 'COSTO_TOTAL_EDIF_CART_LOCAL',
                            'name' => 'Cartagena (serie local)',
                            'values' => $values,
                        ];
                    }
                }
            }

            $componentDefs = [
                ['code' => 'COSTO_MATERIALES', 'name' => 'Materiales Cartagena'],
                ['code' => 'COSTO_MANO_OBRA_CART', 'name' => 'Mano de obra Cartagena'],
                ['code' => 'COSTO_CEMENTO_CART', 'name' => 'Cemento Cartagena'],
                ['code' => 'COSTO_ACERO_CORR_CART', 'name' => 'Acero corrugado Cartagena'],
                ['code' => 'COSTO_CONCRETO_CART', 'name' => 'Concreto comun Cartagena'],
            ];
            foreach ($componentDefs as $def) {
                $compInd = findMacroIndicatorByAreaAndCode($mysqli, (int)$areaId, (string)$def['code']);
                $compId = (int)($compInd['id'] ?? 0);
                if ($compId <= 0) continue;
                $annualMap = indicatorAnnualCloseMap($mysqli, $compId, $startYearUnified, $endYearUnified);
                $values = [];
                $valid = 0;
                foreach ($yearsUnified as $yy) {
                    if (isset($annualMap[$yy]['value']) && is_finite((float)$annualMap[$yy]['value'])) {
                        $v = (float)$annualMap[$yy]['value'];
                        $values[] = $v;
                        $allUnifiedValues[] = $v;
                        $valid++;
                    } else {
                        $values[] = null;
                    }
                }
                if ($valid > 0) {
                    $layerSeries[] = [
                        'code' => (string)$def['code'],
                        'name' => (string)$def['name'],
                        'values' => $values,
                    ];
                }
            }

            $cityBarDefs = [
                ['code' => 'CARTAGENA', 'name' => 'Cartagena'],
                ['code' => 'BARRANQUILLA', 'name' => 'Barranquilla'],
                ['code' => 'MONTERIA', 'name' => 'Monteria'],
                ['code' => 'BOGOTA', 'name' => 'Bogota'],
                ['code' => 'MEDELLIN', 'name' => 'Medellin'],
            ];
            $cityBarSeries = [];
            $cityBarAllValues = [];
            foreach ($cityBarDefs as $def) {
                $code = (string)$def['code'];
                $values = [];
                $valid = 0;
                foreach ($yearsUnified as $yy) {
                    if (isset($byScopeYear[$code][$yy]) && is_finite((float)$byScopeYear[$code][$yy])) {
                        $v = (float)$byScopeYear[$code][$yy];
                        $values[] = $v;
                        $cityBarAllValues[] = $v;
                        $valid++;
                    } else {
                        $values[] = null;
                    }
                }
                if ($valid > 0) {
                    $cityBarSeries[] = [
                        'code' => $code,
                        'name' => (string)$def['name'],
                        'values' => $values,
                    ];
                } else {
                    $icocedCityBarMissingSeries[] = (string)$def['name'];
                }
            }
            if (count($cityBarSeries) > 0) {
                $showIcocedCityBarBlock = true;
                $icocedCityBarLabels = array_map(static fn(int $y): string => (string)$y, $yearsUnified);
                $icocedCityBarSeries = $cityBarSeries;
                [$icocedCityBarYMin, $icocedCityBarYMax] = computeChartBounds($cityBarAllValues, true, -20.0, 35.0);
            }

            if (count($layerSeries) > 0) {
                $showIcocedUnifiedBlock = true;
                $icocedUnifiedLabels = array_map(static fn(int $y): string => (string)$y, $yearsUnified);
                $icocedUnifiedSeries = $layerSeries;
                [$icocedUnifiedYMin, $icocedUnifiedYMax] = computeChartBounds($allUnifiedValues, true, -20.0, 35.0);
                $currentYearLabel = (string)date('Y');
                if (in_array($currentYearLabel, $icocedUnifiedLabels, true)) {
                    $icocedUnifiedCurrentYearLabel = $currentYearLabel;
                    // En ano en curso el dato es avance observado (corte parcial), no cierre anual.
                    $icocedUnifiedCurrentYearIsPartial = true;
                }
                // Se consolida ICOCED en un solo grafico para lectura ejecutiva.
                $showAccessBenchmarkBlock = false;
                $showIcocedLayersBlock = false;
            }
        }

        $primaryMap = $byScopeYear[$accessPrimaryScopeCode] ?? [];
        ksort($primaryMap);
        $prevVal = null;
        foreach ($primaryMap as $year => $value) {
            $yoy = null;
            if ($prevVal !== null && abs((float)$prevVal) > 0.000001) {
                $yoy = ((float)$value / (float)$prevVal - 1.0) * 100.0;
            }
            $accessCartagenaAnnualRows[] = [
                'year' => (int)$year,
                'value' => (float)$value,
                'yoy' => $yoy,
            ];
            $prevVal = (float)$value;
        }
        usort($accessCartagenaAnnualRows, static fn(array $a, array $b): int => ((int)$b['year']) <=> ((int)$a['year']));
    }
}

$semesterRows = [];
if ($focusIndicator !== null && $focusPeriodicity === 'trimestral') {
    $yearQuarter = [];
    foreach ($seriesWindow as $row) {
        $y = (int)($row['periodo_anio'] ?? 0);
        $q = (int)($row['periodo_trimestre'] ?? 0);
        if ($y <= 0 || $q < 1 || $q > 4) continue;
        if (!isset($yearQuarter[$y])) $yearQuarter[$y] = [];
        $yearQuarter[$y][$q] = (float)($row['valor'] ?? 0.0);
    }
    foreach ($yearQuarter as $y => $quarters) {
        $h1Vals = [];
        $h2Vals = [];
        foreach ([1, 2] as $q) if (isset($quarters[$q])) $h1Vals[] = (float)$quarters[$q];
        foreach ([3, 4] as $q) if (isset($quarters[$q])) $h2Vals[] = (float)$quarters[$q];
        $h1 = count($h1Vals) > 0 ? array_sum($h1Vals) / count($h1Vals) : null;
        $h2 = count($h2Vals) > 0 ? array_sum($h2Vals) / count($h2Vals) : null;
        $avg = array_sum(array_values($quarters)) / max(1, count($quarters));
        $semesterRows[] = [
            'anio' => (int)$y,
            'h1' => $h1,
            'h2' => $h2,
            'avg' => $avg,
            'delta' => ($h1 !== null && $h2 !== null) ? ($h2 - $h1) : null,
        ];
    }
    usort($semesterRows, static fn(array $a, array $b): int => ((int)$b['anio']) <=> ((int)$a['anio']));
}

$hideMainChartForIcoced = $showIcocedUnifiedBlock
    && strtoupper(trim((string)$focusCode)) === 'COSTO_TOTAL_EDIF_CART';
$focusSourceType = $focusIndicator !== null
    ? strtolower(trim((string)($focusIndicator['fuente_tipo'] ?? 'manual')))
    : 'manual';
$isFocusManualSource = $focusIndicator !== null && $focusSourceType === 'manual';
$hasFocusSeries = count($seriesRowsDesc) > 0;
$showManualQuickEntry = $focusIndicator !== null && $isFocusManualSource && !$hasFocusSeries;
$manualEntryDetailsOpen = $showTechTools || $showManualQuickEntry;
$manualQuickYear = (int)date('Y');
$manualQuickMonth = (int)date('n');
$manualQuickQuarter = (int)ceil($manualQuickMonth / 3);

?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Contexto Macroeconomico - <?php echo h($areaName); ?></title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <style>
    :root { --ink:#0f2342; --line:#d8e2f0; --bg:#eef3fa; --hero:#123e72; --hero2:#0f2f56; }
    body { background: radial-gradient(900px 400px at 0% -10%, #e6efff 0%, transparent 50%), var(--bg); color:var(--ink); }
    .wrap { max-width: 1240px; margin: 22px auto; padding: 0 14px; }
    .hero { background: linear-gradient(140deg, var(--hero), var(--hero2)); color:#eff6ff; border-radius: 18px; border:1px solid #215185; padding: 20px; box-shadow:0 14px 30px rgba(9,25,46,.18); }
    .hero p { margin: .15rem 0 0; color: #cfe0f5; }
    .panel { border:1px solid var(--line); border-radius:16px; background:#fff; padding:14px; box-shadow:0 8px 18px rgba(17,34,61,.07); }
    .kpi { border:1px solid var(--line); border-radius:12px; background:#fff; padding:12px; height:100%; }
    .kpi .label { font-size:.79rem; color:#5d708f; text-transform:uppercase; font-weight:700; }
    .kpi .value { font-size:1.45rem; font-weight:800; line-height:1.15; }
    .indicator-list { max-height: 720px; overflow:auto; padding-right:4px; }
    .index-group {
      border: 1px solid #d8e2f0;
      border-radius: 12px;
      background: #f6f9ff;
      overflow: hidden;
    }
    .index-group + .index-group { margin-top: 8px; }
    .index-group[open] { background: #ffffff; }
    .index-group-title {
      font-weight: 800;
      color: #17365f;
      display: grid;
      grid-template-columns: 1fr auto;
      align-items: center;
      gap: 6px;
      font-size: .91rem;
      cursor: pointer;
      list-style: none;
      margin: 0;
      padding: 8px 10px;
      user-select: none;
    }
    .index-group-title::-webkit-details-marker { display: none; }
    .index-group-title::marker { content: ""; }
    .index-group-title .label {
      min-width: 0;
      white-space: normal;
      overflow-wrap: anywhere;
      line-height: 1.2;
      order: 1;
    }
    .index-group-title::after {
      display: none;
    }
    .index-group-icon {
      width: 9px;
      height: 9px;
      border-right: 2px solid #3b5f8d;
      border-bottom: 2px solid #3b5f8d;
      transform: rotate(45deg);
      transition: transform .2s ease;
      flex: 0 0 9px;
      margin-left: 4px;
      margin-right: 0;
      order: 2;
    }
    .index-group[open] .index-group-icon {
      transform: rotate(225deg);
      margin-top: 4px;
    }
    .index-items {
      list-style: none;
      margin: 0;
      padding: 3px 6px 8px 6px;
      background: #fff;
      border-top: 1px solid #e3ebf6;
    }
    .index-item { margin: 4px 0; }
    .index-link {
      color: #163156;
      text-decoration: none;
      display: flex;
      align-items: flex-start;
      gap: 8px;
      border-radius: 8px;
      padding: 4px 6px;
    }
    .index-link .bullet {
      font-size: 1rem;
      line-height: 1;
      color: #193f6f;
      width: 14px;
      flex: 0 0 14px;
      text-align: center;
      margin-top: 2px;
    }
    .index-link .content {
      flex: 1;
      min-width: 0;
      display: flex;
      flex-direction: column;
      gap: 1px;
    }
    .index-link .line {
      display: flex;
      align-items: center;
      gap: 8px;
      min-width: 0;
    }
    .index-link .text {
      font-size: .95rem;
      line-height: 1.25;
      min-width: 0;
    }
    .index-link .dots {
      flex: 1;
      border-bottom: 1px dotted #a5b7ce;
      opacity: .85;
      min-width: 14px;
    }
    .index-link .meta {
      font-size: .72rem;
      color: #6c819d;
      line-height: 1.1;
      padding-left: 1px;
    }
    .index-link.active {
      background: #eaf2ff;
      color: #0f3f7a;
      font-weight: 700;
      border: 1px solid #bfd4ef;
    }
    .index-link.active .meta { color: #2f5683; }
    .index-link:hover {
      background: #f4f8ff;
      color: #0f3f7a;
    }
    .period-chip { border:1px solid #c9d8ea; background:#f3f8ff; border-radius:999px; padding:2px 8px; font-size:.75rem; color:#345e8d; font-weight:700; }
    .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
    .chart-wrap { border:1px dashed #c4d3e7; border-radius:12px; padding:12px; background:linear-gradient(180deg,#fbfdff 0%,#f5f8fc 100%); min-height:320px; }
    .chart-canvas-host { position: relative; width: 100%; height: 360px; min-height: 300px; }
    .chart-canvas-host canvas { width: 100% !important; height: 100% !important; display: block; }
    @media (max-width: 768px) {
      .chart-canvas-host { height: 300px; min-height: 260px; }
    }
    .table td, .table th { vertical-align: middle; }
    .small-note { font-size: .85rem; color:#5d708f; }
    .exec-kpi { border:1px solid var(--line); border-radius:12px; background:#f9fcff; padding:10px 12px; }
    .exec-kpi .t { font-size:.74rem; text-transform:uppercase; color:#617898; font-weight:700; }
    .exec-kpi .v { font-size:1.3rem; font-weight:800; line-height:1.15; }
    .exec-box { border:1px solid #d7e1ee; border-radius:12px; background:#fff; padding:10px 12px; }
    .exec-title { font-size:.8rem; text-transform:uppercase; color:#587194; font-weight:800; letter-spacing:.03em; }
    .academy-box { border:1px solid #c6d9f3; border-radius:12px; background:linear-gradient(180deg,#f6fbff 0%,#eef6ff 100%); padding:10px 12px; }
    .academy-box .title { font-size:.8rem; text-transform:uppercase; color:#2b5f95; font-weight:800; letter-spacing:.03em; margin-bottom:4px; }
    .trend-badge { display:inline-block; border-radius:999px; padding:4px 10px; font-size:.78rem; font-weight:700; }
    .trend-badge.success { background:#e8f7ee; color:#116e3a; border:1px solid #bfe8ce; }
    .trend-badge.warning { background:#fff8e9; color:#8a5a00; border:1px solid #f3d9a4; }
    .trend-badge.danger { background:#fff0f0; color:#9d2424; border:1px solid #f2c3c3; }
    .trend-badge.secondary { background:#eef2f7; color:#4f637b; border:1px solid #d3dde8; }
    .decision-badge { display:inline-block; border-radius:999px; padding:3px 9px; font-size:.74rem; font-weight:800; text-transform:uppercase; letter-spacing:.02em; }
    .decision-badge.success { background:#e8f7ee; color:#116e3a; border:1px solid #bfe8ce; }
    .decision-badge.warning { background:#fff7df; color:#7d5a00; border:1px solid #f0df9e; }
    .decision-badge.danger { background:#fff0f0; color:#9d2424; border:1px solid #f2c3c3; }
    .study-form-grid .form-label { font-size:.78rem; color:#5d708f; font-weight:700; margin-bottom:3px; }
  </style>
</head>
<body>
  <main class="wrap">
    <section class="hero mb-3">
      <div class="d-flex flex-wrap justify-content-between gap-3 align-items-start">
        <div>
          <h1 class="h4 mb-1">Contexto Macroeconomico</h1>
          <p>Area: <strong><?php echo h($areaName); ?></strong> | Modulo para indicadores pais y mercado inmobiliario.</p>
        </div>
        <div class="d-flex gap-2">
          <a class="btn btn-light btn-sm" href="dashboard_gerencial.php?area_id=<?php echo (int)$areaId; ?><?php echo $isAreaLocked ? '&lock_area=1' : ''; ?>">Volver al Dashboard</a>
          <?php if ($isMacroAreaContext): ?>
            <form method="post" class="d-inline">
              <input type="hidden" name="area_id" value="<?php echo (int)$areaId; ?>">
              <input type="hidden" name="lock_area" value="<?php echo $isAreaLocked ? '1' : '0'; ?>">
              <input type="hidden" name="tools_mode" value="<?php echo h($toolsMode); ?>">
              <input type="hidden" name="safe" value="<?php echo $macroSafeMode ? '1' : '0'; ?>">
              <input type="hidden" name="focus_indicator_id" value="<?php echo (int)$indicatorId; ?>">
              <input type="hidden" name="seed_sync_focus" value="1">
              <input type="hidden" name="action" value="seed_defaults">
              <button class="btn btn-warning btn-sm" title="Carga el catalogo sugerido e intenta sincronizar el indicador seleccionado (solo flujo ligero).">Cargar base + dato inicial</button>
            </form>
          <?php endif; ?>
        </div>
      </div>
      <form method="get" class="row g-2 mt-2 align-items-end">
        <input type="hidden" name="lock_area" value="<?php echo $isAreaLocked ? '1' : '0'; ?>">
        <input type="hidden" name="tools_mode" value="<?php echo h($toolsMode); ?>">
        <?php if ($showTechTools): ?>
          <input type="hidden" name="modo_tecnico" value="1">
        <?php endif; ?>
        <div class="col-md-4">
          <label class="form-label text-light mb-1">Area</label>
          <select class="form-select" name="area_id" <?php echo $isAreaLocked ? 'disabled' : ''; ?>>
            <?php foreach ($areas as $row): ?>
              <option value="<?php echo (int)$row['id']; ?>" <?php echo ((int)$row['id'] === $areaId) ? 'selected' : ''; ?>><?php echo h((string)$row['nombre']); ?></option>
            <?php endforeach; ?>
          </select>
          <?php if ($isAreaLocked): ?>
            <div class="small text-light mt-1">Area fijada desde el index.</div>
          <?php endif; ?>
        </div>
        <div class="col-md-2"><button class="btn btn-outline-light w-100">Cambiar area</button></div>
      </form>
    </section>

    <?php if ($flash !== null && is_array($flash)): ?>
      <div class="alert alert-<?php echo h((string)($flash['type'] ?? 'info')); ?>"><?php echo h((string)($flash['text'] ?? '')); ?></div>
    <?php endif; ?>
    <?php if ($macroSafeMode): ?>
      <div class="alert alert-warning">
        Modo seguro activo: se cargan solo bloques esenciales para evitar sobrecarga del hosting.
        La actualizacion masiva queda bloqueada en este modo (usa sincronizacion indicador por indicador).
        <a href="<?php
          $safeOff = 'macro_contexto.php?area_id=' . (int)$areaId;
          if ($isAreaLocked) $safeOff .= '&lock_area=1';
          if ($indicatorId > 0) $safeOff .= '&indicator_id=' . (int)$indicatorId;
          if ($toolsMode === 'directivo') $safeOff .= '&tools_mode=directivo';
          if ($showTechTools) $safeOff .= '&modo_tecnico=1';
          if ($creditosTabRaw !== '') $safeOff .= '&creditos_tab=' . urlencode($creditosTab);
          echo h($safeOff);
        ?>">Salir de modo seguro</a>
      </div>
    <?php endif; ?>

    <section class="panel mb-3">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
        <h2 class="h6 mb-0">Indicadores macro por area</h2>
        <div class="d-flex gap-2">
          <button type="button" class="btn btn-outline-primary btn-sm" id="newIndicatorBtn">Nuevo indicador</button>
          <?php
            $auditParams = ['area_id' => (int)$areaId];
            if ($isAreaLocked) $auditParams['lock_area'] = 1;
            if ($indicatorId > 0) $auditParams['indicator_id'] = (int)$indicatorId;
            if ($toolsMode === 'directivo') $auditParams['tools_mode'] = 'directivo';
            $auditUrl = 'macro_auditoria_fuentes.php?' . http_build_query($auditParams);
          ?>
          <a class="btn btn-outline-secondary btn-sm" href="<?php echo h($auditUrl); ?>">Auditoria fuentes</a>
          <form method="post" class="d-inline">
            <input type="hidden" name="action" value="refresh_all">
            <input type="hidden" name="area_id" value="<?php echo (int)$areaId; ?>">
            <input type="hidden" name="lock_area" value="<?php echo $isAreaLocked ? '1' : '0'; ?>">
            <input type="hidden" name="tools_mode" value="<?php echo h($toolsMode); ?>">
            <input type="hidden" name="safe" value="<?php echo $macroSafeMode ? '1' : '0'; ?>">
            <input type="hidden" name="focus_indicator_id" value="<?php echo (int)$indicatorId; ?>">
            <button class="btn btn-primary btn-sm" <?php echo ($macroSafeMode && $isMacroAreaContext) ? 'disabled title="Deshabilitado en modo seguro"' : ''; ?>>Actualizar fuentes</button>
          </form>
        </div>
      </div>
      <div class="small-note mb-3">`manual`: solo carga manual. `json`: sincroniza serie (ultimos 10 anos) desde API/fuente JSON (incluye fechas texto o timestamp epoch). `regex`: trae el ultimo valor desde URL. `dane_pib_xlsx`: sincroniza serie trimestral (ultimos 10 anos) de Construccion + Actividades inmobiliarias desde DANE. `dane_ipvn_xlsx`: sincroniza serie trimestral IPVN total desde anexos oficiales DANE. `dane_elic_xlsx`: sincroniza serie mensual de licencias (base Nacional + benchmark territorial) desde anexo ELIC municipal oficial y actualiza ciclo 41/42/43 (nacional + proxy Cartagena con calidad). `dane_icoced_xlsx`: sincroniza ICOCED integral (base Nacional, capas Cartagena de total/materiales/mano de obra/insumos y comparativo anual de ciudades). `dane_fivi_mun_xlsx`: sincroniza creditos hipotecarios trimestrales de Cartagena y comparativo anual de ciudades desde anexo FIVI municipal oficial. `fred_csv`: sincroniza serie historica desde CSV oficial publicado en FRED/OECD. `banrep_dataserie`: sincroniza series oficiales de BanRep (por ejemplo tasa de politica monetaria o IPVU), segun la configuracion del indicador.</div>

      <div class="row g-3">
        <div class="col-xl-3">
          <div class="indicator-list">
            <?php if (count($indicators) === 0): ?>
              <div class="alert alert-warning mb-0">No hay indicadores macro creados para esta area. Usa <strong>Cargar base sugerida</strong> para iniciar.</div>
            <?php endif; ?>
            <?php $sidebarRemesasAbsoluteShown = false; ?>
            <?php foreach ($indicatorIndexGroups as $catName => $groupItems): ?>
              <?php
                $groupHasActive = false;
                foreach ($groupItems as $groupCheck) {
                    if ((int)($groupCheck['id'] ?? 0) === $indicatorId) {
                        $groupHasActive = true;
                        break;
                    }
                }
              ?>
              <details class="index-group index-accordion" data-accordion="indicator-groups" <?php echo $groupHasActive ? 'open' : ''; ?>>
                <summary class="index-group-title">
                  <span class="label"><?php echo h((string)$catName); ?></span>
                  <span class="index-group-icon" aria-hidden="true"></span>
                </summary>
                <ul class="index-items">
                  <?php foreach ($groupItems as $ind): ?>
                    <?php
                      $indId = (int)$ind['id'];
                      $indCode = strtoupper((string)($ind['codigo'] ?? ''));
                      if ($isMacroAreaContext && indicatorLooksLikeAnyRemesas($ind)) {
                          // Ultima barrera anti-duplicados para remesas en menu lateral.
                          if (!indicatorLooksLikeRemesasAbsolute($ind)) continue;
                          if ($preferredRemesasAbsoluteId > 0 && $indId !== $preferredRemesasAbsoluteId) continue;
                          if ($preferredRemesasAbsoluteId <= 0 && $sidebarRemesasAbsoluteShown) continue;
                          $sidebarRemesasAbsoluteShown = true;
                      }
                      $isActive = $indId === $indicatorId;
                      $viewUrlBase = 'macro_contexto.php?area_id=' . (int)$areaId . '&indicator_id=' . $indId
                          . ($isAreaLocked ? '&lock_area=1' : '')
                          . ($toolsMode === 'directivo' ? '&tools_mode=directivo' : '')
                          . ($showTechTools ? '&modo_tecnico=1' : '')
                          . ($macroSafeMode ? '&safe=1' : '');
                      $updatedLabel = 'Sin datos';
                      if (isset($latestByIndicator[$indId]) && is_array($latestByIndicator[$indId])) {
                          $latestRow = $latestByIndicator[$indId];
                          $rawObserved = trim((string)($latestRow['observado_en'] ?? ''));
                          if ($rawObserved !== '') {
                              $tsObserved = strtotime($rawObserved);
                              if ($tsObserved !== false) $updatedLabel = date('Y-m-d', $tsObserved);
                              else $updatedLabel = substr($rawObserved, 0, 10);
                          } else {
                              $rawRef = trim((string)($latestRow['fecha_referencia'] ?? ''));
                              if ($rawRef !== '') {
                                  $tsRef = strtotime($rawRef);
                                  if ($tsRef !== false) $updatedLabel = date('Y-m-d', $tsRef);
                                  else $updatedLabel = substr($rawRef, 0, 10);
                              }
                          }
                      }
                    ?>
                    <?php if ($indCode === 'CREDITOS_HIPOTECARIOS'): ?>
                      <?php
                        $viewUrlResumen = $viewUrlBase . '&creditos_tab=resumen';
                        $viewUrlDetalle = $viewUrlBase . '&creditos_tab=detalle';
                        $isResumenActive = $isActive && $creditosTab === 'resumen';
                        $isDetalleActive = $isActive && $creditosTab === 'detalle';
                      ?>
                      <li class="index-item">
                        <a class="index-link <?php echo $isResumenActive ? 'active' : ''; ?>" href="<?php echo h($viewUrlResumen); ?>">
                          <span class="bullet">&bull;</span>
                          <span class="content">
                            <span class="line">
                              <span class="text"><?php echo h((string)$ind['nombre']); ?> (Resumen)</span>
                              <span class="dots"></span>
                            </span>
                            <span class="meta">Actualizado: <?php echo h($updatedLabel); ?></span>
                          </span>
                        </a>
                      </li>
                      <li class="index-item">
                        <a class="index-link <?php echo $isDetalleActive ? 'active' : ''; ?>" href="<?php echo h($viewUrlDetalle); ?>">
                          <span class="bullet">&bull;</span>
                          <span class="content">
                            <span class="line">
                              <span class="text"><?php echo h((string)$ind['nombre']); ?> (Detalle)</span>
                              <span class="dots"></span>
                            </span>
                            <span class="meta">Actualizado: <?php echo h($updatedLabel); ?></span>
                          </span>
                        </a>
                      </li>
                    <?php else: ?>
                      <li class="index-item">
                        <a class="index-link <?php echo $isActive ? 'active' : ''; ?>" href="<?php echo h($viewUrlBase); ?>">
                          <span class="bullet">&bull;</span>
                          <span class="content">
                            <span class="line">
                              <span class="text"><?php echo h((string)$ind['nombre']); ?></span>
                              <span class="dots"></span>
                            </span>
                            <span class="meta">Actualizado: <?php echo h($updatedLabel); ?></span>
                          </span>
                        </a>
                      </li>
                    <?php endif; ?>
                  <?php endforeach; ?>
                </ul>
              </details>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="col-xl-9">
          <?php if ($focusIndicator === null): ?>
            <div class="alert alert-info mb-0">Selecciona o crea un indicador para ver su historico y proyecciones.</div>
          <?php else: ?>
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
              <div>
                <h3 class="h5 mb-1"><?php echo h((string)$focusIndicator['nombre']); ?></h3>
                <div class="small text-muted">
                  Codigo: <span class="mono"><?php echo h((string)$focusIndicator['codigo']); ?></span>
                  | Categoria: <?php echo h((string)$focusIndicator['categoria']); ?>
                  | Unidad: <?php echo h((string)$focusIndicator['unidad']); ?>
                </div>
                <div class="small text-muted">Fuente: <?php echo h((string)($focusIndicator['fuente_nombre'] ?? 'Sin definir')); ?> (<?php echo h((string)($focusIndicator['fuente_tipo'] ?? 'manual')); ?>)</div>
                <div class="small text-muted">Ultima actualizacion del dato en sistema: <strong><?php echo h($latestDataUpdatedLabel); ?></strong></div>
                <?php
                  $focusSourceUrl = trim((string)$latestSourceUrl);
                  if ($focusSourceUrl === '') $focusSourceUrl = trim((string)($focusIndicator['fuente_url'] ?? ''));
                ?>
                <?php if ($focusSourceUrl !== ''): ?>
                  <div class="small text-muted">
                    Fuente del ultimo dato registrado:
                    <a target="_blank" rel="noopener" href="<?php echo h($focusSourceUrl); ?>">abrir enlace</a>
                  </div>
                <?php endif; ?>
                <?php if (trim((string)($focusIndicator['notas'] ?? '')) !== ''): ?>
                  <div class="small mt-1"><?php echo h((string)$focusIndicator['notas']); ?></div>
                <?php endif; ?>
              </div>
              <div>
                <?php if ($isFocusManualSource): ?>
                  <a class="btn btn-sm btn-success" href="#carga-manual-rapida">Registrar primer dato</a>
                <?php else: ?>
                  <form method="post" class="d-inline">
                    <input type="hidden" name="action" value="refresh_indicator">
                    <input type="hidden" name="area_id" value="<?php echo (int)$areaId; ?>">
                    <input type="hidden" name="lock_area" value="<?php echo $isAreaLocked ? '1' : '0'; ?>">
                    <input type="hidden" name="safe" value="<?php echo $macroSafeMode ? '1' : '0'; ?>">
                    <input type="hidden" name="indicator_id" value="<?php echo (int)$focusIndicator['id']; ?>">
                    <button class="btn btn-sm btn-outline-warning">Sincronizar indicador</button>
                  </form>
                <?php endif; ?>
                <?php if ($focusSourceUrl !== ''): ?>
                  <a class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener" href="<?php echo h($focusSourceUrl); ?>">
                    <?php echo $latestSourceUrl !== '' ? 'Abrir fuente del ultimo dato' : 'Abrir fuente'; ?>
                  </a>
                <?php endif; ?>
                <a class="btn btn-sm btn-outline-secondary" href="<?php echo h($auditUrl); ?>">Auditoria fuentes</a>
                <button
                  type="button"
                  class="btn btn-sm btn-outline-primary js-edit-ind"
                  data-id="<?php echo (int)$focusIndicator['id']; ?>"
                  data-codigo="<?php echo h((string)$focusIndicator['codigo']); ?>"
                  data-nombre="<?php echo h((string)$focusIndicator['nombre']); ?>"
                  data-categoria="<?php echo h((string)$focusIndicator['categoria']); ?>"
                  data-periodicidad="<?php echo h((string)$focusIndicator['periodicidad']); ?>"
                  data-unidad="<?php echo h((string)$focusIndicator['unidad']); ?>"
                  data-fuente-nombre="<?php echo h((string)($focusIndicator['fuente_nombre'] ?? '')); ?>"
                  data-fuente-url="<?php echo h((string)($focusIndicator['fuente_url'] ?? '')); ?>"
                  data-fuente-tipo="<?php echo h((string)($focusIndicator['fuente_tipo'] ?? 'manual')); ?>"
                  data-json-rows-path="<?php echo h((string)($focusIndicator['json_rows_path'] ?? '')); ?>"
                  data-json-value-path="<?php echo h((string)($focusIndicator['json_value_path'] ?? '')); ?>"
                  data-json-date-path="<?php echo h((string)($focusIndicator['json_date_path'] ?? '')); ?>"
                  data-regex-valor="<?php echo h((string)($focusIndicator['regex_valor'] ?? '')); ?>"
                  data-regex-fecha="<?php echo h((string)($focusIndicator['regex_fecha'] ?? '')); ?>"
                  data-notas="<?php echo h((string)($focusIndicator['notas'] ?? '')); ?>"
                  data-orden-vis="<?php echo (int)($focusIndicator['orden_vis'] ?? 100); ?>"
                  data-activo="<?php echo (int)($focusIndicator['activo'] ?? 1); ?>"
                >Editar indicador</button>
                <?php if ($showTechTools): ?>
                  <form method="post" class="d-inline">
                    <input type="hidden" name="action" value="delete_indicator">
                    <input type="hidden" name="indicator_id" value="<?php echo (int)$focusIndicator['id']; ?>">
                    <input type="hidden" name="area_id" value="<?php echo (int)$areaId; ?>">
                    <input type="hidden" name="lock_area" value="<?php echo $isAreaLocked ? '1' : '0'; ?>">
                    <button class="btn btn-sm btn-outline-danger" onclick="return confirm('Eliminar indicador y su historico?');">Eliminar indicador</button>
                  </form>
                <?php endif; ?>
                <?php if (in_array(strtoupper((string)($focusIndicator['codigo'] ?? '')), ['DEFICIT_HABITACIONAL_CART', 'SATISFACCION_VIVIENDA_CART', 'VENTAS_VIVIENDAS_CART'], true)): ?>
                  <div class="small-note mt-2">
                    Modo incremental seguro: procesa 1 anexo oficial por corrida para evitar caidas del hosting.
                    El estado aparece en el aviso superior despues de sincronizar.
                  </div>
                <?php endif; ?>
              </div>
            </div>

            <?php if ($showMacroStrategicSummary && is_array($macroStrategicSummary) && $isHerramientasIndicator): ?>
              <div class="panel mb-3">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                  <h4 class="h6 mb-0">Resumen ejecutivo integral (6-12 meses)</h4>
                  <div class="d-flex align-items-center gap-2">
                    <span class="decision-badge <?php echo h((string)($macroStrategicSummary['scenario_class'] ?? 'warning')); ?>">
                      <?php echo h((string)($macroStrategicSummary['scenario_label'] ?? 'Crecimiento selectivo')); ?>
                    </span>
                    <span class="decision-badge <?php echo h((string)($macroStrategicSummary['risk_class'] ?? 'warning')); ?>">
                      <?php echo h((string)($macroStrategicSummary['risk_label'] ?? 'Riesgo medio')); ?>
                    </span>
                  </div>
                </div>
                <div class="small-note mb-2">
                  Puntaje consolidado: <strong><?php echo (int)($macroStrategicSummary['score'] ?? 0); ?></strong> |
                  Riesgo: <strong><?php echo (int)($macroStrategicSummary['risk_score'] ?? 50); ?>/100</strong> |
                  <?php echo h((string)($macroStrategicSummary['summary'] ?? '')); ?>
                </div>
                <div class="row g-2">
                  <div class="col-md-6">
                    <div class="exec-kpi h-100">
                      <div class="t">Perspectiva</div>
                      <div class="small mt-2"><?php echo h((string)($macroStrategicSummary['perspective'] ?? '')); ?></div>
                    </div>
                  </div>
                  <div class="col-md-6">
                    <div class="exec-kpi h-100">
                      <div class="t">Camino recomendado</div>
                      <ol class="small mb-0 mt-2">
                        <?php foreach ((array)($macroStrategicSummary['plan'] ?? []) as $line): ?>
                          <li><?php echo h((string)$line); ?></li>
                        <?php endforeach; ?>
                      </ol>
                    </div>
                  </div>
                </div>
                <div class="table-responsive mt-2">
                  <table class="table table-sm mb-2">
                    <thead>
                      <tr>
                        <th>Senal</th>
                        <th>Dato</th>
                        <th>Estado</th>
                        <th>Lectura ejecutiva</th>
                      </tr>
                    </thead>
                    <tbody>
                      <?php foreach ((array)($macroStrategicSummary['signals'] ?? []) as $sg): ?>
                        <?php
                          $sgTone = (string)($sg['tone'] ?? 'secondary');
                          $sgClass = in_array($sgTone, ['success', 'warning', 'danger', 'secondary'], true) ? $sgTone : 'secondary';
                        ?>
                        <tr>
                          <td><?php echo h((string)($sg['name'] ?? '')); ?></td>
                          <td><?php echo h((string)($sg['value_text'] ?? 'N/D')); ?></td>
                          <td><span class="trend-badge <?php echo h($sgClass); ?>"><?php echo h((string)($sg['state'] ?? 'Vigilancia')); ?></span></td>
                          <td><?php echo h((string)($sg['reading'] ?? '')); ?></td>
                        </tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
                <div class="row g-2">
                  <div class="col-md-6">
                    <div class="exec-kpi h-100">
                      <div class="t">Disparadores de cambio de escenario</div>
                      <ul class="small-note mb-0 mt-2">
                        <?php foreach ((array)($macroStrategicSummary['triggers'] ?? []) as $tg): ?>
                          <li><?php echo h((string)$tg); ?></li>
                        <?php endforeach; ?>
                      </ul>
                    </div>
                  </div>
                  <div class="col-md-6">
                    <div class="exec-kpi h-100">
                      <div class="t">Uso recomendado</div>
                      <div class="small mt-2">
                        Este bloque resume todas las variables macro en una sola ruta de decision.
                        Revisa el semaforo semanalmente y ajusta precio, captacion e inversion segun el escenario activo.
                      </div>
                    </div>
                  </div>
                </div>
              </div>
            <?php endif; ?>

            <?php if ($showExternalFlowBlock): ?>
              <div class="panel mb-3">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                  <h4 class="h6 mb-0">Comportamiento conjunto: Remesas e IED</h4>
                  <span class="small text-muted">Ultimos 10 anos</span>
                </div>
                <div class="small-note mb-2">
                  Bloque para lectura comercial: remesas absolutas del pais, PIB nominal en formato corto, relacion remesas/PIB e IED neta.
                </div>
                <?php if (count($externalFlowRows) > 0): ?>
                  <div class="table-responsive mb-2">
                    <table class="table table-sm mb-0">
                      <thead>
                        <tr>
                          <th>Ano</th>
                          <th>Remesas total pais (USD millones)</th>
                          <th>PIB nominal (USD miles de millones)</th>
                          <th>Relacion remesas/PIB</th>
                          <th>IED neta (% PIB)</th>
                        </tr>
                      </thead>
                      <tbody>
                        <?php foreach ($externalFlowRows as $efRow): ?>
                          <tr>
                            <td><?php echo (int)($efRow['year'] ?? 0); ?></td>
                            <td>
                              <?php if (isset($efRow['remesas_usd']) && $efRow['remesas_usd'] !== null): ?>
                                <?php echo number_format(((float)$efRow['remesas_usd']) / 1000000.0, 2, ',', '.'); ?>
                              <?php else: ?>
                                <span class="text-muted">N/D</span>
                              <?php endif; ?>
                            </td>
                            <td>
                              <?php if (isset($efRow['pib_nominal_usd']) && $efRow['pib_nominal_usd'] !== null): ?>
                                <?php echo number_format(((float)$efRow['pib_nominal_usd']) / 1000000000.0, 2, ',', '.'); ?>
                              <?php else: ?>
                                <span class="text-muted">N/D</span>
                              <?php endif; ?>
                            </td>
                            <td>
                              <?php if (isset($efRow['remesas_pct']) && $efRow['remesas_pct'] !== null): ?>
                                <?php echo number_format((float)$efRow['remesas_pct'], 2, ',', '.'); ?>%
                              <?php else: ?>
                                <span class="text-muted">N/D</span>
                              <?php endif; ?>
                            </td>
                            <td>
                              <?php if (isset($efRow['ied_pct']) && $efRow['ied_pct'] !== null): ?>
                                <?php echo number_format((float)$efRow['ied_pct'], 2, ',', '.'); ?>%
                              <?php else: ?>
                                <span class="text-muted">N/D</span>
                              <?php endif; ?>
                            </td>
                          </tr>
                        <?php endforeach; ?>
                      </tbody>
                    </table>
                  </div>
                  <div class="small-note mb-2">Unidad corta: remesas en USD millones; PIB nominal en USD miles de millones.</div>
                <?php else: ?>
                  <div class="small text-muted mb-2">
                    Aun no hay serie anual suficiente para mostrar remesas, PIB nominal e IED en la misma tabla.
                  </div>
                <?php endif; ?>
                <?php if (count($externalFlowRemesasCityRows) > 0): ?>
                  <div class="small text-muted mb-1">
                    <strong>Remesas por ciudad<?php echo $externalFlowRemesasCityYear > 0 ? ' (' . (int)$externalFlowRemesasCityYear . ')' : ''; ?></strong>
                    <?php if ($externalFlowRemesasCityIsPercent): ?>
                      <span class="trend-badge warning">Fuente temporal: % PIB</span>
                    <?php endif; ?>
                  </div>
                  <div class="table-responsive">
                    <table class="table table-sm mb-0">
                      <thead><tr><th>Ciudad / alcance</th><th>Valor absoluto</th></tr></thead>
                      <tbody>
                        <?php foreach ($externalFlowRemesasCityRows as $cityRow): ?>
                          <tr>
                            <td><?php echo h((string)($cityRow['scope_nombre'] ?? ($cityRow['scope_code'] ?? 'N/D'))); ?></td>
                            <td>
                              <?php if ($externalFlowRemesasCityIsPercent): ?>
                                <?php echo number_format((float)($cityRow['valor'] ?? 0.0), 2, ',', '.'); ?>% PIB
                              <?php else: ?>
                                <?php echo number_format(((float)($cityRow['valor'] ?? 0.0)) / 1000000.0, 2, ',', '.'); ?> USD MM
                              <?php endif; ?>
                            </td>
                          </tr>
                        <?php endforeach; ?>
                      </tbody>
                    </table>
                  </div>
                  <?php if ($externalFlowRemesasCityIsPercent): ?>
                    <div class="small-note mt-1">
                      Nota: se detecto comparativo por ciudad en la serie de remesas % PIB. Para estrategia comercial en montos (USD), carga Cartagena y benchmark en el indicador <strong>Remesas recibidas en Colombia (valor absoluto)</strong>.
                    </div>
                  <?php endif; ?>
                <?php else: ?>
                  <div class="small-note mt-2">
                    Remesas por ciudad: aun no hay comparativo anual cargado para el ultimo corte del indicador de valor absoluto. Puedes cargarlo en el bloque de comparativo por ciudad (manual o CSV).
                  </div>
                <?php endif; ?>
              </div>
            <?php endif; ?>

            <?php if (!$isHerramientasIndicator): ?>
              <?php if ($showManualQuickEntry): ?>
                <div id="carga-manual-rapida" class="panel mb-3">
                  <div class="exec-title mb-1">Carga inicial rapida</div>
                  <div class="small-note mb-2">Este indicador esta en modo manual y aun no tiene historico. Registra el primer dato para habilitar graficos y lectura ejecutiva.</div>
                  <form method="post" class="row g-2 align-items-end">
                    <input type="hidden" name="action" value="save_value">
                    <input type="hidden" name="indicator_id" value="<?php echo (int)$focusIndicator['id']; ?>">
                    <input type="hidden" name="focus_indicator_id" value="<?php echo (int)$focusIndicator['id']; ?>">
                    <input type="hidden" name="area_id" value="<?php echo (int)$areaId; ?>">
                    <input type="hidden" name="lock_area" value="<?php echo $isAreaLocked ? '1' : '0'; ?>">
                    <input type="hidden" name="fuente_detalle_value" value="Carga manual inicial">
                    <div class="col-md-2">
                      <label class="form-label">Ano</label>
                      <input class="form-control" type="number" name="periodo_anio" min="2000" max="2100" value="<?php echo (int)$manualQuickYear; ?>" required>
                    </div>
                    <?php if ((string)$focusIndicator['periodicidad'] === 'mensual'): ?>
                      <div class="col-md-2">
                        <label class="form-label">Mes</label>
                        <input class="form-control" type="number" name="periodo_mes" min="1" max="12" value="<?php echo (int)$manualQuickMonth; ?>" required>
                      </div>
                    <?php elseif ((string)$focusIndicator['periodicidad'] === 'trimestral'): ?>
                      <div class="col-md-2">
                        <label class="form-label">Trimestre</label>
                        <input class="form-control" type="number" name="periodo_trimestre" min="1" max="4" value="<?php echo (int)$manualQuickQuarter; ?>" required>
                      </div>
                    <?php endif; ?>
                    <div class="col-md-3">
                      <label class="form-label">Valor</label>
                      <input class="form-control" name="valor" required placeholder="Ej: 47,3">
                    </div>
                    <div class="col-md-2">
                      <label class="form-label">Fecha referencia</label>
                      <input class="form-control" type="date" name="fecha_referencia" value="<?php echo h((string)date('Y-m-d')); ?>">
                    </div>
                    <div class="col-md-3">
                      <label class="form-label">Observaciones</label>
                      <input class="form-control" name="observaciones_value" placeholder="Ej: cierre oficial del mes">
                    </div>
                    <div class="col-md-3">
                      <button class="btn btn-success w-100">Guardar primer dato</button>
                    </div>
                  </form>
                </div>
              <?php endif; ?>
              <div class="row g-2 mb-2">
                <div class="col-md-3">
                  <div class="exec-kpi">
                    <div class="t">Ultimo dato</div>
                    <div class="v"><?php echo $latestValue !== null ? number_format((float)$latestValue, 2, ',', '.') : 'N/D'; ?></div>
                    <div class="small text-muted"><?php echo h($latestLabel); ?> | <?php echo h((string)($focusIndicator['unidad'] ?? '')); ?></div>
                  </div>
                </div>
                <div class="col-md-3">
                  <div class="exec-kpi">
                    <div class="t">Cambio reciente</div>
                    <div class="v"><?php echo $changeVsPrev !== null ? number_format((float)$changeVsPrev, 2, ',', '.') : 'N/D'; ?></div>
                    <div class="small text-muted">Vs periodo anterior</div>
                  </div>
                </div>
                <div class="col-md-3">
                  <div class="exec-kpi">
                    <div class="t">Promedio reciente</div>
                    <div class="v"><?php echo $avgRecent !== null ? number_format((float)$avgRecent, 2, ',', '.') : 'N/D'; ?></div>
                    <div class="small text-muted">Ultima ventana de periodos</div>
                  </div>
                </div>
                <div class="col-md-3">
                  <div class="exec-kpi">
                    <div class="t">Tendencia</div>
                    <div class="mt-1">
                      <span class="trend-badge <?php echo h($trendTone); ?>"><?php echo h($trendLabel); ?></span>
                    </div>
                    <div class="small text-muted mt-1">Delta tendencia: <?php echo $trendDelta !== null ? number_format((float)$trendDelta, 2, ',', '.') : 'N/D'; ?></div>
                  </div>
                </div>
              </div>

              <div class="row g-2 mb-3">
                <div class="col-md-6">
                  <div class="exec-box h-100">
                    <div class="exec-title mb-1">Definicion Ejecutiva</div>
                    <div><?php echo h((string)$execTexts['definicion']); ?></div>
                  </div>
                </div>
                <div class="col-md-6">
                  <div class="exec-box h-100">
                    <div class="exec-title mb-1">Incidencia en Inmobiliario</div>
                    <div><?php echo h((string)$execTexts['incidencia']); ?></div>
                  </div>
                </div>
              </div>
              <div class="academy-box mb-3">
                <div class="title">Lectura academica del indicador</div>
                <div class="small mb-1"><strong>Que mide:</strong> <?php echo h((string)($focusAcademicExecutive['que_mide'] ?? '')); ?></div>
                <div class="small mb-1"><strong>Como leer el numero actual:</strong> <?php echo h((string)($focusAcademicExecutive['lectura'] ?? '')); ?></div>
                <div class="small mb-1">
                  <strong>Alerta operativa:</strong>
                  <span class="trend-badge <?php echo h((string)($focusAcademicExecutive['alert_tone'] ?? 'secondary')); ?>">
                    <?php echo h((string)($focusAcademicExecutive['alert_title'] ?? 'Vigilancia')); ?>
                  </span>
                  <?php echo h((string)($focusAcademicExecutive['alert_text'] ?? '')); ?>
                </div>
                <div class="small mb-0"><strong>Regla practica:</strong> <?php echo h((string)($focusAcademicExecutive['regla'] ?? '')); ?></div>
                                <?php
                                    $focusCategoryRaw = strtoupper(trim((string)($focusIndicator['categoria'] ?? '')));
                                    $showMarketComplementaryAcademy = str_contains($focusCategoryRaw, 'MERCADO INMOBILIARIO');
                                ?>
                                <?php if ($showMarketComplementaryAcademy): ?>
                                    <div class="small mt-2">Las variables complementarias del mercado permiten validar estadisticamente si el precio del inmueble en venta o arriendo se encuentra ajustado a los valores observables del mercado. Para ello, el sistema analiza una muestra de comparables y calcula indicadores de tendencia central, dispersion y consistencia, con el fin de determinar si el activo se ubica dentro de parametros razonables de mercado y aportar mayor objetividad a su evaluacion comercial y financiera.</div>
                                <?php endif; ?>
              </div>

              <?php if ($showGiniAcademicBlock): ?>
                <div class="panel mb-3">
                  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <h4 class="h6 mb-0">Guia academica del Gini nacional</h4>
                    <span class="small text-muted">Indicador estructural anual</span>
                  </div>
                  <div class="row g-2">
                    <div class="col-md-4">
                      <div class="exec-kpi h-100">
                        <div class="t">Que significa</div>
                        <div class="small mt-2">Resume cuan concentrado esta el ingreso en el pais. En escala 0-100: 0 = igualdad perfecta, 100 = concentracion extrema.</div>
                      </div>
                    </div>
                    <div class="col-md-4">
                      <div class="exec-kpi h-100">
                        <div class="t">Que mide</div>
                        <div class="small mt-2">Mide desigualdad de distribucion de ingresos entre hogares, no crecimiento economico ni inflacion.</div>
                      </div>
                    </div>
                    <div class="col-md-4">
                      <div class="exec-kpi h-100">
                        <div class="t">Por que importa</div>
                        <div class="small mt-2">A mayor desigualdad, menor profundidad de demanda solvente; a menor desigualdad, mayor base potencial de compra y absorcion comercial.</div>
                      </div>
                    </div>
                  </div>
                  <div class="row g-2 mt-1">
                    <div class="col-md-4">
                      <div class="exec-kpi h-100">
                        <div class="t">Ultimo ano oficial disponible</div>
                        <div class="v"><?php echo $giniLatestOfficialYear !== null ? (int)$giniLatestOfficialYear : 'N/D'; ?></div>
                        <div class="small text-muted">Serie oficial validada en el sistema</div>
                      </div>
                    </div>
                    <div class="col-md-5">
                      <div class="exec-kpi h-100">
                        <div class="t">Anos pendientes por publicacion</div>
                        <div class="v" style="font-size:1.25rem;"><?php echo h($giniPendingYearsText); ?></div>
                        <div class="small text-muted">Referencia: ultimo ano cerrado <?php echo (int)$giniClosedYearReference; ?></div>
                      </div>
                    </div>
                    <div class="col-md-3">
                      <div class="exec-kpi h-100">
                        <div class="t">Rezago estimado</div>
                        <div class="v"><?php echo $giniPublicationLagYears !== null ? (int)$giniPublicationLagYears : 'N/D'; ?> anos</div>
                        <div class="small text-muted">Ano en curso <?php echo (int)$giniCurrentYear; ?>: en consolidacion</div>
                      </div>
                    </div>
                  </div>
                  <div class="small-note mt-2">
                    Nota metodologica: este indicador anual suele publicarse con rezago. Si un ano aparece pendiente, significa que aun no hay dato oficial consolidado en la fuente para ese corte.
                  </div>
                </div>
              <?php endif; ?>
            <?php endif; ?>
            <?php if ($showHerramientasSection && is_array($herramientasData)): ?>
              <?php
                $toolsBaseUrl = 'macro_contexto.php?area_id=' . (int)$areaId . '&indicator_id=' . (int)$indicatorId
                    . ($isAreaLocked ? '&lock_area=1' : '')
                    . ($showTechTools ? '&modo_tecnico=1' : '');
                $toolsUrlDirectivo = $toolsBaseUrl . '&tools_mode=directivo';
                $toolsUrlCompleto = $toolsBaseUrl . '&tools_mode=completo';
                $insumosAreaId = 0;
                foreach ((array)$areasById as $aIdTmp => $aNameTmp) {
                    $aNorm = strtolower(trim((string)$aNameTmp));
                    if (str_contains($aNorm, 'nuevos') && str_contains($aNorm, 'negocio')) {
                        $insumosAreaId = (int)$aIdTmp;
                        break;
                    }
                }
                $insumosCsvTemplateArriendoUrl = 'gestion_nuevos_negocios_insumos.php?download=plantilla_csv_arriendo'
                    . ($insumosAreaId > 0 ? '&area_id=' . $insumosAreaId : '');
                $insumosCsvTemplateVentasUrl = 'gestion_nuevos_negocios_insumos.php?download=plantilla_csv_ventas'
                    . ($insumosAreaId > 0 ? '&area_id=' . $insumosAreaId : '');
                $insumosCsvTemplateEstanciasUrl = 'gestion_nuevos_negocios_insumos.php?download=plantilla_csv_estancias'
                    . ($insumosAreaId > 0 ? '&area_id=' . $insumosAreaId : '');
                $insumosCargueUrl = 'gestion_nuevos_negocios_insumos.php'
                    . ($insumosAreaId > 0 ? '?area_id=' . $insumosAreaId : '');
              ?>
              <div class="panel mb-3">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                  <h4 class="h6 mb-0">Herramientas</h4>
                  <div class="btn-group btn-group-sm" role="group" aria-label="modo herramientas">
                    <a class="btn <?php echo $isToolsDirectivo ? 'btn-outline-secondary' : 'btn-primary'; ?>" href="<?php echo h($toolsUrlCompleto); ?>">Modo completo</a>
                    <a class="btn <?php echo $isToolsDirectivo ? 'btn-primary' : 'btn-outline-secondary'; ?>" href="<?php echo h($toolsUrlDirectivo); ?>">Modo directivo</a>
                  </div>
                </div>
                <div class="small-note mb-2">
                  Seccion transversal para macroindicadores: traduce lectura tecnica en decision ejecutiva.
                </div>
                <div class="row g-2">
                  <div class="col-md-4">
                    <div class="exec-kpi h-100">
                      <div class="t">1. Accion sugerida</div>
                      <div class="mt-1">
                        <span class="decision-badge <?php echo h((string)($herramientasData['action_class'] ?? 'warning')); ?>">
                          <?php echo h((string)($herramientasData['action_label'] ?? 'MANTEN')); ?>
                        </span>
                      </div>
                      <div class="small mt-2"><?php echo h((string)($herramientasData['action_summary'] ?? '')); ?></div>
                      <div class="small text-muted mt-1">Lectura actual: <?php echo h((string)($herramientasData['latest_text'] ?? 'N/D')); ?></div>
                    </div>
                  </div>
                  <div class="col-md-4">
                    <div class="exec-kpi h-100">
                      <div class="t">2. Riesgo actual</div>
                      <div class="mt-1">
                        <span class="decision-badge <?php echo h((string)($herramientasData['risk_class'] ?? 'warning')); ?>">
                          <?php echo h((string)($herramientasData['risk_label'] ?? 'Riesgo medio')); ?>
                        </span>
                      </div>
                      <div class="small mt-2">Score: <strong><?php echo (int)($herramientasData['risk_score'] ?? 50); ?>/100</strong></div>
                      <?php if (count((array)($herramientasData['risk_drivers'] ?? [])) > 0): ?>
                        <ul class="small-note mb-0 mt-1">
                          <?php foreach ((array)$herramientasData['risk_drivers'] as $drv): ?>
                            <li><?php echo h((string)$drv); ?></li>
                          <?php endforeach; ?>
                        </ul>
                      <?php endif; ?>
                    </div>
                  </div>
                  <div class="col-md-4">
                    <div class="exec-kpi h-100">
                      <div class="t">3. Tareas de la semana</div>
                      <?php if (count((array)($herramientasData['tasks'] ?? [])) > 0): ?>
                        <ol class="small mb-0 mt-2">
                          <?php foreach ((array)$herramientasData['tasks'] as $tsk): ?>
                            <li><?php echo h((string)$tsk); ?></li>
                          <?php endforeach; ?>
                        </ol>
                      <?php else: ?>
                        <div class="small text-muted mt-2">Sin tareas sugeridas.</div>
                      <?php endif; ?>
                    </div>
                  </div>
                </div>
                <div class="row g-2 mt-1">
                  <div class="col-md-8">
                    <div class="exec-kpi h-100">
                      <div class="t">4. Instrumentos de evaluacion</div>
                      <ul class="small-note mb-0 mt-2">
                        <li>Matriz de precio por microzona y tipo de inmueble (captacion, lista y cierre).</li>
                        <li>Ficha de rotacion: visitas, contactos efectivos, conversion y dias de inventario.</li>
                        <li>Control de riesgo: margen neto, vacancia, morosidad y buffer de seguridad.</li>
                        <li>Comite semanal con soporte tecnico: indicador, periodo, fuente y decision aplicada.</li>
                      </ul>
                    </div>
                  </div>
                  <div class="col-md-4">
                    <div class="exec-kpi h-100">
                      <div class="t">Carga masiva de inmuebles</div>
                      <div class="small mt-2">Flujo recomendado: descargar plantilla segun negocio, diligenciar y cargar CSV en bloque.</div>
                      <div class="d-grid gap-2 mt-2">
                        <a class="btn btn-sm btn-outline-primary" href="<?php echo h($insumosCsvTemplateArriendoUrl); ?>">Plantilla arriendo anual</a>
                        <a class="btn btn-sm btn-outline-primary" href="<?php echo h($insumosCsvTemplateVentasUrl); ?>">Plantilla ventas</a>
                        <a class="btn btn-sm btn-outline-secondary" href="<?php echo h($insumosCsvTemplateEstanciasUrl); ?>">Plantilla estancias (futuro)</a>
                        <a class="btn btn-sm btn-primary" href="<?php echo h($insumosCargueUrl); ?>">Ir a insumos y cargar CSV</a>
                      </div>
                    </div>
                  </div>
                </div>
                <div class="panel mt-2">
                  <div class="small text-muted mb-1"><strong>Que deseo hacer (modo macro)</strong></div>
                  <div class="row g-2 align-items-start">
                    <div class="col-md-4">
                      <label class="form-label">Objetivo operativo</label>
                      <select class="form-select form-select-sm" id="macroGoalSelect">
                        <option value="avaluo" selected>Emitir concepto para avaluo</option>
                        <option value="arriendo">Definir precio de arriendo anual</option>
                        <option value="venta">Definir precio de venta</option>
                        <option value="captacion">Priorizar captacion de inmuebles</option>
                        <option value="comite">Preparar comite comercial</option>
                      </select>
                    </div>
                    <div class="col-md-8">
                      <div class="small-note" id="macroGoalGuide">
                        Selecciona un objetivo para ver indicadores minimos, regla de lectura y salida esperada.
                      </div>
                    </div>
                  </div>
                </div>
                <?php if ($isToolsDirectivo): ?>
                  <div class="small-note mt-2"><strong>Modo directivo activo:</strong> se ocultan graficos y detalle tecnico para enfocar accion, riesgo y tareas.</div>
                <?php endif; ?>
              </div>
            <?php endif; ?>

            <div class="<?php echo ($isToolsDirectivo || $isHerramientasIndicator) ? 'd-none' : ''; ?>">
            <?php if ($showActionSemaforo && is_array($actionSemaforoData)): ?>
              <div class="panel mb-3">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                  <h4 class="h6 mb-0">Semaforo de accion automatica (lectura explorador)</h4>
                  <span class="decision-badge <?php echo h((string)($actionSemaforoData['badge_class'] ?? 'warning')); ?>">
                    <?php echo h((string)($actionSemaforoData['action'] ?? 'MANTEN')); ?>
                  </span>
                </div>
                <div class="small-note mb-2">
                  Puntaje consolidado: <strong><?php echo (int)($actionSemaforoData['score'] ?? 0); ?></strong> |
                  <?php echo h((string)($actionSemaforoData['summary'] ?? '')); ?>
                </div>
                <div class="small-note mb-2">
                  Utilidad: convierte indicadores sueltos en una accion concreta de precio/comercial para que el analista no se quede solo en el grafico.
                </div>
                <div class="table-responsive">
                  <table class="table table-sm mb-2">
                    <thead><tr><th>Indicador</th><th>Lectura actual</th><th>Regla</th><th>Estado</th><th>Puntaje</th></tr></thead>
                    <tbody>
                    <?php foreach ((array)($actionSemaforoData['signals'] ?? []) as $sg): ?>
                      <?php
                        $sgPts = (int)($sg['points'] ?? 0);
                        $sgClass = $sgPts > 0 ? 'success' : ($sgPts < 0 ? 'danger' : 'secondary');
                      ?>
                      <tr>
                        <td><strong><?php echo h((string)($sg['name'] ?? '')); ?></strong></td>
                        <td><?php echo h((string)($sg['value_text'] ?? 'N/D')); ?></td>
                        <td class="small"><?php echo h((string)($sg['rule'] ?? '')); ?></td>
                        <td><span class="trend-badge <?php echo h($sgClass); ?>"><?php echo h((string)($sg['state'] ?? 'Neutro')); ?></span></td>
                        <td><?php echo $sgPts > 0 ? '+' . (string)$sgPts : (string)$sgPts; ?></td>
                      </tr>
                    <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
                <div class="small text-muted mb-1"><strong>Plan sugerido inmediato</strong></div>
                <ol class="small mb-0">
                  <?php foreach ((array)($actionSemaforoData['steps'] ?? []) as $stp): ?>
                    <li><?php echo h((string)$stp); ?></li>
                  <?php endforeach; ?>
                </ol>
              </div>
            <?php endif; ?>
            <?php if (strtoupper((string)$focusCode) === 'ACCESIBILIDAD_VIVIENDA' && count($accessibilitySubIndicators) > 0): ?>
              <div class="panel mb-3">
                <h4 class="h6 mb-2">Subindicadores clave de accesibilidad</h4>
                <div class="small-note mb-2">Complementan la lectura principal con enfoque social, habitacional y comercial nacional/territorial frente a benchmark.</div>
                <div class="row g-2">
                  <?php foreach ($accessibilitySubIndicators as $sub): ?>
                    <?php
                      $subId = (int)($sub['id'] ?? 0);
                      $subUrl = 'macro_contexto.php?area_id=' . (int)$areaId . '&indicator_id=' . $subId
                          . ($isAreaLocked ? '&lock_area=1' : '')
                          . ($toolsMode === 'directivo' ? '&tools_mode=directivo' : '')
                          . ($showTechTools ? '&modo_tecnico=1' : '');
                      $subLatest = is_array($sub['latest'] ?? null) ? $sub['latest'] : null;
                      $subValue = $subLatest !== null ? parseFloatLoose((string)($subLatest['valor'] ?? '')) : null;
                      $subYear = $subLatest !== null ? (int)($subLatest['periodo_anio'] ?? 0) : 0;
                    ?>
                    <div class="col-md-6">
                      <a class="index-link" href="<?php echo h($subUrl); ?>">
                        <span class="bullet">&bull;</span>
                        <span class="content">
                          <span class="line">
                            <span class="text"><?php echo h((string)($sub['nombre'] ?? '')); ?></span>
                            <span class="dots"></span>
                          </span>
                          <span class="meta">
                            <?php if ($subValue !== null): ?>
                              Ultimo: <?php echo number_format((float)$subValue, 2, ',', '.'); ?> <?php echo h((string)($sub['unidad'] ?? '')); ?> | <?php echo $subYear > 0 ? (string)$subYear : 'N/D'; ?>
                            <?php else: ?>
                              Sin dato anual cargado.
                            <?php endif; ?>
                          </span>
                        </span>
                      </a>
                    </div>
                  <?php endforeach; ?>
                </div>
              </div>
            <?php endif; ?>
            <?php if ($showAccessibilityMethodBlock && is_array($accessibilityMethodData)): ?>
              <div class="academy-box mb-3">
                <div class="title">Como se construye el indice de accesibilidad (paso a paso)</div>
                <div class="small mb-2">
                  Base metodologica de la ventana actual: <strong><?php echo h((string)($accessibilityMethodData['base_label'] ?? 'N/D')); ?></strong>.
                  Ultimo calculo mostrado: <strong><?php echo h((string)($accessibilityMethodData['latest_label'] ?? 'N/D')); ?></strong>.
                  Ultima actualizacion de fuentes usadas: <strong><?php echo h((string)($accessibilityMethodData['latest_source_update_label'] ?? 'N/D')); ?></strong>.
                </div>
                <div class="small mb-2">
                  <strong>Formula interna del aplicativo:</strong><br>
                  <span class="mono">Indice = 100 x (FactorIngreso acumulado / FactorPrecio acumulado) / CostoFinancieroRelativo</span>
                </div>
                <div class="small mb-2">
                  <span class="mono">FactorPrecio_t = FactorPrecio_(t-1) x (1 + IPVN_t/100)</span><br>
                  <span class="mono">FactorIngreso_t = FactorIngreso_(t-1) x (1 + PIB_anual_t/100)^(1/4)</span><br>
                  <span class="mono">CostoFinancieroRelativo_t = (1 + Tasa_t/100) / (1 + Tasa_base/100)</span>
                </div>
                <div class="small mb-1"><strong>Ejemplo real del ultimo trimestre (con datos usados por el sistema):</strong></div>
                <div class="small mono mb-2">
                  100 x (<?php echo number_format((float)($accessibilityMethodData['income_factor'] ?? 0.0), 4, ',', '.'); ?>
                  / <?php echo number_format((float)($accessibilityMethodData['price_factor'] ?? 0.0), 4, ',', '.'); ?>)
                  / <?php echo number_format((float)($accessibilityMethodData['rate_relative'] ?? 0.0), 4, ',', '.'); ?>
                  = <?php echo number_format((float)($accessibilityMethodData['latest_raw_index'] ?? 0.0), 2, ',', '.'); ?>
                  <?php if (isset($accessibilityMethodData['latest_index']) && is_numeric((string)$accessibilityMethodData['latest_index'])): ?>
                    -> indice final: <?php echo number_format((float)$accessibilityMethodData['latest_index'], 2, ',', '.'); ?>
                  <?php endif; ?>
                </div>
                <div class="small-note mb-2">
                  Descomposicion del ultimo paso: FactorPrecio x <strong><?php echo number_format((float)($accessibilityMethodData['price_step_latest'] ?? 1.0), 6, ',', '.'); ?></strong>,
                  FactorIngreso x <strong><?php echo number_format((float)($accessibilityMethodData['income_step_latest'] ?? 1.0), 6, ',', '.'); ?></strong>,
                  Costo financiero relativo = <strong><?php echo number_format((float)($accessibilityMethodData['rate_factor_latest'] ?? 1.0), 6, ',', '.'); ?></strong>
                  / <strong><?php echo number_format((float)($accessibilityMethodData['base_rate_factor_latest'] ?? 1.0), 6, ',', '.'); ?></strong>.
                </div>
                <?php if (!empty($accessibilityMethodData['latest_index_clipped'])): ?>
                  <div class="small-note mb-2">
                    Nota tecnica: el valor bruto cae fuera de la banda de control [40, 180], por eso el sistema limita el indice final para mantener estabilidad analitica.
                  </div>
                <?php endif; ?>
                <div class="small-note mb-2">
                  Cambio vs trimestre anterior: <?php echo isset($accessibilityMethodData['change_vs_prev']) && $accessibilityMethodData['change_vs_prev'] !== null ? number_format((float)$accessibilityMethodData['change_vs_prev'], 2, ',', '.') : 'N/D'; ?> puntos de indice.
                </div>
                <div class="table-responsive">
                  <table class="table table-sm mb-0">
                    <thead><tr><th>Insumo</th><th>Periodo usado</th><th>Valor usado</th><th>Uso en formula</th><th>Operacion aplicada</th><th>Ultima actualizacion</th><th>Fuente</th></tr></thead>
                    <tbody>
                    <?php foreach ((array)($accessibilityMethodData['source_rows'] ?? []) as $src): ?>
                      <tr>
                        <td>
                          <strong><?php echo h((string)($src['name'] ?? '')); ?></strong>
                          <div class="small text-muted mono"><?php echo h((string)($src['code'] ?? '')); ?></div>
                          <?php if (trim((string)($src['detail'] ?? '')) !== ''): ?>
                            <div class="small text-muted"><?php echo h((string)$src['detail']); ?></div>
                          <?php endif; ?>
                        </td>
                        <td><?php echo h((string)($src['period'] ?? 'N/D')); ?></td>
                        <td>
                          <?php echo number_format((float)($src['value'] ?? 0.0), 2, ',', '.'); ?>
                          <?php echo h((string)($src['unit'] ?? '')); ?>
                        </td>
                        <td><?php echo h((string)($src['role'] ?? '')); ?></td>
                        <td class="mono small"><?php echo h((string)($src['operation'] ?? '')); ?></td>
                        <td><?php echo h((string)($src['last_update'] ?? 'N/D')); ?></td>
                        <td>
                          <?php $srcUrl = trim((string)($src['url'] ?? '')); ?>
                          <?php if ($srcUrl !== ''): ?>
                            <a target="_blank" rel="noopener" href="<?php echo h($srcUrl); ?>">abrir fuente</a>
                          <?php else: ?>
                            <span class="text-muted">N/D</span>
                          <?php endif; ?>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
                <div class="panel mt-2">
                  <div class="small text-muted mb-1"><strong>Mini-glosario para analistas nuevos</strong></div>
                  <ul class="small-note mb-0">
                    <li><strong>IPVN</strong>: variacion trimestral del precio de vivienda nueva; alimenta el <em>FactorPrecio</em>.</li>
                    <li><strong>PIB real</strong>: crecimiento anual de la economia; se trimestraliza con potencia 1/4 para aproximar avance de ingreso de hogares.</li>
                    <li><strong>Tasa base</strong>: tasa BanRep del primer trimestre de la ventana; se usa como referencia 100 del costo financiero.</li>
                    <li><strong>Costo financiero relativo</strong>: compara la tasa del trimestre actual contra la tasa base con la formula <span class="mono">(1+tasa_t)/(1+tasa_base)</span>.</li>
                    <li><strong>Lectura del indice</strong>: si sube, mejora accesibilidad relativa; si baja, aumenta el esfuerzo de compra y la friccion comercial.</li>
                  </ul>
                </div>
              </div>
            <?php endif; ?>
            <?php if ($showIpcInflationAcademy): ?>
              <div class="academy-box mb-3">
                <div class="title">Aclaracion Academica: IPC vs Inflacion</div>
                <div class="small">
                  <strong>IPC</strong>: es el nivel del indice de precios (base 100).<br>
                  <strong>Inflacion</strong>: es la variacion porcentual del IPC entre periodos.<br>
                  <strong>Formula trimestral interanual (YoY):</strong> <span class="mono">Inflacion % = ((IPC_t / IPC_t-4) - 1) x 100</span>.<br>
                  Cuando se reporta "inflacion anual trimestral", se compara cada trimestre contra el mismo trimestre del ano anterior.
                </div>
                <div class="panel mt-2">
                  <div class="small text-muted mb-1"><strong>Mini-glosario IPC (uso operativo)</strong></div>
                  <ul class="small-note mb-2">
                    <li><strong>IPC (indice)</strong>: nivel acumulado de precios (base 100), no es tasa por si solo.</li>
                    <li><strong>Inflacion YoY</strong>: cuanto subieron los precios frente al mismo trimestre del ano anterior.</li>
                    <li><strong>Inflacion mensual/anualizada</strong>: lectura de corto plazo; puede ser volatil.</li>
                    <li><strong>Inflacion de largo plazo</strong>: tendencia estructural para presupuestos y contratos.</li>
                  </ul>
                  <div class="small text-muted mb-1"><strong>Que puedes hacer con esta informacion</strong></div>
                  <ul class="small-note mb-0">
                    <li>Actualizar politicas de incremento de canon y reajustes contractuales con soporte tecnico.</li>
                    <li>Definir supuestos de costos en presupuesto (administracion, mantenimiento, comercial).</li>
                    <li>Separar decisiones tacticas (10 anos) de decisiones estructurales (20 anos).</li>
                    <li>Evitar errores de lectura: no confundir nivel IPC con variacion de inflacion.</li>
                  </ul>
                </div>
              </div>
            <?php endif; ?>

            <?php if (!$hideMainChartForIcoced): ?>
            <div class="chart-wrap mb-2">
              <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                <?php if (strtoupper((string)$focusCode) === 'LICENCIAS'): ?>
                  <div class="exec-title">1. Comportamiento Historico y Tendencia (Nacional)</div>
                  <div class="small text-muted">Ventana ejecutiva: Nacional mensual (ultimos 60 meses)</div>
                <?php elseif (strtoupper((string)$focusCode) === 'COSTO_TOTAL_EDIF_CART'): ?>
                  <div class="exec-title">1. Comportamiento Historico y Tendencia (ICOCED Nacional)</div>
                  <div class="small text-muted">Ventana ejecutiva: variacion anual mensual, base pais (ultimos 60 meses)</div>
                <?php else: ?>
                  <div class="exec-title">Comportamiento Historico y Tendencia</div>
                  <div class="small text-muted">Ventana ejecutiva: <?php echo h(historyWindowHintLabel($focusPeriodicity, (string)$focusCode)); ?></div>
                <?php endif; ?>
              </div>
              <?php if ($focusPeriodicity === 'trimestral'): ?>
                <div class="small-note mb-2">Frecuencia mostrada: trimestral (cada barra representa un trimestre, por ejemplo 2024 T1, 2024 T2, 2024 T3, 2024 T4).</div>
              <?php endif; ?>
              <?php if ($hasMainChartData): ?>
                <div class="chart-canvas-host">
                  <canvas id="macroChart"></canvas>
                </div>
                <?php if ($chartMinValue !== null && $chartMaxValue !== null && $chartAvgValue !== null): ?>
                  <div class="small-note mt-2">
                    Lectura ejecutiva: rango <?php echo number_format((float)$chartMinValue, 2, ',', '.'); ?> a <?php echo number_format((float)$chartMaxValue, 2, ',', '.'); ?>
                    (promedio <?php echo number_format((float)$chartAvgValue, 2, ',', '.'); ?>), tendencia actual: <strong><?php echo h($trendLabel); ?></strong>.
                  </div>
                <?php endif; ?>
                <div class="small-note mt-2">
                  Nota metodologica: barra gris = dato historico observado; linea roja = tendencia suavizada (promedio movil de periodos recientes); linea naranja punteada = proyeccion rapida orientativa (no reemplaza estimaciones econometricas).
                </div>
                <?php if (count($focusAcademicNotes) > 0): ?>
                  <div class="small-note mt-2"><strong>Notas academicas del grafico:</strong></div>
                  <ul class="small-note mb-0">
                    <?php foreach ($focusAcademicNotes as $n): ?>
                      <li><?php echo h((string)$n); ?></li>
                    <?php endforeach; ?>
                  </ul>
                <?php endif; ?>
              <?php else: ?>
                <div class="alert alert-info mb-0">
                  No hay historico cargado para este indicador.
                  <?php if (usesCityBenchmarkBlockCode((string)$focusCode)): ?>
                    <?php if (strtoupper((string)$focusCode) === 'CREDITOS_HIPOTECARIOS'): ?>
                      Este indicador usa comparativo anual por ciudades (Cartagena y benchmark) derivado de la serie municipal oficial FIVI.
                      Pulsa <strong>Sincronizar indicador</strong> para reconstruir la serie y el comparativo.
                    <?php elseif (isIcocedCityBenchmarkCode((string)$focusCode)): ?>
                      Este indicador usa comparativo anual por ciudades derivado automaticamente del Anexo 1 ICOCED (DANE).
                      Pulsa <strong>Sincronizar indicador</strong> para reconstruir base Nacional, capas de Cartagena y benchmark territorial.
                    <?php elseif (isIpcCityBenchmarkCode((string)$focusCode)): ?>
                      Este indicador carga comparativo anual por ciudades de forma automatica desde anexos oficiales DANE (corte diciembre).
                      Pulsa <strong>Sincronizar indicador</strong> para actualizar benchmark sin carga manual.
                    <?php elseif (strtoupper((string)$focusCode) === 'DESIGUALDAD_INGRESOS_CART'): ?>
                      Este indicador sincroniza su serie principal desde API nacional y el comparativo por ciudades desde anexo oficial DANE (hoja Gini), sin carga manual.
                      Pulsa <strong>Sincronizar indicador</strong> para actualizar ambos.
                    <?php elseif (strtoupper((string)$focusCode) === 'DEFICIT_HABITACIONAL_CART'): ?>
                      Este indicador sincroniza su serie principal nacional y el benchmark territorial desde anexo oficial ECV DANE (Cuadro 10), sin carga manual.
                      En el benchmark, algunas ciudades se aproximan con cabeceras departamentales oficiales cuando no hay serie municipal directa.
                      Pulsa <strong>Sincronizar indicador</strong> para actualizar ambos.
                    <?php elseif (strtoupper((string)$focusCode) === 'SATISFACCION_VIVIENDA_CART'): ?>
                      Este indicador sincroniza su serie principal nacional y el benchmark territorial desde anexo oficial ECV DANE (Cuadro 34), sin carga manual.
                      Se usa como proxy de satisfaccion residencial basado en % de hogares que se sienten seguros.
                      Pulsa <strong>Sincronizar indicador</strong> para actualizar ambos.
                    <?php elseif (strtoupper((string)$focusCode) === 'VENTAS_VIVIENDAS_CART'): ?>
                      Este indicador sincroniza su serie principal nacional y el benchmark territorial desde anexo oficial FIVI municipal (numero de desembolsos), sin carga manual.
                      Es un proxy de traccion de ventas financiadas (no reemplaza escrituracion total).
                      Pulsa <strong>Sincronizar indicador</strong> para actualizar ambos.
                    <?php else: ?>
                      Este subindicador depende del comparativo por ciudades y requiere filas con alcance <strong>CARTAGENA</strong>.
                      Carga datos en <strong>Carga manual y observaciones</strong> o por CSV con
                      <span class="mono">anio;scope_code;valor;observaciones</span>.
                    <?php endif; ?>
                  <?php endif; ?>
                  <?php if (
                    (string)($focusIndicator['fuente_tipo'] ?? '') === 'manual'
                    && !in_array(strtoupper((string)$focusCode), ['DEFICIT_HABITACIONAL_CART', 'SATISFACCION_VIVIENDA_CART', 'VENTAS_VIVIENDAS_CART'], true)
                  ): ?>
                    Este tema es independiente: cuando cargues su primera serie, se dibujara su grafico propio.
                  <?php else: ?>
                    Este tema es independiente: sincroniza este indicador para ver su grafico propio sin mezclar variables.
                  <?php endif; ?>
                </div>
              <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if ($showCreditosMasterBlock): ?>
              <?php
                $hasCredCartera = count($creditosCarteraLabels) > 0 && count($creditosCarteraValues) > 0;
                $hasCredCrec = count($creditosCrecLabels) > 0 && count($creditosCrecValues) > 0;
                $hasCredMora = count($creditosMoraLabels) > 0 && count($creditosMoraValues) > 0;
                $hasCredTasa = count($creditosTasaLabels) > 0 && count($creditosTasaValues) > 0;
                $isCreditosDetalleView = $creditosTab === 'detalle';
                $isCreditosResumenView = !$isCreditosDetalleView;
              ?>
              <div class="chart-wrap mb-2">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                  <div class="exec-title">Panel maestro: comportamiento de creditos hipotecarios</div>
                  <div class="small text-muted">Vista actual: <?php echo $isCreditosDetalleView ? 'Detalle' : 'Resumen'; ?></div>
                </div>
                <div class="small-note mb-2">
                  Este bloque integra en una sola lectura ejecutiva: desembolsos, cartera, crecimiento, morosidad y tasa de interes hipotecaria.
                  Se usa para detectar deterioro temprano y ajustar estrategia comercial antes de afectar cierres.
                </div>
                <div class="small-note mb-2">
                  <strong>Alcance de fuente:</strong> el benchmark territorial automatico proviene de FIVI (vivienda financiada).
                  Segmentos comercio e industria se incorporan cuando exista serie homologada estable en la fuente oficial.
                </div>
                <?php if ($isCreditosResumenView): ?>
                  <div class="panel mb-2">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                      <div class="fw-semibold">Semaforo integral de riesgo crediticio</div>
                      <span class="trend-badge <?php echo h((string)$creditosSemaforoGlobal['tone']); ?>">
                        <?php echo h((string)$creditosSemaforoGlobal['label']); ?>
                      </span>
                    </div>
                    <div class="small-note mb-2">
                      Score global:
                      <strong><?php echo $creditosSemaforoGlobal['score'] !== null ? number_format((float)$creditosSemaforoGlobal['score'], 2, ',', '.') : 'N/D'; ?></strong>
                      (escala interna 0 a 2; 2 = mejor salud).
                    </div>
                    <div class="table-responsive">
                      <table class="table table-sm mb-0">
                        <thead><tr><th>Componente</th><th>Lectura actual</th><th>Estado</th><th>Uso operativo</th></tr></thead>
                        <tbody>
                        <?php foreach ($creditosSemaforoRows as $sr): ?>
                          <tr>
                            <td><strong><?php echo h((string)($sr['name'] ?? '')); ?></strong></td>
                            <td><?php echo h((string)($sr['value'] ?? 'N/D')); ?></td>
                            <td><span class="trend-badge <?php echo h((string)($sr['tone'] ?? 'secondary')); ?>"><?php echo h((string)($sr['state'] ?? 'Sin dato')); ?></span></td>
                            <td><?php echo h((string)($sr['note'] ?? '')); ?></td>
                          </tr>
                        <?php endforeach; ?>
                        </tbody>
                      </table>
                    </div>
                  </div>
                <?php endif; ?>

                <?php if ($isCreditosDetalleView): ?>
                <div class="small-note mb-2">
                  <strong>Componente 1 (Desembolsos hipotecarios):</strong> se visualiza en el grafico principal "Comportamiento historico y tendencia" y en el comparativo anual por ciudad.
                </div>
                <div class="row g-2">
                  <div class="col-lg-6">
                    <div class="panel h-100">
                      <div class="fw-semibold mb-1">2. Cartera hipotecaria (stock)</div>
                      <div class="small-note mb-2">Saldo vigente para medir profundidad financiera del mercado.</div>
                      <?php if ($hasCredCartera): ?>
                        <div class="chart-canvas-host"><canvas id="creditosChartCartera"></canvas></div>
                      <?php else: ?>
                        <div class="alert alert-info mb-0">Sin serie suficiente de cartera para la ventana actual.</div>
                      <?php endif; ?>
                    </div>
                  </div>
                  <div class="col-lg-6">
                    <div class="panel h-100">
                      <div class="fw-semibold mb-1">3. Crecimiento de cartera (YoY)</div>
                      <div class="small-note mb-2">Variacion anual para ver aceleracion o enfriamiento del credito.</div>
                      <?php if ($hasCredCrec): ?>
                        <div class="chart-canvas-host"><canvas id="creditosChartCrecimiento"></canvas></div>
                      <?php else: ?>
                        <div class="alert alert-info mb-0">Sin serie suficiente de crecimiento YoY para la ventana actual.</div>
                      <?php endif; ?>
                    </div>
                  </div>
                  <div class="col-lg-6">
                    <div class="panel h-100">
                      <div class="fw-semibold mb-1">4. Morosidad hipotecaria</div>
                      <div class="small-note mb-2">Control de deterioro de cartera vencida.</div>
                      <?php if ($hasCredMora): ?>
                        <div class="chart-canvas-host"><canvas id="creditosChartMorosidad"></canvas></div>
                      <?php else: ?>
                        <div class="alert alert-info mb-0">Sin serie suficiente de morosidad para la ventana actual.</div>
                      <?php endif; ?>
                    </div>
                  </div>
                  <div class="col-lg-6">
                    <div class="panel h-100">
                      <div class="fw-semibold mb-1">5. Tasa de interes hipotecaria</div>
                      <div class="small-note mb-2">Costo de colocacion y su impacto en accesibilidad de compra.</div>
                      <?php if ($hasCredTasa): ?>
                        <div class="chart-canvas-host"><canvas id="creditosChartTasa"></canvas></div>
                      <?php else: ?>
                        <div class="alert alert-info mb-0">Sin serie suficiente de tasa hipotecaria para la ventana actual.</div>
                      <?php endif; ?>
                    </div>
                  </div>
                </div>
                <div class="panel mt-2">
                  <div class="fw-semibold mb-2">Comparativo por ciudad por componente (estado de cobertura)</div>
                  <div class="small-note mb-2">Meta metodologica: comparar cada componente contra Nacional y ciudades benchmark. El sistema activa cada comparativo apenas exista serie territorial oficial.</div>
                  <div class="table-responsive">
                    <table class="table table-sm mb-0">
                      <thead><tr><th>Componente</th><th>Comparativo ciudades</th><th>Estado</th><th>Observacion</th></tr></thead>
                      <tbody>
                        <?php
                          $covRows = [
                            ['key' => 'desembolsos', 'name' => 'Desembolsos hipotecarios', 'obs' => 'Disponible en bloque "Comparativo anual por ciudad" de esta misma ficha.'],
                            ['key' => 'cartera', 'name' => 'Cartera hipotecaria', 'obs' => 'Requiere serie territorial homologada (hoy predomina serie nacional).'],
                            ['key' => 'crecimiento', 'name' => 'Crecimiento cartera', 'obs' => 'Se activa cuando exista cartera territorial consistente por ciudad.'],
                            ['key' => 'morosidad', 'name' => 'Morosidad hipotecaria', 'obs' => 'Depende de publicacion oficial territorial comparable.'],
                            ['key' => 'tasa', 'name' => 'Tasa de interes hipotecaria', 'obs' => 'Depende de disponibilidad de tasa por ciudad/segmento en fuente oficial.'],
                          ];
                        ?>
                        <?php foreach ($covRows as $cr): ?>
                          <?php
                            $hasCov = (bool)($creditosCityCoverage[(string)$cr['key']] ?? false);
                            $tone = $hasCov ? 'success' : 'warning';
                            $label = $hasCov ? 'Disponible' : 'Pendiente';
                          ?>
                          <tr>
                            <td><strong><?php echo h((string)$cr['name']); ?></strong></td>
                            <td><?php echo $hasCov ? 'Si' : 'No'; ?></td>
                            <td><span class="trend-badge <?php echo h($tone); ?>"><?php echo h($label); ?></span></td>
                            <td><?php echo h((string)$cr['obs']); ?></td>
                          </tr>
                        <?php endforeach; ?>
                      </tbody>
                    </table>
                  </div>
                </div>
                <?php endif; ?>
              </div>
            <?php endif; ?>
            <?php if ($showIcocedUnifiedBlock): ?>
              <div class="chart-wrap mb-2">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                  <div class="exec-title">ICOCED integral: grafico anual unificado por capas (5 anos)</div>
                  <div class="small text-muted">Nacional, Cartagena, benchmark y componentes (incluye ano en curso como avance si hay corte)</div>
                </div>
                <div class="small-note mb-2">
                  Un solo grafico para lectura ejecutiva: compara Cartagena frente al Nacional y ciudades benchmark, con capas de materiales, mano de obra, cemento, acero y concreto.
                  Cada punto anual toma el cierre de diciembre o el ultimo mes disponible del ano.
                </div>
                <?php if ($icocedUnifiedCurrentYearIsPartial && $icocedUnifiedCurrentYearLabel !== ''): ?>
                  <div class="small-note mb-2"><strong>Nota metodologica:</strong> <?php echo h($icocedUnifiedCurrentYearLabel); ?> corresponde a avance observado del ano (corte parcial), no a cierre historico anual ni a proyeccion.</div>
                <?php endif; ?>
                <div class="chart-canvas-host">
                  <canvas id="icocedUnifiedChart"></canvas>
                </div>
                <div class="small-note mt-2">
                  Lectura sugerida: si Cartagena y las capas de costos superan sostenidamente al Nacional, ajustar margenes, presupuesto y politica comercial por segmento.
                </div>
                <?php if (count($icocedUnifiedMissingSeries) > 0): ?>
                  <div class="panel mt-2">
                    <div class="small text-muted mb-1"><strong>Series sin dato anual en la ventana (no graficadas)</strong></div>
                    <div class="small"><?php echo h(implode(', ', array_values(array_unique($icocedUnifiedMissingSeries)))); ?>.</div>
                  </div>
                <?php endif; ?>
              </div>
            <?php endif; ?>
            <?php if ($showIcocedCityBarBlock): ?>
              <div class="chart-wrap mb-2">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                  <div class="exec-title">ICOCED Cartagena vs ciudades (barras anuales)</div>
                  <div class="small text-muted">Cartagena, Barranquilla, Monteria, Bogota y Medellin</div>
                </div>
                <div class="small-note mb-2">
                  Comparativo territorial anual de ICOCED para evaluar posicion relativa de Cartagena frente a ciudades benchmark.
                </div>
                <?php if ($icocedUnifiedCurrentYearIsPartial && $icocedUnifiedCurrentYearLabel !== ''): ?>
                  <div class="small-note mb-2"><strong>Nota metodologica:</strong> <?php echo h($icocedUnifiedCurrentYearLabel); ?> corresponde a avance observado del ano (corte parcial), no a cierre historico anual ni a proyeccion.</div>
                <?php endif; ?>
                <div class="chart-canvas-host">
                  <canvas id="icocedCityBarsChart"></canvas>
                </div>
                <?php if (count($icocedCityBarMissingSeries) > 0): ?>
                  <div class="panel mt-2">
                    <div class="small text-muted mb-1"><strong>Ciudades sin dato anual (no graficadas)</strong></div>
                    <div class="small"><?php echo h(implode(', ', array_values(array_unique($icocedCityBarMissingSeries)))); ?>.</div>
                  </div>
                <?php endif; ?>
              </div>
            <?php endif; ?>
            <?php if ($showIcocedLayersBlock): ?>
              <div class="chart-wrap mb-2">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                  <div class="exec-title">2. Capas ICOCED (prender/apagar por leyenda)</div>
                  <div class="small text-muted">Nacional vs Cartagena y componentes clave</div>
                </div>
                <div class="small-note mb-2">
                  En un solo grafico: Total Nacional, Total Cartagena, Mano de obra, Materiales, Cemento, Acero corrugado y Concreto comun.
                  Haz clic en la leyenda para ocultar/mostrar cada capa.
                </div>
                <div class="chart-canvas-host">
                  <canvas id="icocedLayersChart"></canvas>
                </div>
                <div class="small-note mt-2">
                  Lectura sugerida: si Mano de obra y Materiales aceleran por encima del Total Nacional, hay presion local de costos y posible compresion de margen.
                </div>
              </div>
            <?php endif; ?>
            <?php if ($showRealEstateAnnualBlock): ?>
              <div class="chart-wrap mb-2">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                  <div class="exec-title"><?php echo h($annualRollingTitle); ?></div>
                  <div class="small text-muted">Lectura anual con base trimestral</div>
                </div>
                <div class="small-note mb-2"><?php echo h($annualRollingFormula); ?></div>
                <div class="chart-canvas-host">
                  <canvas id="macroChartAnnualRolling"></canvas>
                </div>
                <div class="small-note mt-2"><?php echo h($annualRollingUse); ?></div>
              </div>
              <div class="chart-wrap mb-2">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                  <div class="exec-title"><?php echo h($annualYearTitle); ?></div>
                  <div class="small text-muted">Historico comparativo de 10 anos</div>
                </div>
                <div class="small-note mb-2"><?php echo h($annualYearIntro); ?></div>
                <div class="chart-canvas-host">
                  <canvas id="macroChartAnnualYear"></canvas>
                </div>
                <div class="small-note mt-2"><?php echo h($annualYearFoot); ?></div>
              </div>
              <?php if (in_array(strtoupper(trim((string)$focusCode)), ['IPVN', 'IPVU'], true)): ?>
                <div class="panel mb-2">
                  <div class="small text-muted mb-1"><strong>Mini-glosario de precios inmobiliarios (IPVN/IPVU)</strong></div>
                  <ul class="small-note mb-2">
                    <li><strong>IPVN</strong>: variacion trimestral del precio de vivienda nueva.</li>
                    <li><strong>IPVU</strong>: variacion trimestral del precio de vivienda usada.</li>
                    <li><strong>Variacion anual acumulada (4T)</strong>: integra los 4 ultimos trimestres para lectura menos ruidosa.</li>
                    <li><strong>Cierre anual (T4)</strong>: fotografia comparativa entre anos completos.</li>
                  </ul>
                  <div class="small text-muted mb-1"><strong>Que puedes hacer con esta informacion</strong></div>
                  <ul class="small-note mb-0">
                    <li>Definir bandas de precio de captacion por zona, tipo de inmueble y segmento.</li>
                    <li>Detectar sobreprecio/subprecio al comparar tu cartera contra tendencia de mercado.</li>
                    <li>Ajustar metas de absorcion y tiempos de venta cuando el ciclo se desacelera.</li>
                    <li>Soportar avaluos y comites de precio con evidencia historica comparable.</li>
                  </ul>
                </div>
              <?php endif; ?>
            <?php endif; ?>
            <?php if ($showIpcLongTermBlock): ?>
              <div class="chart-wrap mb-2">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                  <div class="exec-title"><?php echo h($ipcLongTermTitle); ?></div>
                  <div class="small text-muted">Vista estructural anual</div>
                </div>
                <div class="small-note mb-2"><?php echo h($ipcLongTermIntro); ?></div>
                <div class="chart-canvas-host">
                  <canvas id="ipcLongTermChart"></canvas>
                </div>
                <div class="small-note mt-2">Uso sugerido: combinar esta vista larga para ciclo estructural y la ventana de 10 anos para decisiones tacticas de precio/canon.</div>
              </div>
            <?php endif; ?>
            <?php if ($showIpcBase100Block): ?>
              <div class="chart-wrap mb-2">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                  <div class="exec-title"><?php echo h($ipcBase100Title); ?></div>
                  <div class="small text-muted">Crecimiento acumulado por horizonte</div>
                </div>
                <div class="small-note mb-2"><?php echo h($ipcBase100Intro); ?></div>
                <div class="chart-canvas-host">
                  <canvas id="ipcBase100Chart"></canvas>
                </div>
                <?php if (count($ipcBase100Guide) > 0): ?>
                  <div class="panel mt-2">
                    <div class="small text-muted mb-1"><strong>Guia de lectura para analista</strong></div>
                    <ol class="small mb-0">
                      <?php foreach ($ipcBase100Guide as $g): ?>
                        <li><?php echo h((string)$g); ?></li>
                      <?php endforeach; ?>
                    </ol>
                  </div>
                <?php endif; ?>
              </div>
            <?php endif; ?>
            <?php if ($showLicenciasBlock): ?>
              <?php if ($showLicenciasAnnualNatCart): ?>
                <div class="chart-wrap mb-2">
                  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <div class="exec-title">Capa de analisis: m2 licenciados anual (Nacional vs Cartagena)</div>
                    <div class="small text-muted">Suma anual ene-dic</div>
                  </div>
                  <div class="small-note mb-2">Se mantiene el historico mensual para tendencia, y aqui se resume el cierre anual para lectura ejecutiva del total pais frente a Cartagena.</div>
                  <div class="chart-canvas-host">
                    <canvas id="licenciasChartAnnualNatCart"></canvas>
                  </div>
                </div>
              <?php endif; ?>
              <?php if ($showLicenciasCycleBlock): ?>
                <div class="chart-wrap mb-2">
                  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <div class="exec-title">Marco nacional 41/42/43 (10 anos)</div>
                    <div class="small text-muted">DANE oficial, variacion anual de cierre (T4 o ultimo trimestre disponible)</div>
                  </div>
                  <div class="small-note mb-2">
                    Se estandariza la lectura del ciclo nacional de construccion en tres divisiones: 41 (edificaciones), 42 (obras civiles) y 43 (actividades especializadas).
                  </div>
                  <?php if (count($licCycleNatSeries) > 0 && count($licCycleNatLabels) > 0): ?>
                    <div class="chart-canvas-host">
                      <canvas id="licenciasChartNat414243"></canvas>
                    </div>
                  <?php else: ?>
                    <div class="alert alert-info mb-0">No hay serie nacional 41/42/43 disponible en la ventana actual.</div>
                  <?php endif; ?>
                </div>
                <div class="panel mb-2">
                  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                      <div class="fw-semibold">Semaforo de alineacion de ciclo</div>
                      <div class="small text-muted">
                        Estado actual<?php echo $licCycleSemaforoYear !== null ? ' (' . (int)$licCycleSemaforoYear . ')' : ''; ?>:
                        <span class="trend-badge <?php echo h($licCycleSemaforoTone); ?>"><?php echo h($licCycleSemaforoLabel); ?></span>
                      </div>
                    </div>
                    <?php if ($licCycleSemaforoGap !== null): ?>
                      <div class="small text-muted">Brecha: <?php echo number_format((float)$licCycleSemaforoGap, 2, ',', '.'); ?> pp</div>
                    <?php endif; ?>
                  </div>
                  <div class="small-note mt-1"><?php echo h($licCycleSemaforoDetail); ?></div>
                </div>
                <div class="chart-wrap mb-2">
                  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <div class="exec-title">Proxy Cartagena 41/42/43 (con calidad metodologica)</div>
                    <div class="small text-muted">Series proxy anuales desde ELIC local</div>
                  </div>
                  <div class="small-note mb-2">
                    La comparacion local se presenta con etiqueta de calidad por serie para evitar mezclar peras con manzanas en la interpretacion ejecutiva.
                  </div>
                  <?php if (count($licCycleProxySeries) > 0 && count($licCycleProxyLabels) > 0): ?>
                    <div class="chart-canvas-host">
                      <canvas id="licenciasChartProxy414243"></canvas>
                    </div>
                  <?php else: ?>
                    <div class="alert alert-info mb-0">No hay series proxy de Cartagena suficientes para graficar.</div>
                  <?php endif; ?>
                  <?php if (count($licCycleQualityRows) > 0): ?>
                    <div class="panel mt-2">
                      <div class="small text-muted mb-1"><strong>Etiquetas de calidad del proxy</strong></div>
                      <?php foreach ($licCycleQualityRows as $qr): ?>
                        <div class="small mb-1">
                          <strong><?php echo h((string)$qr['name']); ?></strong>:
                          <span class="trend-badge <?php echo strtoupper((string)($qr['tag'] ?? '')) === 'ALTA' ? 'success' : (strtoupper((string)($qr['tag'] ?? '')) === 'MEDIA' ? 'warning' : (strtoupper((string)($qr['tag'] ?? '')) === 'BAJA' ? 'danger' : 'secondary')); ?>">
                            <?php echo h((string)($qr['tag'] ?? 'N/D')); ?>
                          </span>
                          <span class="text-muted"><?php echo h((string)($qr['detail'] ?? '')); ?></span>
                        </div>
                      <?php endforeach; ?>
                    </div>
                  <?php endif; ?>
                </div>
              <?php endif; ?>
              <?php if ($showLicenciasAnnual123): ?>
                <div class="chart-wrap mb-2">
                  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <div class="exec-title">2. Variacion anual acumulada (Licencias Cartagena)</div>
                    <div class="small text-muted">Base anual (suma ene-dic)</div>
                  </div>
                  <div class="small-note mb-2">Serie anual: cada barra compara el total m2 aprobado del ano frente al ano inmediatamente anterior.</div>
                  <div class="chart-canvas-host">
                    <canvas id="licenciasChartAnnualYoY"></canvas>
                  </div>
                </div>
                <div class="chart-wrap mb-2">
                  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <div class="exec-title">3. Cierre anual (total m2 aprobados)</div>
                    <div class="small text-muted">Cartagena (anual)</div>
                  </div>
                  <div class="small-note mb-2">Cifras anuales (no mensuales): total de m2 aprobados en cada ano calendario.</div>
                  <div class="chart-canvas-host">
                    <canvas id="licenciasChartAnnualClose"></canvas>
                  </div>
                </div>
              <?php endif; ?>
              <div class="chart-wrap mb-2">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                  <div class="exec-title">Comparativo anual de area licenciada (m2, suma ene-dic)</div>
                  <div class="small text-muted">Cartagena vs ciudades benchmark y Bolivar total</div>
                </div>
                <div class="small-note mb-2">Cifras anuales: suma de m2 aprobados de enero a diciembre por ciudad (ELIC oficial). Ventana ejecutiva: ultimos 5 anos cerrados y en curso.</div>
                <div class="chart-canvas-host">
                  <canvas id="licenciasChartBenchmark"></canvas>
                </div>
                <div class="small-note mt-2">Lectura academica: comparar posiciones relativas y variaciones interanuales, no solo niveles absolutos.</div>
              </div>
              <div class="chart-wrap mb-2">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                  <div class="exec-title">Cartagena: composicion por objeto de tramite (m2 anuales)</div>
                  <div class="small text-muted">Nuevo vs modificacion</div>
                </div>
                <div class="small-note mb-2">Nota metodologica DANE: en ELIC, el codigo 3 de objeto de tramite se homologa a modificacion.</div>
                <div class="chart-canvas-host">
                  <canvas id="licenciasChartTramite"></canvas>
                </div>
              </div>
              <div class="panel mb-3">
                <h4 class="h6 mb-2">Cartagena - cuadro academico anual (ELIC)</h4>
                <div class="table-responsive">
                  <table class="table table-sm mb-0">
                    <thead><tr><th>Ano</th><th>m2 total</th><th># licencias</th><th>m2 nuevo</th><th>m2 modificacion</th><th>Var anual m2</th><th>Part. Cartagena vs Nacional</th></tr></thead>
                    <tbody>
                    <?php foreach ($licCartagenaAnnualRows as $row): ?>
                      <tr>
                        <td><?php echo (int)$row['year']; ?></td>
                        <td><?php echo number_format((float)$row['m2_total'], 0, ',', '.'); ?></td>
                        <td><?php echo number_format((float)$row['lic_total'], 0, ',', '.'); ?></td>
                        <td><?php echo number_format((float)$row['m2_obj_nuevo'], 0, ',', '.'); ?></td>
                        <td><?php echo number_format((float)$row['m2_obj_modificacion'], 0, ',', '.'); ?></td>
                        <td><?php echo $row['yoy'] !== null ? number_format((float)$row['yoy'], 2, ',', '.') . '%' : 'N/D'; ?></td>
                        <td><?php echo $row['share_nacional'] !== null ? number_format((float)$row['share_nacional'], 2, ',', '.') . '%' : 'N/D'; ?></td>
                      </tr>
                    <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              </div>
            <?php endif; ?>
            <?php if ($showAccessBenchmarkBlock): ?>
              <div class="chart-wrap mb-2">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                  <?php if (isIcocedCityBenchmarkCode((string)$focusCode)): ?>
                    <div class="exec-title">3. Comparativo anual por ciudad</div>
                  <?php else: ?>
                    <div class="exec-title">Comparativo anual por ciudad</div>
                  <?php endif; ?>
                  <?php if (isExecutiveCityBenchmarkCode((string)$focusCode)): ?>
                    <div class="small text-muted">Cartagena vs Barranquilla, Monteria, Bogota, Medellin y Nacional (anual)</div>
                  <?php else: ?>
                    <div class="small text-muted"><?php echo h($accessBenchmarkSubtitle); ?></div>
                  <?php endif; ?>
                </div>
                <?php if (strtoupper((string)$focusCode) === 'CREDITOS_HIPOTECARIOS'): ?>
                  <div class="small-note mb-2">Serie territorial de desembolsos hipotecarios: permite comparar la traccion financiera de Cartagena frente al benchmark.</div>
                <?php elseif (isRemesasCityBenchmarkCode((string)$focusCode)): ?>
                  <div class="small-note mb-2">Comparativo anual de remesas: permite ver posicion de Cartagena frente a ciudades benchmark y Nacional para aterrizar estrategia comercial local.</div>
                <?php elseif (isMarketPriceCityBenchmarkCode((string)$focusCode)): ?>
                  <div class="small-note mb-2">Lectura ejecutiva anual del indice por ciudad; se adiciona la serie Nacional para contraste directo con Cartagena.</div>
                <?php elseif (isIcocedCityBenchmarkCode((string)$focusCode)): ?>
                  <div class="small-note mb-2">Comparativo anual ICOCED por ciudad para ubicar a Cartagena frente al ciclo de costos del pais y ciudades benchmark.</div>
                <?php elseif (isIpcCityBenchmarkCode((string)$focusCode)): ?>
                  <div class="small-note mb-2">Lectura ejecutiva anual de inflacion/IPC por ciudad en la misma estructura 1-2-3 (historico, anual movil y cierre anual).</div>
                <?php else: ?>
                  <div class="small-note mb-2">Subindicador complementario de accesibilidad con enfoque territorial para lectura ampliada del mercado (serie principal: <?php echo h($accessPrimaryScopeName); ?>).</div>
                <?php endif; ?>
                <?php if (count($accessBenchmarkSeries) > 0 && count($accessBenchmarkLabels) > 0): ?>
                  <div class="chart-canvas-host">
                    <canvas id="accessBenchmarkChart"></canvas>
                  </div>
                <?php else: ?>
                  <div class="alert alert-info mb-0">No hay series con datos anuales suficientes para graficar en esta ventana.</div>
                <?php endif; ?>
                <?php if (isExecutiveCityBenchmarkCode((string)$focusCode) && count($accessBenchmarkMissingScopes) > 0): ?>
                  <div class="panel mt-2">
                    <div class="small text-muted mb-1"><strong>Ciudades monitoreadas sin dato anual (no graficadas)</strong></div>
                    <div class="small"><?php echo h(implode(', ', $accessBenchmarkMissingScopes)); ?>.</div>
                  </div>
                <?php endif; ?>
                <?php if (strtoupper((string)$focusCode) === 'CREDITOS_HIPOTECARIOS'): ?>
                  <div class="small-note mt-2">Lectura sugerida: si Cartagena crece por debajo del benchmark, revisar accesibilidad, perfil de producto y originacion comercial.</div>
                <?php elseif (isRemesasCityBenchmarkCode((string)$focusCode)): ?>
                  <div class="small-note mt-2">Lectura sugerida: si Cartagena se rezaga frente a Nacional/benchmark, ajustar meta de absorcion y enfoque de captacion en segmentos con mayor demanda de origen externo.</div>
                <?php elseif (isMarketPriceCityBenchmarkCode((string)$focusCode)): ?>
                  <div class="small-note mt-2">Lectura sugerida: evaluar si Cartagena supera o se rezaga frente al Nacional y las ciudades principales antes de ajustar precio o velocidad comercial.</div>
                <?php elseif (isIpcCityBenchmarkCode((string)$focusCode)): ?>
                  <div class="small-note mt-2">Lectura sugerida: si Cartagena acelera por encima del Nacional/benchmark, ajustar supuestos de costos, canon real y politica comercial.</div>
                <?php elseif (isIcocedCityBenchmarkCode((string)$focusCode)): ?>
                  <div class="small-note mt-2">Lectura sugerida: si Cartagena supera el Nacional en costos, revisar margenes, presupuesto y politica de precios por segmento.</div>
                <?php else: ?>
                  <div class="small-note mt-2">Lectura sugerida: comparar posicion relativa de <?php echo h($accessPrimaryScopeName); ?> y ritmo de cambio anual frente al benchmark.</div>
                <?php endif; ?>
              </div>
              <div class="panel mb-3">
                <h4 class="h6 mb-2"><?php echo h($accessPrimaryScopeName); ?> - cuadro academico anual</h4>
                <div class="table-responsive">
                  <table class="table table-sm mb-0">
                    <thead><tr><th>Ano</th><th>Valor <?php echo h($accessPrimaryScopeName); ?></th><th>Var anual</th></tr></thead>
                    <tbody>
                    <?php if (count($accessCartagenaAnnualRows) === 0): ?>
                      <tr><td colspan="3" class="text-muted">Sin datos de <?php echo h($accessPrimaryScopeName); ?> para la ventana anual.</td></tr>
                    <?php else: ?>
                      <?php foreach ($accessCartagenaAnnualRows as $row): ?>
                        <tr>
                          <td><?php echo (int)$row['year']; ?></td>
                          <td>
                            <?php echo number_format((float)$row['value'], 2, ',', '.'); ?>
                            <?php echo h((isIpcCityBenchmarkCode((string)$focusCode) || isIcocedCityBenchmarkCode((string)$focusCode)) ? '% anual' : (string)$focusUnit); ?>
                          </td>
                          <td><?php echo $row['yoy'] !== null ? number_format((float)$row['yoy'], 2, ',', '.') . '%' : 'N/D'; ?></td>
                        </tr>
                      <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                  </table>
                </div>
              </div>
            <?php endif; ?>
            <?php if ($compareIndicator !== null && count($compareChartLabels) > 0): ?>
              <div class="chart-wrap mb-2">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                  <div class="exec-title">Hoja paralela: <?php echo h((string)$compareIndicator['nombre']); ?></div>
                  <div class="small text-muted">Ultimo dato: <?php echo $compareLatestValue !== null ? number_format((float)$compareLatestValue, 2, ',', '.') : 'N/D'; ?> | <?php echo h($compareLatestLabel); ?></div>
                </div>
                <div class="small-note mb-2">Vista comparativa simultanea para consulta ejecutiva sin cambiar de hoja.</div>
                <div class="small-note mb-2"><strong>Nota:</strong> esta hoja paralela corresponde a un indicador distinto (no es duplicado).</div>
                <div class="chart-canvas-host">
                  <canvas id="macroChartCompare"></canvas>
                </div>
                <div class="small-note mt-2">
                  Serie alterna: <?php echo h((string)$compareIndicator['codigo']); ?> | Unidad: <?php echo h((string)$compareIndicator['unidad']); ?>.
                </div>
                <?php if (count($compareAcademicNotes) > 0): ?>
                  <div class="small-note mt-2"><strong>Notas academicas de la hoja paralela:</strong></div>
                  <ul class="small-note mb-0">
                    <?php foreach ($compareAcademicNotes as $n): ?>
                      <li><?php echo h((string)$n); ?></li>
                    <?php endforeach; ?>
                  </ul>
                <?php endif; ?>
              </div>
            <?php endif; ?>
            <?php if ($freshnessNote !== ''): ?>
              <div class="alert alert-warning py-2 mb-2"><?php echo h($freshnessNote); ?></div>
            <?php endif; ?>
            <?php if ($outlierHiddenCount > 0): ?>
              <div class="small-note mb-3">Se ocultaron <?php echo (int)$outlierHiddenCount; ?> dato(s) extremo(s) para mejorar lectura ejecutiva del grafico. El dato original sigue en la tabla historica.</div>
            <?php endif; ?>

            <div class="panel mb-3">
              <h4 class="h6 mb-1">Bloque 1: Historico oficial (resumen reciente)</h4>
              <div class="small-note mb-2">Valores observados y publicados por la fuente oficial del indicador.</div>
              <div class="table-responsive">
                <table class="table table-sm mb-0">
                  <thead><tr><th>Periodo</th><th>Valor</th><th>VariaciÃ³n</th><th>Lectura rÃ¡pida</th></tr></thead>
                  <tbody>
                    <?php if (count($behaviorRows) === 0): ?>
                      <tr><td colspan="4" class="text-muted">Sin datos suficientes.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($behaviorRows as $br): ?>
                      <?php
                        $delta = $br['delta'];
                        $read = 'Sin base';
                        if ($delta !== null) {
                            if ($delta > 0.15) $read = 'Mejora';
                            elseif ($delta < -0.15) $read = 'Deterioro';
                            else $read = 'Estable';
                        }
                      ?>
                      <tr>
                        <td><?php echo h((string)$br['periodo']); ?></td>
                        <td><?php echo number_format((float)$br['valor'], 2, ',', '.'); ?></td>
                        <td><?php echo $delta !== null ? number_format((float)$delta, 2, ',', '.') : 'N/D'; ?></td>
                        <td><?php echo h($read); ?></td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            </div>

            <div class="row g-2 mb-3">
              <div class="col-lg-8">
                <details <?php echo $manualEntryDetailsOpen ? 'open' : ''; ?>>
                  <summary class="fw-semibold mb-2">Carga manual y observaciones (modo tecnico)</summary>
                  <?php if ($isFocusManualSource): ?>
                    <div class="small-note mb-2">Este indicador se alimenta manualmente. Registra los periodos aqui para construir el historico oficial.</div>
                  <?php else: ?>
                    <div class="small-note mb-2">Uso recomendado: solo respaldo excepcional. El flujo principal es automatico con <strong>Sincronizar</strong> o <strong>Actualizar fuentes</strong>.</div>
                  <?php endif; ?>
                  <form method="post" class="row g-2 align-items-end">
                    <input type="hidden" name="action" value="save_value">
                    <input type="hidden" name="indicator_id" value="<?php echo (int)$focusIndicator['id']; ?>">
                    <input type="hidden" name="focus_indicator_id" value="<?php echo (int)$focusIndicator['id']; ?>">
                    <input type="hidden" name="area_id" value="<?php echo (int)$areaId; ?>">
                    <input type="hidden" name="lock_area" value="<?php echo $isAreaLocked ? '1' : '0'; ?>">
                    <div class="col-md-3">
                      <label class="form-label">Ano</label>
                      <input class="form-control" type="number" name="periodo_anio" min="2000" max="2100" value="<?php echo (int)date('Y'); ?>" required>
                    </div>
                    <div class="col-md-3">
                      <label class="form-label">Mes</label>
                      <input class="form-control" type="number" name="periodo_mes" min="1" max="12" placeholder="1-12" <?php echo ((string)$focusIndicator['periodicidad'] === 'mensual') ? 'required' : ''; ?>>
                    </div>
                    <div class="col-md-3">
                      <label class="form-label">Trimestre</label>
                      <input class="form-control" type="number" name="periodo_trimestre" min="1" max="4" placeholder="1-4" <?php echo ((string)$focusIndicator['periodicidad'] === 'trimestral') ? 'required' : ''; ?>>
                    </div>
                    <div class="col-md-3">
                      <label class="form-label">Valor</label>
                      <input class="form-control" name="valor" required>
                    </div>
                    <div class="col-md-4">
                      <label class="form-label">Fecha referencia</label>
                      <input class="form-control" type="date" name="fecha_referencia">
                    </div>
                    <div class="col-md-8">
                      <label class="form-label">Observaciones</label>
                      <input class="form-control" name="observaciones_value" placeholder="Ej: cierre DANE dic-2025">
                    </div>
                    <div class="col-md-7">
                      <label class="form-label">Fuente URL (opcional)</label>
                      <input class="form-control" name="fuente_url_value" placeholder="https://...">
                    </div>
                    <div class="col-md-5">
                      <label class="form-label">Detalle fuente</label>
                      <input class="form-control" name="fuente_detalle_value" placeholder="Carga manual / API">
                    </div>
                    <div class="col-md-3">
                      <button class="btn btn-success w-100">Guardar dato</button>
                    </div>
                  </form>
                  <?php if (supportsManualCityBenchmarkInputCode((string)$focusCode)): ?>
                    <hr class="my-3">
                    <?php $manualScopeOptions = cityBenchmarkScopesForIndicator((string)$focusCode); ?>
                    <div class="small-note mb-2"><strong>Comparativo anual por ciudades:</strong> usa esta carga para el benchmark territorial de este indicador.</div>
                    <?php $csvExportUrl = 'macro_descargar_csv.php?' . http_build_query(['area_id' => (int)$areaId, 'indicator_id' => (int)$focusIndicator['id']]); ?>
                    <div class="mb-2">
                      <a class="btn btn-sm btn-outline-secondary" href="<?php echo h($csvExportUrl); ?>">Descargar CSV actual</a>
                    </div>
                    <form method="post" class="row g-2 align-items-end mb-2">
                      <input type="hidden" name="action" value="save_access_city_value">
                      <input type="hidden" name="indicator_id" value="<?php echo (int)$focusIndicator['id']; ?>">
                      <input type="hidden" name="focus_indicator_id" value="<?php echo (int)$focusIndicator['id']; ?>">
                      <input type="hidden" name="area_id" value="<?php echo (int)$areaId; ?>">
                      <input type="hidden" name="lock_area" value="<?php echo $isAreaLocked ? '1' : '0'; ?>">
                      <div class="col-md-2">
                        <label class="form-label">Ano</label>
                        <input class="form-control" type="number" name="periodo_anio_scope" min="2000" max="2100" value="<?php echo (int)date('Y'); ?>" required>
                      </div>
                      <div class="col-md-4">
                        <label class="form-label">Ciudad / alcance</label>
                        <select class="form-select" name="scope_code" required>
                          <?php foreach ($manualScopeOptions as $scopeCode => $scopeName): ?>
                            <option value="<?php echo h((string)$scopeCode); ?>"><?php echo h((string)$scopeName); ?></option>
                          <?php endforeach; ?>
                        </select>
                      </div>
                      <div class="col-md-3">
                        <label class="form-label">Valor</label>
                        <input class="form-control" name="valor_scope" required>
                      </div>
                      <div class="col-md-3">
                        <label class="form-label">Observaciones</label>
                        <input class="form-control" name="observaciones_scope" placeholder="Fuente/corte anual">
                      </div>
                      <div class="col-md-3">
                        <button class="btn btn-outline-primary w-100">Guardar comparativo</button>
                      </div>
                    </form>
                    <div class="small-note mb-2">Importacion masiva CSV (plantilla recomendada): <span class="mono">anio;scope_code;valor;observaciones</span></div>
                    <form method="post" enctype="multipart/form-data" class="row g-2 align-items-end mb-3">
                      <input type="hidden" name="action" value="import_access_city_csv">
                      <input type="hidden" name="indicator_id" value="<?php echo (int)$focusIndicator['id']; ?>">
                      <input type="hidden" name="focus_indicator_id" value="<?php echo (int)$focusIndicator['id']; ?>">
                      <input type="hidden" name="area_id" value="<?php echo (int)$areaId; ?>">
                      <input type="hidden" name="lock_area" value="<?php echo $isAreaLocked ? '1' : '0'; ?>">
                      <div class="col-md-8">
                        <label class="form-label">Archivo CSV</label>
                        <input class="form-control" type="file" name="access_city_csv" accept=".csv,text/csv" required>
                      </div>
                      <div class="col-md-4">
                        <button class="btn btn-outline-success w-100">Importar CSV</button>
                      </div>
                      <div class="col-12 small text-muted">
                        `scope_code` aceptado: <?php echo h('`' . implode('`, `', array_keys($manualScopeOptions)) . '`'); ?>.
                      </div>
                    </form>
                    <?php if (count($accessBenchmarkRowsDesc) > 0): ?>
                      <div class="table-responsive">
                        <table class="table table-sm mb-0">
                          <thead><tr><th>Ano</th><th>Ciudad</th><th>Valor</th><th>Actualizado</th><th class="text-end">Accion</th></tr></thead>
                          <tbody>
                          <?php foreach (array_slice($accessBenchmarkRowsDesc, 0, 60) as $srow): ?>
                            <tr>
                              <td><?php echo (int)($srow['periodo_anio'] ?? 0); ?></td>
                              <td><?php echo h((string)($srow['scope_nombre'] ?? '')); ?></td>
                              <td><?php echo number_format((float)($srow['valor'] ?? 0.0), 2, ',', '.'); ?></td>
                              <td><?php echo h((string)($srow['updated_at'] ?? '')); ?></td>
                              <td class="text-end">
                                <form method="post" class="d-inline">
                                  <input type="hidden" name="action" value="delete_access_city_value">
                                  <input type="hidden" name="scope_value_id" value="<?php echo (int)($srow['id'] ?? 0); ?>">
                                  <input type="hidden" name="focus_indicator_id" value="<?php echo (int)$focusIndicator['id']; ?>">
                                  <input type="hidden" name="area_id" value="<?php echo (int)$areaId; ?>">
                                  <input type="hidden" name="lock_area" value="<?php echo $isAreaLocked ? '1' : '0'; ?>">
                                  <button class="btn btn-sm btn-outline-danger" onclick="return confirm('Eliminar registro comparativo?');">Eliminar</button>
                                </form>
                              </td>
                            </tr>
                          <?php endforeach; ?>
                          </tbody>
                        </table>
                      </div>
                    <?php else: ?>
                      <div class="small text-muted">Aun no hay filas de comparativo por ciudad cargadas para este subindicador.</div>
                    <?php endif; ?>
                  <?php endif; ?>
                </details>
              </div>
              <div class="col-lg-4">
                <div class="kpi h-100">
                  <div class="label">Bloque 2: Proyeccion no oficial</div>
                  <?php if (count($projectionRows) === 0): ?>
                    <div class="small text-muted mt-2">Se necesitan minimo 2 periodos historicos para calcular proyeccion simple.</div>
                  <?php else: ?>
                    <?php foreach ($projectionRows as $proj): ?>
                      <div class="d-flex justify-content-between small mt-1">
                        <span><?php echo h((string)$proj['periodo_label']); ?></span>
                        <strong><?php echo number_format((float)$proj['valor'], 2, ',', '.'); ?></strong>
                      </div>
                    <?php endforeach; ?>
                    <div class="small text-muted mt-2">Metodo: tendencia lineal promedio de los ultimos periodos.</div>
                    <div class="small text-muted">Uso academico y ejecutivo: orientacion de corto plazo, sujeto a revision cuando salga dato oficial.</div>
                  <?php endif; ?>
                </div>
              </div>
            </div>

            <?php if (count($semesterRows) > 0): ?>
              <div class="panel mb-3">
                <h4 class="h6 mb-2">Tendencia semestral (H1 vs H2)</h4>
                <div class="small-note mb-2">
                  Definicion rapida: <strong>H1</strong> = promedio de T1 y T2; <strong>H2</strong> = promedio de T3 y T4.
                  <strong>Delta H2-H1</strong> positivo indica que el segundo semestre estuvo por encima del primero.
                  Si falta algun trimestre, se promedia con los disponibles del semestre.
                </div>
                <div class="table-responsive">
                  <table class="table table-sm mb-0">
                    <thead><tr><th>Ano</th><th>H1 (T1-T2)</th><th>H2 (T3-T4)</th><th>Promedio anual</th><th>Delta H2-H1</th></tr></thead>
                    <tbody>
                    <?php foreach (array_slice($semesterRows, 0, 12) as $sem): ?>
                      <tr>
                        <td><?php echo (int)$sem['anio']; ?></td>
                        <td><?php echo $sem['h1'] !== null ? number_format((float)$sem['h1'], 2, ',', '.') : 'N/D'; ?></td>
                        <td><?php echo $sem['h2'] !== null ? number_format((float)$sem['h2'], 2, ',', '.') : 'N/D'; ?></td>
                        <td><?php echo number_format((float)$sem['avg'], 2, ',', '.'); ?></td>
                        <td><?php echo $sem['delta'] !== null ? number_format((float)$sem['delta'], 2, ',', '.') : 'N/D'; ?></td>
                      </tr>
                    <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              </div>
            <?php endif; ?>

            <?php if ($latestValue !== null): ?>
              <div class="panel mb-3">
                <div class="exec-title mb-1">Ultimo dato actualizado</div>
                <div>
                  <strong><?php echo number_format((float)$latestValue, 2, ',', '.'); ?> <?php echo h((string)($focusIndicator['unidad'] ?? '')); ?></strong>
                  | Periodo: <?php echo h($latestLabel); ?>
                  <?php if ($latestObservedAt !== ''): ?>
                    | Cargado: <?php echo h($latestObservedAt); ?>
                  <?php endif; ?>
                  <?php if ($latestSourceUrl !== ''): ?>
                    | Fuente del dato: <a target="_blank" rel="noopener" href="<?php echo h($latestSourceUrl); ?>">abrir</a>
                  <?php endif; ?>
                </div>
                <?php if ($latestSourceDetail !== ''): ?>
                  <div class="small text-muted mt-1">Detalle fuente: <?php echo h($latestSourceDetail); ?></div>
                <?php endif; ?>
              </div>
            <?php endif; ?>

            <div class="table-responsive">
              <table class="table table-sm">
                <thead>
                  <tr>
                    <th>Periodo</th>
                    <th>Valor</th>
                    <th>Fecha</th>
                    <th>Fuente</th>
                    <th>Obs</th>
                    <th class="text-end">Accion</th>
                  </tr>
                </thead>
                <tbody>
                  <?php if (count($seriesRowsDesc) === 0): ?>
                    <tr><td colspan="6" class="text-muted">Sin historico cargado.</td></tr>
                  <?php endif; ?>
                  <?php foreach ($seriesRowsDesc as $row): ?>
                    <tr>
                      <td><?php echo h(periodLabel((int)$row['periodo_anio'], isset($row['periodo_mes']) ? (int)$row['periodo_mes'] : null, isset($row['periodo_trimestre']) ? (int)$row['periodo_trimestre'] : null, (string)$focusIndicator['periodicidad'])); ?></td>
                      <td><?php echo number_format((float)$row['valor'], 4, ',', '.'); ?></td>
                      <td><?php echo h((string)($row['fecha_referencia'] ?? '')); ?></td>
                      <td class="small">
                        <?php $rowSourceUrl = trim((string)($row['fuente_url'] ?? '')); ?>
                        <?php if ($rowSourceUrl !== ''): ?>
                          <a target="_blank" rel="noopener" href="<?php echo h($rowSourceUrl); ?>">Ver fuente</a>
                        <?php else: ?>
                          <span class="text-muted">N/D</span>
                        <?php endif; ?>
                        <?php if (trim((string)($row['fuente_detalle'] ?? '')) !== ''): ?>
                          <div class="text-muted"><?php echo h((string)($row['fuente_detalle'] ?? '')); ?></div>
                        <?php endif; ?>
                      </td>
                      <td class="small"><?php echo h((string)($row['observaciones'] ?? '')); ?></td>
                      <td class="text-end">
                        <form method="post" class="d-inline">
                          <input type="hidden" name="action" value="delete_value">
                          <input type="hidden" name="value_id" value="<?php echo (int)$row['id']; ?>">
                          <input type="hidden" name="area_id" value="<?php echo (int)$areaId; ?>">
                          <input type="hidden" name="lock_area" value="<?php echo $isAreaLocked ? '1' : '0'; ?>">
                          <input type="hidden" name="focus_indicator_id" value="<?php echo (int)$focusIndicator['id']; ?>">
                          <button class="btn btn-sm btn-outline-danger" onclick="return confirm('Eliminar registro?');">Eliminar</button>
                        </form>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </section>

    <?php if (!$isToolsDirectivo && !$isHerramientasIndicator): ?>
    <section class="panel mb-4">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h2 class="h6 mb-0">Herramientas tecnicas de indicadores</h2>
        <?php if ($showTechTools): ?>
          <a class="btn btn-sm btn-outline-secondary" href="macro_contexto.php?area_id=<?php echo (int)$areaId; ?>&indicator_id=<?php echo (int)$indicatorId; ?><?php echo $isAreaLocked ? '&lock_area=1' : ''; ?>&tools_mode=<?php echo h($toolsMode); ?>">Ocultar modo tecnico</a>
        <?php else: ?>
          <a class="btn btn-sm btn-outline-primary" href="macro_contexto.php?area_id=<?php echo (int)$areaId; ?>&indicator_id=<?php echo (int)$indicatorId; ?><?php echo $isAreaLocked ? '&lock_area=1' : ''; ?>&tools_mode=<?php echo h($toolsMode); ?>&modo_tecnico=1">Mostrar modo tecnico</a>
        <?php endif; ?>
      </div>
      <?php if (!$showTechTools): ?>
        <div class="small-note mt-2">Uso recomendado: operacion 100% automatica con <strong>Sincronizar</strong> o <strong>Actualizar fuentes</strong>. Este editor es solo para configurar fuentes cuando un indicador nuevo no existe en el catalogo base.</div>
      <?php endif; ?>
      <details class="mt-2" <?php echo $showTechTools ? 'open' : ''; ?>>
        <summary class="fw-semibold">Editor de indicador y fuente (solo configuracion tecnica)</summary>
        <div class="small-note mb-2">Utilidad: definir codigo, periodicidad y ruta de lectura de la fuente (json/regex/dane/fred/dane_elic_xlsx/dane_icoced_xlsx/dane_fivi_mun_xlsx/banrep_dataserie). No requiere uso diario del gerente.</div>
        <form method="post" id="indicatorForm" class="row g-2">
          <input type="hidden" name="action" value="save_indicator">
          <input type="hidden" name="indicator_id" id="f_indicator_id" value="">
          <input type="hidden" name="area_id" value="<?php echo (int)$areaId; ?>">
          <input type="hidden" name="lock_area" value="<?php echo $isAreaLocked ? '1' : '0'; ?>">
          <input type="hidden" name="focus_indicator_id" value="<?php echo (int)$indicatorId; ?>">
          <div class="col-md-2"><label class="form-label">Codigo</label><input class="form-control mono" name="codigo" id="f_codigo" required></div>
          <div class="col-md-5"><label class="form-label">Nombre</label><input class="form-control" name="nombre" id="f_nombre" required></div>
          <div class="col-md-3"><label class="form-label">Categoria</label><input class="form-control" name="categoria" id="f_categoria" value="Macroeconomia"></div>
          <div class="col-md-2"><label class="form-label">Unidad</label><input class="form-control" name="unidad" id="f_unidad" value="%"></div>
          <div class="col-md-2">
            <label class="form-label">Periodicidad</label>
            <select class="form-select" name="periodicidad" id="f_periodicidad">
              <option value="mensual">Mensual</option>
              <option value="trimestral">Trimestral</option>
              <option value="anual">Anual</option>
            </select>
          </div>
          <div class="col-md-3">
            <label class="form-label">Tipo fuente</label>
            <select class="form-select" name="fuente_tipo" id="f_fuente_tipo">
              <option value="manual">manual</option>
              <option value="json">json</option>
              <option value="regex">regex</option>
              <option value="dane_pib_xlsx">dane_pib_xlsx</option>
              <option value="dane_ipvn_xlsx">dane_ipvn_xlsx</option>
              <option value="dane_elic_xlsx">dane_elic_xlsx</option>
              <option value="dane_icoced_xlsx">dane_icoced_xlsx</option>
              <option value="dane_fivi_mun_xlsx">dane_fivi_mun_xlsx</option>
              <option value="fred_csv">fred_csv</option>
              <option value="banrep_dataserie">banrep_dataserie</option>
            </select>
          </div>
          <div class="col-md-3"><label class="form-label">Fuente nombre</label><input class="form-control" name="fuente_nombre" id="f_fuente_nombre"></div>
          <div class="col-md-4"><label class="form-label">Fuente URL</label><input class="form-control" name="fuente_url" id="f_fuente_url" placeholder="https://..."></div>
          <div class="col-md-2"><label class="form-label">Orden</label><input class="form-control" type="number" name="orden_vis" id="f_orden_vis" value="100"></div>
          <div class="col-md-2">
            <label class="form-label">Activo</label>
            <select class="form-select" name="activo" id="f_activo"><option value="1">Si</option><option value="0">No</option></select>
          </div>
          <div class="col-md-4"><label class="form-label">json_rows_path</label><input class="form-control mono" name="json_rows_path" id="f_json_rows_path" placeholder="data.items"></div>
          <div class="col-md-4"><label class="form-label">json_value_path</label><input class="form-control mono" name="json_value_path" id="f_json_value_path" placeholder="value"></div>
          <div class="col-md-4"><label class="form-label">json_date_path</label><input class="form-control mono" name="json_date_path" id="f_json_date_path" placeholder="date"></div>
          <div class="col-md-6"><label class="form-label">regex_valor</label><input class="form-control mono" name="regex_valor" id="f_regex_valor" placeholder="/Valor:\\s*([0-9.,]+)/"></div>
          <div class="col-md-6"><label class="form-label">regex_fecha</label><input class="form-control mono" name="regex_fecha" id="f_regex_fecha" placeholder="/Fecha:\\s*([0-9\\/-]+)/"></div>
          <div class="col-md-12"><label class="form-label">Notas</label><input class="form-control" name="notas" id="f_notas"></div>
          <div class="col-md-12 d-flex gap-2">
            <button class="btn btn-primary" id="f_submit">Guardar indicador</button>
            <button type="button" class="btn btn-outline-secondary" id="f_reset">Nuevo</button>
          </div>
        </form>
      </details>
    </section>
    <?php endif; ?>
  </main>
  <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
  <script>
  (function () {
    const labels = <?php echo json_encode($chartLabels, JSON_UNESCAPED_UNICODE); ?>;
    const values = <?php echo json_encode($chartValues, JSON_UNESCAPED_UNICODE); ?>;
    const projLabels = <?php echo json_encode($projLabels, JSON_UNESCAPED_UNICODE); ?>;
    const projValues = <?php echo json_encode($projValues, JSON_UNESCAPED_UNICODE); ?>;
    const periodicity = <?php echo json_encode($focusPeriodicity, JSON_UNESCAPED_UNICODE); ?>;
    const unit = <?php echo json_encode($focusUnit, JSON_UNESCAPED_UNICODE); ?>;
    const yMinRaw = <?php echo $chartYMin !== null ? json_encode($chartYMin, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const yMaxRaw = <?php echo $chartYMax !== null ? json_encode($chartYMax, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const yMin = (typeof yMinRaw === 'number' && Number.isFinite(yMinRaw)) ? yMinRaw : undefined;
    const yMax = (typeof yMaxRaw === 'number' && Number.isFinite(yMaxRaw)) ? yMaxRaw : undefined;
    const compareLabels = <?php echo json_encode($compareChartLabels, JSON_UNESCAPED_UNICODE); ?>;
    const compareValues = <?php echo json_encode($compareChartValues, JSON_UNESCAPED_UNICODE); ?>;
    const compareProjLabels = <?php echo json_encode($compareProjLabels, JSON_UNESCAPED_UNICODE); ?>;
    const compareProjValues = <?php echo json_encode($compareProjValues, JSON_UNESCAPED_UNICODE); ?>;
    const comparePeriodicity = <?php echo json_encode($comparePeriodicity, JSON_UNESCAPED_UNICODE); ?>;
    const compareUnit = <?php echo json_encode($compareUnit, JSON_UNESCAPED_UNICODE); ?>;
    const focusCode = <?php echo json_encode((string)$focusCode, JSON_UNESCAPED_UNICODE); ?>;
    const compareCode = <?php echo json_encode($compareIndicator !== null ? (string)($compareIndicator['codigo'] ?? '') : '', JSON_UNESCAPED_UNICODE); ?>;
    const compareYMinRaw = <?php echo $compareChartYMin !== null ? json_encode($compareChartYMin, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const compareYMaxRaw = <?php echo $compareChartYMax !== null ? json_encode($compareChartYMax, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const compareYMin = (typeof compareYMinRaw === 'number' && Number.isFinite(compareYMinRaw)) ? compareYMinRaw : undefined;
    const compareYMax = (typeof compareYMaxRaw === 'number' && Number.isFinite(compareYMaxRaw)) ? compareYMaxRaw : undefined;
    const annualRollingLabels = <?php echo json_encode($annualRollingLabels, JSON_UNESCAPED_UNICODE); ?>;
    const annualRollingValues = <?php echo json_encode($annualRollingValues, JSON_UNESCAPED_UNICODE); ?>;
    const annualYearLabels = <?php echo json_encode($annualYearLabels, JSON_UNESCAPED_UNICODE); ?>;
    const annualYearValues = <?php echo json_encode($annualYearValues, JSON_UNESCAPED_UNICODE); ?>;
    const annualRollingUnit = <?php echo json_encode((string)$annualRollingUnit, JSON_UNESCAPED_UNICODE); ?>;
    const annualYearUnit = <?php echo json_encode((string)$annualYearUnit, JSON_UNESCAPED_UNICODE); ?>;
    const annualRollingYMinRaw = <?php echo $annualRollingYMin !== null ? json_encode($annualRollingYMin, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const annualRollingYMaxRaw = <?php echo $annualRollingYMax !== null ? json_encode($annualRollingYMax, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const annualYearYMinRaw = <?php echo $annualYearYMin !== null ? json_encode($annualYearYMin, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const annualYearYMaxRaw = <?php echo $annualYearYMax !== null ? json_encode($annualYearYMax, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const annualRollingYMin = (typeof annualRollingYMinRaw === 'number' && Number.isFinite(annualRollingYMinRaw)) ? annualRollingYMinRaw : undefined;
    const annualRollingYMax = (typeof annualRollingYMaxRaw === 'number' && Number.isFinite(annualRollingYMaxRaw)) ? annualRollingYMaxRaw : undefined;
    const annualYearYMin = (typeof annualYearYMinRaw === 'number' && Number.isFinite(annualYearYMinRaw)) ? annualYearYMinRaw : undefined;
    const annualYearYMax = (typeof annualYearYMaxRaw === 'number' && Number.isFinite(annualYearYMaxRaw)) ? annualYearYMaxRaw : undefined;
    const ipcLongTermLabels = <?php echo json_encode($ipcLongTermLabels, JSON_UNESCAPED_UNICODE); ?>;
    const ipcLongTermValues = <?php echo json_encode($ipcLongTermValues, JSON_UNESCAPED_UNICODE); ?>;
    const ipcLongTermYMinRaw = <?php echo $ipcLongTermYMin !== null ? json_encode($ipcLongTermYMin, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const ipcLongTermYMaxRaw = <?php echo $ipcLongTermYMax !== null ? json_encode($ipcLongTermYMax, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const ipcLongTermYMin = (typeof ipcLongTermYMinRaw === 'number' && Number.isFinite(ipcLongTermYMinRaw)) ? ipcLongTermYMinRaw : undefined;
    const ipcLongTermYMax = (typeof ipcLongTermYMaxRaw === 'number' && Number.isFinite(ipcLongTermYMaxRaw)) ? ipcLongTermYMaxRaw : undefined;
    const ipcBase100Labels = <?php echo json_encode($ipcBase100Labels, JSON_UNESCAPED_UNICODE); ?>;
    const ipcBase100Series = <?php echo json_encode($ipcBase100Series, JSON_UNESCAPED_UNICODE); ?>;
    const ipcBase100YMinRaw = <?php echo $ipcBase100YMin !== null ? json_encode($ipcBase100YMin, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const ipcBase100YMaxRaw = <?php echo $ipcBase100YMax !== null ? json_encode($ipcBase100YMax, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const ipcBase100YMin = (typeof ipcBase100YMinRaw === 'number' && Number.isFinite(ipcBase100YMinRaw)) ? ipcBase100YMinRaw : undefined;
    const ipcBase100YMax = (typeof ipcBase100YMaxRaw === 'number' && Number.isFinite(ipcBase100YMaxRaw)) ? ipcBase100YMaxRaw : undefined;
    const licAnnualLabels = <?php echo json_encode($licAnnualLabels, JSON_UNESCAPED_UNICODE); ?>;
    const licAnnualYoYLabels = <?php echo json_encode($licAnnualYoYLabels, JSON_UNESCAPED_UNICODE); ?>;
    const licAnnualYoYValues = <?php echo json_encode($licAnnualYoYValues, JSON_UNESCAPED_UNICODE); ?>;
    const licAnnualCloseLabels = <?php echo json_encode($licAnnualCloseLabels, JSON_UNESCAPED_UNICODE); ?>;
    const licAnnualCloseValues = <?php echo json_encode($licAnnualCloseValues, JSON_UNESCAPED_UNICODE); ?>;
    const licAnnualObjNuevoM2 = <?php echo json_encode($licAnnualObjNuevoM2, JSON_UNESCAPED_UNICODE); ?>;
    const licAnnualObjModM2 = <?php echo json_encode($licAnnualObjModM2, JSON_UNESCAPED_UNICODE); ?>;
    const licAnnualNatCartLabels = <?php echo json_encode($licAnnualNatCartLabels, JSON_UNESCAPED_UNICODE); ?>;
    const licAnnualNatValues = <?php echo json_encode($licAnnualNatValues, JSON_UNESCAPED_UNICODE); ?>;
    const licAnnualCartValues = <?php echo json_encode($licAnnualCartValues, JSON_UNESCAPED_UNICODE); ?>;
    const licBenchmarkLabels = <?php echo json_encode($licBenchmarkLabels, JSON_UNESCAPED_UNICODE); ?>;
    const licBenchmarkSeries = <?php echo json_encode($licBenchmarkSeries, JSON_UNESCAPED_UNICODE); ?>;
    const licAnnualNatCartYMinRaw = <?php echo $licAnnualNatCartYMin !== null ? json_encode($licAnnualNatCartYMin, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const licAnnualNatCartYMaxRaw = <?php echo $licAnnualNatCartYMax !== null ? json_encode($licAnnualNatCartYMax, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const licBenchmarkYMinRaw = <?php echo $licBenchmarkYMin !== null ? json_encode($licBenchmarkYMin, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const licBenchmarkYMaxRaw = <?php echo $licBenchmarkYMax !== null ? json_encode($licBenchmarkYMax, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const licTramiteYMinRaw = <?php echo $licTramiteYMin !== null ? json_encode($licTramiteYMin, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const licTramiteYMaxRaw = <?php echo $licTramiteYMax !== null ? json_encode($licTramiteYMax, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const licAnnualYoYYMinRaw = <?php echo $licAnnualYoYYMin !== null ? json_encode($licAnnualYoYYMin, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const licAnnualYoYYMaxRaw = <?php echo $licAnnualYoYYMax !== null ? json_encode($licAnnualYoYYMax, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const licAnnualCloseYMinRaw = <?php echo $licAnnualCloseYMin !== null ? json_encode($licAnnualCloseYMin, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const licAnnualCloseYMaxRaw = <?php echo $licAnnualCloseYMax !== null ? json_encode($licAnnualCloseYMax, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const licBenchmarkYMin = (typeof licBenchmarkYMinRaw === 'number' && Number.isFinite(licBenchmarkYMinRaw)) ? licBenchmarkYMinRaw : undefined;
    const licBenchmarkYMax = (typeof licBenchmarkYMaxRaw === 'number' && Number.isFinite(licBenchmarkYMaxRaw)) ? licBenchmarkYMaxRaw : undefined;
    const licTramiteYMin = (typeof licTramiteYMinRaw === 'number' && Number.isFinite(licTramiteYMinRaw)) ? licTramiteYMinRaw : undefined;
    const licTramiteYMax = (typeof licTramiteYMaxRaw === 'number' && Number.isFinite(licTramiteYMaxRaw)) ? licTramiteYMaxRaw : undefined;
    const licAnnualYoYYMin = (typeof licAnnualYoYYMinRaw === 'number' && Number.isFinite(licAnnualYoYYMinRaw)) ? licAnnualYoYYMinRaw : undefined;
    const licAnnualYoYYMax = (typeof licAnnualYoYYMaxRaw === 'number' && Number.isFinite(licAnnualYoYYMaxRaw)) ? licAnnualYoYYMaxRaw : undefined;
    const licAnnualCloseYMin = (typeof licAnnualCloseYMinRaw === 'number' && Number.isFinite(licAnnualCloseYMinRaw)) ? licAnnualCloseYMinRaw : undefined;
    const licAnnualCloseYMax = (typeof licAnnualCloseYMaxRaw === 'number' && Number.isFinite(licAnnualCloseYMaxRaw)) ? licAnnualCloseYMaxRaw : undefined;
    const licAnnualNatCartYMin = (typeof licAnnualNatCartYMinRaw === 'number' && Number.isFinite(licAnnualNatCartYMinRaw)) ? licAnnualNatCartYMinRaw : undefined;
    const licAnnualNatCartYMax = (typeof licAnnualNatCartYMaxRaw === 'number' && Number.isFinite(licAnnualNatCartYMaxRaw)) ? licAnnualNatCartYMaxRaw : undefined;
    const licCycleNatLabels = <?php echo json_encode($licCycleNatLabels, JSON_UNESCAPED_UNICODE); ?>;
    const licCycleNatSeries = <?php echo json_encode($licCycleNatSeries, JSON_UNESCAPED_UNICODE); ?>;
    const licCycleNatYMinRaw = <?php echo $licCycleNatYMin !== null ? json_encode($licCycleNatYMin, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const licCycleNatYMaxRaw = <?php echo $licCycleNatYMax !== null ? json_encode($licCycleNatYMax, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const licCycleNatYMin = (typeof licCycleNatYMinRaw === 'number' && Number.isFinite(licCycleNatYMinRaw)) ? licCycleNatYMinRaw : undefined;
    const licCycleNatYMax = (typeof licCycleNatYMaxRaw === 'number' && Number.isFinite(licCycleNatYMaxRaw)) ? licCycleNatYMaxRaw : undefined;
    const licCycleProxyLabels = <?php echo json_encode($licCycleProxyLabels, JSON_UNESCAPED_UNICODE); ?>;
    const licCycleProxySeries = <?php echo json_encode($licCycleProxySeries, JSON_UNESCAPED_UNICODE); ?>;
    const licCycleProxyYMinRaw = <?php echo $licCycleProxyYMin !== null ? json_encode($licCycleProxyYMin, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const licCycleProxyYMaxRaw = <?php echo $licCycleProxyYMax !== null ? json_encode($licCycleProxyYMax, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const licCycleProxyYMin = (typeof licCycleProxyYMinRaw === 'number' && Number.isFinite(licCycleProxyYMinRaw)) ? licCycleProxyYMinRaw : undefined;
    const licCycleProxyYMax = (typeof licCycleProxyYMaxRaw === 'number' && Number.isFinite(licCycleProxyYMaxRaw)) ? licCycleProxyYMaxRaw : undefined;
    const icocedLayerLabels = <?php echo json_encode($icocedLayerLabels, JSON_UNESCAPED_UNICODE); ?>;
    const icocedLayerSeries = <?php echo json_encode($icocedLayerSeries, JSON_UNESCAPED_UNICODE); ?>;
    const icocedLayerYMinRaw = <?php echo $icocedLayerYMin !== null ? json_encode($icocedLayerYMin, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const icocedLayerYMaxRaw = <?php echo $icocedLayerYMax !== null ? json_encode($icocedLayerYMax, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const icocedLayerYMin = (typeof icocedLayerYMinRaw === 'number' && Number.isFinite(icocedLayerYMinRaw)) ? icocedLayerYMinRaw : undefined;
    const icocedLayerYMax = (typeof icocedLayerYMaxRaw === 'number' && Number.isFinite(icocedLayerYMaxRaw)) ? icocedLayerYMaxRaw : undefined;
    const icocedUnifiedLabels = <?php echo json_encode($icocedUnifiedLabels, JSON_UNESCAPED_UNICODE); ?>;
    const icocedUnifiedSeries = <?php echo json_encode($icocedUnifiedSeries, JSON_UNESCAPED_UNICODE); ?>;
    const icocedUnifiedYMinRaw = <?php echo $icocedUnifiedYMin !== null ? json_encode($icocedUnifiedYMin, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const icocedUnifiedYMaxRaw = <?php echo $icocedUnifiedYMax !== null ? json_encode($icocedUnifiedYMax, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const icocedUnifiedYMin = (typeof icocedUnifiedYMinRaw === 'number' && Number.isFinite(icocedUnifiedYMinRaw)) ? icocedUnifiedYMinRaw : undefined;
    const icocedUnifiedYMax = (typeof icocedUnifiedYMaxRaw === 'number' && Number.isFinite(icocedUnifiedYMaxRaw)) ? icocedUnifiedYMaxRaw : undefined;
    const icocedCityBarLabels = <?php echo json_encode($icocedCityBarLabels, JSON_UNESCAPED_UNICODE); ?>;
    const icocedCityBarSeries = <?php echo json_encode($icocedCityBarSeries, JSON_UNESCAPED_UNICODE); ?>;
    const icocedCityBarYMinRaw = <?php echo $icocedCityBarYMin !== null ? json_encode($icocedCityBarYMin, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const icocedCityBarYMaxRaw = <?php echo $icocedCityBarYMax !== null ? json_encode($icocedCityBarYMax, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const icocedCityBarYMin = (typeof icocedCityBarYMinRaw === 'number' && Number.isFinite(icocedCityBarYMinRaw)) ? icocedCityBarYMinRaw : undefined;
    const icocedCityBarYMax = (typeof icocedCityBarYMaxRaw === 'number' && Number.isFinite(icocedCityBarYMaxRaw)) ? icocedCityBarYMaxRaw : undefined;
    const accessBenchmarkLabels = <?php echo json_encode($accessBenchmarkLabels, JSON_UNESCAPED_UNICODE); ?>;
    const accessBenchmarkSeries = <?php echo json_encode($accessBenchmarkSeries, JSON_UNESCAPED_UNICODE); ?>;
    const accessBenchmarkYMinRaw = <?php echo $accessBenchmarkYMin !== null ? json_encode($accessBenchmarkYMin, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const accessBenchmarkYMaxRaw = <?php echo $accessBenchmarkYMax !== null ? json_encode($accessBenchmarkYMax, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const accessBenchmarkYMin = (typeof accessBenchmarkYMinRaw === 'number' && Number.isFinite(accessBenchmarkYMinRaw)) ? accessBenchmarkYMinRaw : undefined;
    const accessBenchmarkYMax = (typeof accessBenchmarkYMaxRaw === 'number' && Number.isFinite(accessBenchmarkYMaxRaw)) ? accessBenchmarkYMaxRaw : undefined;
    const creditosCarteraLabels = <?php echo json_encode($creditosCarteraLabels, JSON_UNESCAPED_UNICODE); ?>;
    const creditosCarteraValues = <?php echo json_encode($creditosCarteraValues, JSON_UNESCAPED_UNICODE); ?>;
    const creditosCarteraYMinRaw = <?php echo $creditosCarteraYMin !== null ? json_encode($creditosCarteraYMin, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const creditosCarteraYMaxRaw = <?php echo $creditosCarteraYMax !== null ? json_encode($creditosCarteraYMax, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const creditosCarteraYMin = (typeof creditosCarteraYMinRaw === 'number' && Number.isFinite(creditosCarteraYMinRaw)) ? creditosCarteraYMinRaw : undefined;
    const creditosCarteraYMax = (typeof creditosCarteraYMaxRaw === 'number' && Number.isFinite(creditosCarteraYMaxRaw)) ? creditosCarteraYMaxRaw : undefined;
    const creditosCrecLabels = <?php echo json_encode($creditosCrecLabels, JSON_UNESCAPED_UNICODE); ?>;
    const creditosCrecValues = <?php echo json_encode($creditosCrecValues, JSON_UNESCAPED_UNICODE); ?>;
    const creditosCrecYMinRaw = <?php echo $creditosCrecYMin !== null ? json_encode($creditosCrecYMin, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const creditosCrecYMaxRaw = <?php echo $creditosCrecYMax !== null ? json_encode($creditosCrecYMax, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const creditosCrecYMin = (typeof creditosCrecYMinRaw === 'number' && Number.isFinite(creditosCrecYMinRaw)) ? creditosCrecYMinRaw : undefined;
    const creditosCrecYMax = (typeof creditosCrecYMaxRaw === 'number' && Number.isFinite(creditosCrecYMaxRaw)) ? creditosCrecYMaxRaw : undefined;
    const creditosMoraLabels = <?php echo json_encode($creditosMoraLabels, JSON_UNESCAPED_UNICODE); ?>;
    const creditosMoraValues = <?php echo json_encode($creditosMoraValues, JSON_UNESCAPED_UNICODE); ?>;
    const creditosMoraYMinRaw = <?php echo $creditosMoraYMin !== null ? json_encode($creditosMoraYMin, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const creditosMoraYMaxRaw = <?php echo $creditosMoraYMax !== null ? json_encode($creditosMoraYMax, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const creditosMoraYMin = (typeof creditosMoraYMinRaw === 'number' && Number.isFinite(creditosMoraYMinRaw)) ? creditosMoraYMinRaw : undefined;
    const creditosMoraYMax = (typeof creditosMoraYMaxRaw === 'number' && Number.isFinite(creditosMoraYMaxRaw)) ? creditosMoraYMaxRaw : undefined;
    const creditosTasaLabels = <?php echo json_encode($creditosTasaLabels, JSON_UNESCAPED_UNICODE); ?>;
    const creditosTasaValues = <?php echo json_encode($creditosTasaValues, JSON_UNESCAPED_UNICODE); ?>;
    const creditosTasaYMinRaw = <?php echo $creditosTasaYMin !== null ? json_encode($creditosTasaYMin, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const creditosTasaYMaxRaw = <?php echo $creditosTasaYMax !== null ? json_encode($creditosTasaYMax, JSON_UNESCAPED_UNICODE) : 'null'; ?>;
    const creditosTasaYMin = (typeof creditosTasaYMinRaw === 'number' && Number.isFinite(creditosTasaYMinRaw)) ? creditosTasaYMinRaw : undefined;
    const creditosTasaYMax = (typeof creditosTasaYMaxRaw === 'number' && Number.isFinite(creditosTasaYMaxRaw)) ? creditosTasaYMaxRaw : undefined;
    const hasPercentUnit = (u) => String(u || '').includes('%');
    const valueToText = (v, decimals = 2) => Number(v).toLocaleString('es-CO', { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
    const valueWithUnit = (v, u, decimals = 2) => {
      if (v === null || Number.isNaN(v)) return 'N/D';
      const base = valueToText(v, decimals);
      return hasPercentUnit(u) ? `${base}%` : (u ? `${base} ${u}` : base);
    };
    const parseQuarterLabel = (labelRaw) => {
      const label = String(labelRaw || '');
      const m = label.match(/^(\d{4})\sT([1-4])$/);
      if (!m) return null;
      return { year: m[1], q: Number(m[2]) };
    };
    const quarterYearPlugin = {
      id: 'quarterYearPlugin',
      afterDraw(chart, _args, opts) {
        if (!opts || !opts.enabled) return;
        const scale = chart.scales.x;
        if (!scale) return;
        const labelsRaw = chart.data.labels || [];
        const ctx = chart.ctx;
        const chartArea = chart.chartArea;
        const groups = [];
        for (let i = 0; i < labelsRaw.length; i++) {
          const meta = parseQuarterLabel(labelsRaw[i]);
          if (!meta) continue;
          if (groups.length === 0 || groups[groups.length - 1].year !== meta.year) {
            groups.push({ year: meta.year, start: i, end: i });
          } else {
            groups[groups.length - 1].end = i;
          }
        }
        if (groups.length === 0) return;
        ctx.save();
        ctx.strokeStyle = 'rgba(66,90,120,.22)';
        ctx.lineWidth = 1;
        for (let i = 1; i < groups.length; i++) {
          const x = scale.getPixelForValue(groups[i].start) - 0.5;
          ctx.beginPath();
          ctx.moveTo(x, chartArea.top);
          ctx.lineTo(x, chartArea.bottom);
          ctx.stroke();
        }
        ctx.fillStyle = '#425a78';
        ctx.font = '600 11px Segoe UI, Arial, sans-serif';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'top';
        const yPos = scale.bottom + 20;
        groups.forEach((g) => {
          const x1 = scale.getPixelForValue(g.start);
          const x2 = scale.getPixelForValue(g.end);
          ctx.fillText(g.year, (x1 + x2) / 2, yPos);
        });
        ctx.restore();
      }
    };
    const valueLabelPlugin = {
      id: 'valueLabelPlugin',
      afterDatasetsDraw(chart, _args, opts) {
        if (!opts || !opts.enabled) return;
        const periodicityMode = String(opts.periodicity || '');
        const ds = chart.data.datasets[0];
        const meta = chart.getDatasetMeta(0);
        if (!ds || !meta) return;
        const data = Array.isArray(ds.data) ? ds.data : [];
        let valid = 0;
        for (let i = 0; i < data.length; i++) {
          const v = data[i];
          if (typeof v === 'number' && Number.isFinite(v)) valid++;
        }
        const maxLabels = Number(opts.maxLabels || 0);
        if (maxLabels > 0 && valid > maxLabels) return;
        const ctx = chart.ctx;
        ctx.save();
        ctx.fillStyle = '#22364f';
        ctx.font = periodicityMode === 'trimestral' ? '600 9px Segoe UI, Arial, sans-serif' : '600 10px Segoe UI, Arial, sans-serif';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        meta.data.forEach((el, i) => {
          const raw = data[i];
          if (typeof raw !== 'number' || !Number.isFinite(raw)) return;
          const txt = valueToText(raw, 2);
          const y = el.y + (raw >= 0 ? -10 : 10);
          if (periodicityMode === 'trimestral') {
            ctx.save();
            ctx.translate(el.x, y);
            ctx.rotate(-Math.PI / 2);
            ctx.fillText(txt, 0, 0);
            ctx.restore();
          } else {
            ctx.fillText(txt, el.x, y);
          }
        });
        ctx.restore();
      }
    };
    const endValuePlugin = {
      id: 'endValuePlugin',
      afterDatasetsDraw(chart, _args, opts) {
        if (!opts || !opts.enabled) return;
        const unitMode = String(opts.unit || '');
        const ctx = chart.ctx;
        const findDatasetIndex = (labelText) => {
          const ds = chart.data.datasets || [];
          for (let i = 0; i < ds.length; i++) {
            if (String(ds[i].label || '') === labelText) return i;
          }
          return -1;
        };
        const paintEnd = (datasetIndex, color) => {
          const ds = chart.data.datasets[datasetIndex];
          const meta = chart.getDatasetMeta(datasetIndex);
          if (!ds || !meta || !Array.isArray(ds.data)) return;
          let idx = -1;
          for (let i = ds.data.length - 1; i >= 0; i--) {
            const v = ds.data[i];
            if (typeof v === 'number' && Number.isFinite(v)) {
              idx = i;
              break;
            }
          }
          if (idx < 0 || !meta.data[idx]) return;
          const v = Number(ds.data[idx]);
          const pt = meta.data[idx];
          ctx.save();
          ctx.fillStyle = color;
          ctx.font = '700 12px Segoe UI, Arial, sans-serif';
          ctx.textAlign = 'left';
          ctx.textBaseline = 'middle';
          ctx.fillText(valueWithUnit(v, unitMode, 2), pt.x + 8, pt.y - 2);
          ctx.restore();
        };
        const trendIdx = findDatasetIndex('Tendencia');
        if (trendIdx >= 0) {
          paintEnd(trendIdx, '#b41414');
          return;
        }
        const histIdx = findDatasetIndex('Historico oficial');
        if (histIdx >= 0) {
          paintEnd(histIdx, '#114a7a');
        }
      }
    };
    function renderMacroChart(canvasId, cfg) {
      const cv = document.getElementById(canvasId);
      if (!cv || !Array.isArray(cfg.labels) || cfg.labels.length === 0) return;
      const localLabels = cfg.labels;
      const localValues = Array.isArray(cfg.values) ? cfg.values : [];
      const localProjLabels = Array.isArray(cfg.projLabels) ? cfg.projLabels : [];
      const localProjValues = Array.isArray(cfg.projValues) ? cfg.projValues : [];
      const showProjection = cfg.showProjection !== false && localProjLabels.length > 0 && localProjValues.length > 0;
      const localPeriodicity = String(cfg.periodicity || 'mensual');
      const localUnit = String(cfg.unit || '');
      const localCode = String(cfg.code || '');
      const forceBarTrend = localCode === 'COMP_VIV_TUR_CART';
      const isIndexSeries = !forceBarTrend && (localCode === 'IPC_INDICE_TRIM' || String(localUnit).toLowerCase().includes('indice'));
      const localYMin = (typeof cfg.yMin === 'number' && Number.isFinite(cfg.yMin)) ? cfg.yMin : undefined;
      const localYMax = (typeof cfg.yMax === 'number' && Number.isFinite(cfg.yMax)) ? cfg.yMax : undefined;
      const mergedLabels = showProjection ? localLabels.concat(localProjLabels) : localLabels.slice();
      const hist = showProjection ? localValues.concat(new Array(localProjLabels.length).fill(null)) : localValues.slice();
      const projPrefix = showProjection ? (new Array(localLabels.length).fill(null).concat(localProjValues)) : [];
      const histBackground = hist.map((v) => {
        if (typeof v !== 'number' || !Number.isFinite(v)) return 'rgba(0,0,0,0)';
        if (v >= 0) return 'rgba(143,143,143,.62)';
        return 'rgba(120,120,120,.38)';
      });
      const histBorder = hist.map((v) => {
        if (typeof v !== 'number' || !Number.isFinite(v)) return 'rgba(0,0,0,0)';
        if (v >= 0) return 'rgba(120,120,120,.95)';
        return 'rgba(96,96,96,.92)';
      });
      const trendBase = localValues.map((v, idx, arr) => {
        if (v === null || Number.isNaN(v)) return null;
        const from = Math.max(0, idx - 3);
        const windowVals = arr.slice(from, idx + 1).filter((x) => x !== null && !Number.isNaN(x));
        if (windowVals.length < 2) return null;
        return windowVals.reduce((acc, x) => acc + Number(x), 0) / windowVals.length;
      });
      const trendSeries = showProjection ? trendBase.concat(new Array(localProjLabels.length).fill(null)) : trendBase.slice();
      const tickLabel = (rawLabel) => {
        const label = String(rawLabel || '');
        if (localPeriodicity === 'trimestral') {
          const parsed = parseQuarterLabel(label);
          if (!parsed) return '';
          return parsed.q === 1 ? 'I' : parsed.q === 2 ? 'II' : parsed.q === 3 ? 'III' : 'IV';
        }
        if (localPeriodicity === 'mensual') {
          const m = label.match(/^(\d{4})-(\d{2})$/);
          if (!m) return '';
          const mm = m[2];
          const y = m[1];
          return mm === '01' ? `${mm}\n${y}` : mm;
        }
        return label;
      };

      let datasets = [];
      if (isIndexSeries) {
        datasets = [
          {
            type: 'line',
            label: 'Historico oficial',
            data: hist,
            borderColor: '#1b5d97',
            backgroundColor: 'rgba(27,93,151,.08)',
            borderWidth: 2.6,
            cubicInterpolationMode: 'monotone',
            tension: 0.25,
            fill: false,
            pointRadius: 0,
            pointHoverRadius: 3,
            spanGaps: false,
            order: 1
          },
          {
            type: 'line',
            label: 'Tendencia',
            data: trendSeries,
            borderColor: '#0f3f6b',
            backgroundColor: 'rgba(15,63,107,.08)',
            borderWidth: 2.1,
            cubicInterpolationMode: 'monotone',
            tension: 0.22,
            fill: false,
            pointRadius: 0,
            pointHoverRadius: 3,
            spanGaps: false,
            order: 2
          }
        ];
        if (showProjection) {
          datasets.push({
            type: 'line',
            label: 'Proyeccion no oficial',
            data: projPrefix,
            borderColor: '#f08c00',
            borderDash: [7, 5],
            borderWidth: 2.4,
            tension: 0.2,
            fill: false,
            pointRadius: 0,
            pointHoverRadius: 3,
            spanGaps: false,
            order: 3
          });
        }
      } else {
        datasets = [
          {
            type: 'bar',
            label: 'Historico oficial',
            data: hist,
            borderColor: histBorder,
            backgroundColor: histBackground,
            borderWidth: 1,
            order: 1,
            barPercentage: localPeriodicity === 'trimestral' ? 0.82 : 0.64,
            categoryPercentage: localPeriodicity === 'trimestral' ? 0.92 : 0.78,
            maxBarThickness: localPeriodicity === 'trimestral' ? 18 : 28
          },
          {
            type: 'line',
            label: 'Tendencia',
            data: trendSeries,
            borderColor: '#c41515',
            backgroundColor: 'rgba(196,31,31,.08)',
            borderWidth: 3.2,
            cubicInterpolationMode: 'monotone',
            tension: 0.35,
            fill: false,
            pointRadius: 0,
            pointHoverRadius: 3,
            spanGaps: false,
            order: 2
          }
        ];
        if (showProjection) {
          datasets.push({
            type: 'line',
            label: 'Proyeccion no oficial',
            data: projPrefix,
            borderColor: '#f08c00',
            borderDash: [7, 5],
            borderWidth: 2.4,
            tension: 0.2,
            fill: false,
            pointRadius: 0,
            pointHoverRadius: 3,
            spanGaps: false,
            order: 3
          });
        }
      }

      new Chart(cv, {
        plugins: [quarterYearPlugin, valueLabelPlugin, endValuePlugin],
        type: isIndexSeries ? 'line' : 'bar',
        data: {
          labels: mergedLabels,
          datasets
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          resizeDelay: 120,
          animation: { duration: 280 },
          layout: {
            padding: {
              bottom: localPeriodicity === 'trimestral' ? 30 : 6,
              right: 26
            }
          },
          interaction: { mode: 'index', intersect: false },
          plugins: {
            legend: {
              position: 'bottom',
              labels: {
                boxWidth: 22,
                usePointStyle: false,
                color: '#324a68'
              }
            },
            quarterYearPlugin: { enabled: localPeriodicity === 'trimestral' },
            valueLabelPlugin: {
              enabled: !isIndexSeries,
              periodicity: localPeriodicity,
              maxLabels: localPeriodicity === 'trimestral' ? 44 : (localPeriodicity === 'anual' ? 16 : 24)
            },
            endValuePlugin: { enabled: true, unit: localUnit },
            tooltip: {
              callbacks: {
                title: (items) => {
                  if (!items || items.length === 0) return '';
                  const idx = items[0].dataIndex;
                  return String(mergedLabels[idx] || '');
                },
                label: (ctx) => {
                  const v = ctx.parsed.y;
                  if (v === null || Number.isNaN(v)) return `${ctx.dataset.label}: N/D`;
                  return `${ctx.dataset.label}: ${valueWithUnit(v, localUnit, 2)}`;
                }
              }
            }
          },
          scales: {
            x: {
              ticks: {
                autoSkip: localPeriodicity === 'trimestral' ? false : true,
                maxTicksLimit: localPeriodicity === 'trimestral' ? 52 : 16,
                maxRotation: 0,
                minRotation: 0,
                font: { size: localPeriodicity === 'trimestral' ? 10 : 11 },
                callback: function(value) {
                  return tickLabel(this.getLabelForValue(value));
                }
              },
              grid: {
                color: localPeriodicity === 'trimestral' ? 'rgba(20,60,105,.05)' : 'rgba(20,60,105,.08)'
              }
            },
            y: {
              min: localYMin,
              max: localYMax,
              title: {
                display: localUnit !== '',
                text: localUnit !== '' ? `Valor (${localUnit})` : 'Valor'
              },
              ticks: {
                callback: (v) => valueToText(v, 1)
              },
              grid: {
                color: (ctx) => (ctx.tick && ctx.tick.value === 0) ? 'rgba(17,54,97,.38)' : 'rgba(20,60,105,.10)'
              }
            }
          }
        }
      });
    }

    function renderLicBenchmarkChart() {
      const cv = document.getElementById('licenciasChartBenchmark');
      if (!cv || !Array.isArray(licBenchmarkLabels) || licBenchmarkLabels.length === 0) return;
      const colorByCode = {
        CARTAGENA: 'rgba(16,90,167,.78)',
        BARRANQUILLA: 'rgba(237,125,49,.72)',
        SANTAMARTA: 'rgba(112,173,71,.72)',
        BOGOTA: 'rgba(91,155,213,.72)',
        MEDELLIN: 'rgba(165,165,165,.72)',
        BOLIVAR_TOTAL: 'rgba(38,74,133,.86)'
      };
      const datasets = (Array.isArray(licBenchmarkSeries) ? licBenchmarkSeries : []).map((s) => {
        const code = String(s.code || '');
        const base = colorByCode[code] || 'rgba(120,120,120,.68)';
        const border = base.replace('.72', '.96').replace('.78', '.96').replace('.86', '.96').replace('.68', '.92');
        return {
          type: 'bar',
          label: String(s.name || code),
          data: Array.isArray(s.values) ? s.values : [],
          backgroundColor: base,
          borderColor: border,
          borderWidth: 1,
          barPercentage: 0.84,
          categoryPercentage: 0.74,
          maxBarThickness: 24
        };
      });
      new Chart(cv, {
        type: 'bar',
        data: {
          labels: licBenchmarkLabels,
          datasets
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          animation: { duration: 220 },
          interaction: { mode: 'index', intersect: false },
          plugins: {
            legend: { position: 'bottom' },
            tooltip: {
              callbacks: {
                label: (ctx) => `${ctx.dataset.label}: ${valueToText(ctx.parsed.y || 0, 0)} m2`
              }
            }
          },
          scales: {
            x: {
              grid: { color: 'rgba(20,60,105,.08)' }
            },
            y: {
              min: licBenchmarkYMin,
              max: licBenchmarkYMax,
              ticks: { callback: (v) => valueToText(v, 0) },
              title: { display: true, text: 'm2 aprobados (anual)' },
              grid: { color: 'rgba(20,60,105,.10)' }
            }
          }
        }
      });
    }

    function renderLicAnnualNatCartChart() {
      const cv = document.getElementById('licenciasChartAnnualNatCart');
      if (!cv || !Array.isArray(licAnnualNatCartLabels) || licAnnualNatCartLabels.length === 0) return;
      new Chart(cv, {
        type: 'bar',
        data: {
          labels: licAnnualNatCartLabels,
          datasets: [
            {
              label: 'Nacional (m2 anual)',
              data: Array.isArray(licAnnualNatValues) ? licAnnualNatValues : [],
              backgroundColor: 'rgba(32,40,56,.82)',
              borderColor: 'rgba(32,40,56,.98)',
              borderWidth: 1,
              barPercentage: 0.86,
              categoryPercentage: 0.66,
              maxBarThickness: 28
            },
            {
              label: 'Cartagena (m2 anual)',
              data: Array.isArray(licAnnualCartValues) ? licAnnualCartValues : [],
              backgroundColor: 'rgba(16,90,167,.78)',
              borderColor: 'rgba(16,90,167,.96)',
              borderWidth: 1,
              barPercentage: 0.86,
              categoryPercentage: 0.66,
              maxBarThickness: 28
            }
          ]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          animation: { duration: 220 },
          interaction: { mode: 'index', intersect: false },
          plugins: {
            legend: { position: 'bottom' },
            tooltip: {
              callbacks: {
                label: (ctx) => `${ctx.dataset.label}: ${valueToText(ctx.parsed.y || 0, 0)} m2`
              }
            }
          },
          scales: {
            x: { grid: { color: 'rgba(20,60,105,.08)' } },
            y: {
              min: licAnnualNatCartYMin,
              max: licAnnualNatCartYMax,
              ticks: { callback: (v) => valueToText(v, 0) },
              title: { display: true, text: 'm2 aprobados por ano (ene-dic)' },
              grid: { color: 'rgba(20,60,105,.10)' }
            }
          }
        }
      });
    }

    function renderLicCycleChart(canvasId, labels, series, yMin, yMax) {
      const cv = document.getElementById(canvasId);
      if (!cv || !Array.isArray(labels) || labels.length === 0 || !Array.isArray(series) || series.length === 0) return;
      const colorByCode = {
        NAT_41: '#114a7a',
        NAT_42: '#8a5a00',
        NAT_43: '#2f7d32',
        PRX_41: '#2f7db2',
        PRX_42: '#cc7a00',
        PRX_43: '#4f9d57'
      };
      const datasets = series.map((s) => {
        const code = String(s.code || '').toUpperCase();
        const color = colorByCode[code] || '#5c677d';
        const qualityTag = String(s.quality_tag || '').toUpperCase();
        const isProxyLow = qualityTag === 'BAJA' || code === 'PRX_42';
        return {
          type: 'line',
          label: String(s.name || code),
          data: Array.isArray(s.values) ? s.values : [],
          borderColor: color,
          backgroundColor: 'rgba(0,0,0,0)',
          borderWidth: code.startsWith('NAT_') ? 2.8 : 2.2,
          borderDash: isProxyLow ? [6, 4] : [],
          tension: 0.18,
          pointRadius: 2,
          pointHoverRadius: 4,
          spanGaps: false
        };
      });
      new Chart(cv, {
        type: 'line',
        data: {
          labels,
          datasets
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          animation: { duration: 220 },
          interaction: { mode: 'index', intersect: false },
          plugins: {
            legend: { position: 'bottom' },
            tooltip: {
              callbacks: {
                label: (ctx) => `${ctx.dataset.label}: ${valueWithUnit(ctx.parsed.y, '%', 2)}`
              }
            }
          },
          scales: {
            x: {
              grid: { color: 'rgba(20,60,105,.08)' }
            },
            y: {
              min: yMin,
              max: yMax,
              ticks: { callback: (v) => valueToText(v, 1) + '%' },
              title: { display: true, text: 'Variacion anual (%)' },
              grid: { color: 'rgba(20,60,105,.10)' }
            }
          }
        }
      });
    }

    function renderLicTramiteChart() {
      const cv = document.getElementById('licenciasChartTramite');
      if (!cv || !Array.isArray(licAnnualLabels) || licAnnualLabels.length === 0) return;
      new Chart(cv, {
        type: 'bar',
        data: {
          labels: licAnnualLabels,
          datasets: [
            {
              label: 'Objeto nuevo (m2)',
              data: Array.isArray(licAnnualObjNuevoM2) ? licAnnualObjNuevoM2 : [],
              backgroundColor: 'rgba(18,103,180,.72)',
              borderColor: 'rgba(18,103,180,.95)',
              borderWidth: 1
            },
            {
              label: 'Objeto modificacion (m2)',
              data: Array.isArray(licAnnualObjModM2) ? licAnnualObjModM2 : [],
              backgroundColor: 'rgba(217,83,79,.68)',
              borderColor: 'rgba(190,55,52,.95)',
              borderWidth: 1
            }
          ]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          animation: { duration: 220 },
          plugins: {
            legend: { position: 'bottom' },
            tooltip: {
              callbacks: {
                label: (ctx) => `${ctx.dataset.label}: ${valueToText(ctx.parsed.y || 0, 0)} m2`
              }
            }
          },
          scales: {
            x: {
              stacked: true,
              grid: { color: 'rgba(20,60,105,.08)' }
            },
            y: {
              stacked: true,
              min: licTramiteYMin,
              max: licTramiteYMax,
              ticks: { callback: (v) => valueToText(v, 0) },
              title: { display: true, text: 'm2 por ano' },
              grid: { color: 'rgba(20,60,105,.10)' }
            }
          }
        }
      });
    }

    function renderIcocedLayersChart() {
      const cv = document.getElementById('icocedLayersChart');
      if (!cv || !Array.isArray(icocedLayerLabels) || icocedLayerLabels.length === 0) return;
      const colorByCode = {
        COSTO_TOTAL_EDIF_CART: '#102a43',
        COSTO_TOTAL_EDIF_CART_LOCAL: '#005f99',
        COSTO_MANO_OBRA_CART: '#3a7d44',
        COSTO_MATERIALES: '#6b5b95',
        COSTO_CEMENTO_CART: '#d97706',
        COSTO_ACERO_CORR_CART: '#b91c1c',
        COSTO_CONCRETO_CART: '#64748b'
      };
      const hiddenByDefault = new Set(['COSTO_CEMENTO_CART', 'COSTO_ACERO_CORR_CART', 'COSTO_CONCRETO_CART']);
      const datasets = (Array.isArray(icocedLayerSeries) ? icocedLayerSeries : []).map((s) => {
        const code = String(s.code || '').toUpperCase();
        const color = colorByCode[code] || '#5c677d';
        return {
          type: 'line',
          label: String(s.name || code),
          data: Array.isArray(s.values) ? s.values : [],
          borderColor: color,
          backgroundColor: 'rgba(0,0,0,0)',
          borderWidth: code === 'COSTO_TOTAL_EDIF_CART' ? 3.1 : 2.2,
          pointRadius: 0,
          pointHoverRadius: 3,
          spanGaps: false,
          tension: 0.18,
          hidden: hiddenByDefault.has(code)
        };
      });
      if (datasets.length === 0) return;
      new Chart(cv, {
        type: 'line',
        data: {
          labels: icocedLayerLabels,
          datasets
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          animation: { duration: 240 },
          interaction: { mode: 'index', intersect: false },
          plugins: {
            legend: { position: 'bottom' },
            tooltip: {
              callbacks: {
                label: (ctx) => `${ctx.dataset.label}: ${valueWithUnit(ctx.parsed.y, '% YoY', 2)}`
              }
            }
          },
          scales: {
            x: {
              ticks: {
                maxRotation: 0,
                minRotation: 0
              },
              grid: { color: 'rgba(20,60,105,.08)' }
            },
            y: {
              min: icocedLayerYMin,
              max: icocedLayerYMax,
              ticks: { callback: (v) => valueToText(v, 1) + '%' },
              title: { display: true, text: 'Variacion anual (%)' },
              grid: { color: 'rgba(20,60,105,.10)' }
            }
          }
        }
      });
    }

    function renderIcocedUnifiedChart() {
      const cv = document.getElementById('icocedUnifiedChart');
      if (!cv || !Array.isArray(icocedUnifiedLabels) || icocedUnifiedLabels.length === 0) return;
      const colorByCode = {
        NACIONAL: '#111827',
        CARTAGENA: '#0f4c81',
        BARRANQUILLA: '#d97706',
        MONTERIA: '#2f855a',
        BOGOTA: '#2563eb',
        MEDELLIN: '#6b7280',
        COSTO_TOTAL_EDIF_CART_LOCAL: '#005f99',
        COSTO_MATERIALES: '#6b5b95',
        COSTO_MANO_OBRA_CART: '#3a7d44',
        COSTO_CEMENTO_CART: '#c2410c',
        COSTO_ACERO_CORR_CART: '#b91c1c',
        COSTO_CONCRETO_CART: '#64748b'
      };
      const hiddenByDefault = new Set(['COSTO_CEMENTO_CART', 'COSTO_ACERO_CORR_CART', 'COSTO_CONCRETO_CART']);
      const componentCodes = new Set(['COSTO_TOTAL_EDIF_CART_LOCAL', 'COSTO_MATERIALES', 'COSTO_MANO_OBRA_CART', 'COSTO_CEMENTO_CART', 'COSTO_ACERO_CORR_CART', 'COSTO_CONCRETO_CART']);
      const datasets = (Array.isArray(icocedUnifiedSeries) ? icocedUnifiedSeries : []).map((s) => {
        const code = String(s.code || '').toUpperCase();
        const color = colorByCode[code] || '#4b5563';
        const isComponent = componentCodes.has(code);
        return {
          type: 'line',
          label: String(s.name || code),
          data: Array.isArray(s.values) ? s.values : [],
          borderColor: color,
          backgroundColor: 'rgba(0,0,0,0)',
          borderWidth: code === 'NACIONAL' || code === 'CARTAGENA' ? 3 : 2,
          borderDash: isComponent ? [6, 4] : [],
          pointRadius: 2,
          pointHoverRadius: 4,
          spanGaps: false,
          tension: 0.16,
          hidden: hiddenByDefault.has(code)
        };
      });
      if (datasets.length === 0) return;
      new Chart(cv, {
        type: 'line',
        data: {
          labels: icocedUnifiedLabels,
          datasets
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          animation: { duration: 240 },
          interaction: { mode: 'index', intersect: false },
          plugins: {
            legend: { position: 'bottom' },
            tooltip: {
              callbacks: {
                label: (ctx) => `${ctx.dataset.label}: ${valueWithUnit(ctx.parsed.y, '% anual', 2)}`
              }
            }
          },
          scales: {
            x: {
              grid: { color: 'rgba(20,60,105,.08)' }
            },
            y: {
              min: icocedUnifiedYMin,
              max: icocedUnifiedYMax,
              ticks: { callback: (v) => valueToText(v, 1) + '%' },
              title: { display: true, text: 'Variacion anual (%)' },
              grid: { color: 'rgba(20,60,105,.10)' }
            }
          }
        }
      });
    }

    function renderIcocedCityBarsChart() {
      const cv = document.getElementById('icocedCityBarsChart');
      if (!cv || !Array.isArray(icocedCityBarLabels) || icocedCityBarLabels.length === 0) return;
      const colorByCode = {
        CARTAGENA: 'rgba(15,76,129,.78)',
        BARRANQUILLA: 'rgba(217,119,6,.72)',
        MONTERIA: 'rgba(47,133,90,.76)',
        BOGOTA: 'rgba(37,99,235,.72)',
        MEDELLIN: 'rgba(107,114,128,.72)'
      };
      const datasets = (Array.isArray(icocedCityBarSeries) ? icocedCityBarSeries : []).map((s) => {
        const code = String(s.code || '').toUpperCase();
        const base = colorByCode[code] || 'rgba(120,120,120,.68)';
        const border = base.replace('.72', '.96').replace('.76', '.96').replace('.78', '.96').replace('.68', '.92');
        return {
          type: 'bar',
          label: String(s.name || code),
          data: Array.isArray(s.values) ? s.values : [],
          backgroundColor: base,
          borderColor: border,
          borderWidth: 1,
          barPercentage: 0.84,
          categoryPercentage: 0.72,
          maxBarThickness: 24
        };
      });
      if (datasets.length === 0) return;
      new Chart(cv, {
        type: 'bar',
        data: {
          labels: icocedCityBarLabels,
          datasets
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          animation: { duration: 220 },
          interaction: { mode: 'index', intersect: false },
          plugins: {
            legend: { position: 'bottom' },
            tooltip: {
              callbacks: {
                label: (ctx) => `${ctx.dataset.label}: ${valueWithUnit(ctx.parsed.y, '% anual', 2)}`
              }
            }
          },
          scales: {
            x: {
              grid: { color: 'rgba(20,60,105,.08)' }
            },
            y: {
              min: icocedCityBarYMin,
              max: icocedCityBarYMax,
              ticks: { callback: (v) => valueToText(v, 1) + '%' },
              title: { display: true, text: 'Variacion anual (%)' },
              grid: { color: 'rgba(20,60,105,.10)' }
            }
          }
        }
      });
    }

    function renderIpcBase100Chart() {
      const cv = document.getElementById('ipcBase100Chart');
      if (!cv || !Array.isArray(ipcBase100Labels) || ipcBase100Labels.length === 0) return;
      const datasets = (Array.isArray(ipcBase100Series) ? ipcBase100Series : []).map((s, idx) => {
        const color = String(s.color || (idx === 0 ? '#1f3b73' : (idx === 1 ? '#0f766e' : '#b45309')));
        return {
          type: 'line',
          label: String(s.name || `Serie ${idx + 1}`),
          data: Array.isArray(s.values) ? s.values : [],
          borderColor: color,
          backgroundColor: 'rgba(0,0,0,0)',
          borderWidth: 2.6,
          pointRadius: 2,
          pointHoverRadius: 4,
          spanGaps: false,
          tension: 0.12
        };
      });
      if (datasets.length === 0) return;
      new Chart(cv, {
        type: 'line',
        data: {
          labels: ipcBase100Labels,
          datasets
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          animation: { duration: 220 },
          interaction: { mode: 'index', intersect: false },
          plugins: {
            legend: { position: 'bottom' },
            tooltip: {
              callbacks: {
                label: (ctx) => `${ctx.dataset.label}: ${valueToText(ctx.parsed.y, 2)} (base=100)`
              }
            }
          },
          scales: {
            x: {
              grid: { color: 'rgba(20,60,105,.08)' }
            },
            y: {
              min: ipcBase100YMin,
              max: ipcBase100YMax,
              ticks: { callback: (v) => valueToText(v, 0) },
              title: { display: true, text: 'Indice reescalado (base inicio=100)' },
              grid: { color: 'rgba(20,60,105,.10)' }
            }
          }
        }
      });
    }

    function renderAccessBenchmarkChart() {
      const cv = document.getElementById('accessBenchmarkChart');
      if (!cv || !Array.isArray(accessBenchmarkLabels) || accessBenchmarkLabels.length === 0) return;
      const colorByCode = {
        CARTAGENA: 'rgba(16,90,167,.78)',
        BARRANQUILLA: 'rgba(237,125,49,.72)',
        SANTAMARTA: 'rgba(112,173,71,.72)',
        MONTERIA: 'rgba(97, 156, 89, .78)',
        BOGOTA: 'rgba(91,155,213,.72)',
        MEDELLIN: 'rgba(165,165,165,.72)',
        BOLIVAR_TOTAL: 'rgba(38,74,133,.86)',
        NACIONAL: 'rgba(32,40,56,.86)'
      };
      const focusCodeUpper = String(focusCode || '').toUpperCase();
      const isMarketPriceBenchmark = focusCodeUpper === 'IPVN' || focusCodeUpper === 'IPVU';
      const isIpcBenchmark = focusCodeUpper === 'INFLACION_IPC_TRIM' || focusCodeUpper === 'IPC_INDICE_TRIM';
      const isIcocedBenchmark = focusCodeUpper === 'COSTO_TOTAL_EDIF_CART';
      const isExecBenchmark = isMarketPriceBenchmark || isIpcBenchmark || isIcocedBenchmark;
      const benchmarkTooltipUnit = (isIpcBenchmark || isIcocedBenchmark) ? '% anual' : unit;
      const marketExecPriority = new Set(['CARTAGENA', 'BARRANQUILLA', 'MONTERIA', 'BOGOTA', 'MEDELLIN', 'NACIONAL']);
      const datasets = (Array.isArray(accessBenchmarkSeries) ? accessBenchmarkSeries : []).map((s) => {
        const code = String(s.code || '').toUpperCase();
        const base = colorByCode[code] || 'rgba(120,120,120,.68)';
        const border = base.replace('.72', '.96').replace('.78', '.96').replace('.86', '.96').replace('.68', '.92');
        return {
          type: 'bar',
          label: String(s.name || code),
          data: Array.isArray(s.values) ? s.values : [],
          backgroundColor: base,
          borderColor: border,
          borderWidth: 1,
          barPercentage: 0.84,
          categoryPercentage: 0.74,
          maxBarThickness: 24,
          hidden: isExecBenchmark && !marketExecPriority.has(code)
        };
      });
      new Chart(cv, {
        type: 'bar',
        data: {
          labels: accessBenchmarkLabels,
          datasets
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          animation: { duration: 220 },
          interaction: { mode: 'index', intersect: false },
          plugins: {
            legend: { position: 'bottom' },
            tooltip: {
              callbacks: {
                label: (ctx) => `${ctx.dataset.label}: ${valueWithUnit(ctx.parsed.y, benchmarkTooltipUnit, 2)}`
              }
            }
          },
          scales: {
            x: {
              grid: { color: 'rgba(20,60,105,.08)' }
            },
            y: {
              min: accessBenchmarkYMin,
              max: accessBenchmarkYMax,
              ticks: { callback: (v) => valueToText(v, 1) },
              title: { display: true, text: (isMarketPriceBenchmark || isIpcBenchmark || isIcocedBenchmark) ? 'Variacion anual (%)' : (unit !== '' ? `Valor anual (${unit})` : 'Valor anual') },
              grid: { color: 'rgba(20,60,105,.10)' }
            }
          }
        }
      });
    }

    renderMacroChart('macroChart', {
      labels,
      values,
      projLabels,
      projValues,
      periodicity,
      unit,
      code: focusCode,
      yMin,
      yMax
    });
    renderMacroChart('macroChartCompare', {
      labels: compareLabels,
      values: compareValues,
      projLabels: compareProjLabels,
      projValues: compareProjValues,
      periodicity: comparePeriodicity,
      unit: compareUnit,
      code: compareCode,
      yMin: compareYMin,
      yMax: compareYMax
    });
    renderLicAnnualNatCartChart();
    renderLicCycleChart('licenciasChartNat414243', licCycleNatLabels, licCycleNatSeries, licCycleNatYMin, licCycleNatYMax);
    renderLicCycleChart('licenciasChartProxy414243', licCycleProxyLabels, licCycleProxySeries, licCycleProxyYMin, licCycleProxyYMax);
    renderLicBenchmarkChart();
    renderLicTramiteChart();
    renderIcocedLayersChart();
    renderIcocedUnifiedChart();
    renderIcocedCityBarsChart();
    renderMacroChart('licenciasChartAnnualYoY', {
      labels: licAnnualYoYLabels,
      values: licAnnualYoYValues,
      projLabels: [],
      projValues: [],
      periodicity: 'anual',
      unit: '% YoY',
      code: 'LICENCIAS_ANUAL_YOY',
      yMin: licAnnualYoYYMin,
      yMax: licAnnualYoYYMax,
      showProjection: false
    });
    renderMacroChart('licenciasChartAnnualClose', {
      labels: licAnnualCloseLabels,
      values: licAnnualCloseValues,
      projLabels: [],
      projValues: [],
      periodicity: 'anual',
      unit: 'm2 anual',
      code: 'LICENCIAS_ANUAL_CIERRE',
      yMin: licAnnualCloseYMin,
      yMax: licAnnualCloseYMax,
      showProjection: false
    });
    renderAccessBenchmarkChart();
    renderMacroChart('macroChartAnnualRolling', {
      labels: annualRollingLabels,
      values: annualRollingValues,
      projLabels: [],
      projValues: [],
      periodicity: 'trimestral',
      unit: annualRollingUnit,
      code: `${focusCode}_ANUAL4T`,
      yMin: annualRollingYMin,
      yMax: annualRollingYMax,
      showProjection: false
    });
    renderMacroChart('macroChartAnnualYear', {
      labels: annualYearLabels,
      values: annualYearValues,
      projLabels: [],
      projValues: [],
      periodicity: 'anual',
      unit: annualYearUnit,
      code: `${focusCode}_ANUAL`,
      yMin: annualYearYMin,
      yMax: annualYearYMax,
      showProjection: false
    });
    renderMacroChart('creditosChartCartera', {
      labels: creditosCarteraLabels,
      values: creditosCarteraValues,
      projLabels: [],
      projValues: [],
      periodicity: 'mensual',
      unit: 'COP corrientes',
      code: 'CARTERA_CREDITO_HIPOTECARIO',
      yMin: creditosCarteraYMin,
      yMax: creditosCarteraYMax,
      showProjection: false
    });
    renderMacroChart('creditosChartCrecimiento', {
      labels: creditosCrecLabels,
      values: creditosCrecValues,
      projLabels: [],
      projValues: [],
      periodicity: 'mensual',
      unit: '% YoY',
      code: 'CRECIMIENTO_CARTERA_HIPOTECARIA',
      yMin: creditosCrecYMin,
      yMax: creditosCrecYMax,
      showProjection: false
    });
    renderMacroChart('creditosChartMorosidad', {
      labels: creditosMoraLabels,
      values: creditosMoraValues,
      projLabels: [],
      projValues: [],
      periodicity: 'mensual',
      unit: '%',
      code: 'MOROSIDAD_HIPOTECARIA',
      yMin: creditosMoraYMin,
      yMax: creditosMoraYMax,
      showProjection: false
    });
    renderMacroChart('creditosChartTasa', {
      labels: creditosTasaLabels,
      values: creditosTasaValues,
      projLabels: [],
      projValues: [],
      periodicity: 'mensual',
      unit: '% EA',
      code: 'TASA_INTERES_HIPOTECARIA',
      yMin: creditosTasaYMin,
      yMax: creditosTasaYMax,
      showProjection: false
    });
    renderMacroChart('ipcLongTermChart', {
      labels: ipcLongTermLabels,
      values: ipcLongTermValues,
      projLabels: [],
      projValues: [],
      periodicity: 'anual',
      unit: '% YoY',
      code: 'INFLACION_IPC_LARGO_PLAZO',
      yMin: ipcLongTermYMin,
      yMax: ipcLongTermYMax,
      showProjection: false
    });
    renderIpcBase100Chart();

    const form = document.getElementById('indicatorForm');
    const newBtn = document.getElementById('newIndicatorBtn');
    const resetBtn = document.getElementById('f_reset');
    const submitBtn = document.getElementById('f_submit');
    const map = {
      id: document.getElementById('f_indicator_id'),
      codigo: document.getElementById('f_codigo'),
      nombre: document.getElementById('f_nombre'),
      categoria: document.getElementById('f_categoria'),
      periodicidad: document.getElementById('f_periodicidad'),
      unidad: document.getElementById('f_unidad'),
      fuenteNombre: document.getElementById('f_fuente_nombre'),
      fuenteUrl: document.getElementById('f_fuente_url'),
      fuenteTipo: document.getElementById('f_fuente_tipo'),
      jsonRowsPath: document.getElementById('f_json_rows_path'),
      jsonValuePath: document.getElementById('f_json_value_path'),
      jsonDatePath: document.getElementById('f_json_date_path'),
      regexValor: document.getElementById('f_regex_valor'),
      regexFecha: document.getElementById('f_regex_fecha'),
      notas: document.getElementById('f_notas'),
      ordenVis: document.getElementById('f_orden_vis'),
      activo: document.getElementById('f_activo')
    };

    function resetForm() {
      if (!form) return;
      form.reset();
      map.id.value = '';
      map.categoria.value = 'Macroeconomia';
      map.periodicidad.value = 'mensual';
      map.unidad.value = '%';
      map.fuenteTipo.value = 'manual';
      map.ordenVis.value = '100';
      map.activo.value = '1';
      submitBtn.textContent = 'Guardar indicador';
      map.codigo.focus();
    }

    document.querySelectorAll('.js-edit-ind').forEach((btn) => {
      btn.addEventListener('click', () => {
        map.id.value = btn.getAttribute('data-id') || '';
        map.codigo.value = btn.getAttribute('data-codigo') || '';
        map.nombre.value = btn.getAttribute('data-nombre') || '';
        map.categoria.value = btn.getAttribute('data-categoria') || '';
        map.periodicidad.value = btn.getAttribute('data-periodicidad') || 'mensual';
        map.unidad.value = btn.getAttribute('data-unidad') || '%';
        map.fuenteNombre.value = btn.getAttribute('data-fuente-nombre') || '';
        map.fuenteUrl.value = btn.getAttribute('data-fuente-url') || '';
        map.fuenteTipo.value = btn.getAttribute('data-fuente-tipo') || 'manual';
        map.jsonRowsPath.value = btn.getAttribute('data-json-rows-path') || '';
        map.jsonValuePath.value = btn.getAttribute('data-json-value-path') || '';
        map.jsonDatePath.value = btn.getAttribute('data-json-date-path') || '';
        map.regexValor.value = btn.getAttribute('data-regex-valor') || '';
        map.regexFecha.value = btn.getAttribute('data-regex-fecha') || '';
        map.notas.value = btn.getAttribute('data-notas') || '';
        map.ordenVis.value = btn.getAttribute('data-orden-vis') || '100';
        map.activo.value = btn.getAttribute('data-activo') || '1';
        submitBtn.textContent = 'Actualizar indicador';
        map.codigo.focus();
        window.scrollTo({ top: document.body.scrollHeight, behavior: 'smooth' });
      });
    });

    document.querySelectorAll('.indicator-card[data-view-url]').forEach((card) => {
      const goToCardUrl = () => {
        const url = card.getAttribute('data-view-url') || '';
        if (url !== '') window.location.href = url;
      };
      card.addEventListener('click', (ev) => {
        if (ev.target && ev.target.closest('a,button,form,input,select,textarea,label')) return;
        goToCardUrl();
      });
      card.addEventListener('keydown', (ev) => {
        if (ev.key === 'Enter' || ev.key === ' ') {
          ev.preventDefault();
          goToCardUrl();
        }
      });
    });

    const indicatorAccordion = Array.from(document.querySelectorAll('details.index-accordion[data-accordion="indicator-groups"]'));
    indicatorAccordion.forEach((item) => {
      item.addEventListener('toggle', () => {
        if (!item.open) return;
        indicatorAccordion.forEach((other) => {
          if (other !== item) other.open = false;
        });
      });
    });

    const macroGoalSelect = document.getElementById('macroGoalSelect');
    const macroGoalGuide = document.getElementById('macroGoalGuide');
    const macroGoalRules = {
      avaluo: {
        title: 'Objetivo: emitir concepto para avaluo',
        indicators: 'Licencias (actividad edificadora), IPVN/IPVU (precio), vacancia/tiempo de venta (oferta-demanda), accesibilidad/tasa (capacidad de compra).',
        reading: 'Si precios suben pero absorcion cae y accesibilidad baja, el concepto debe ser de cautela (no solo valorizacion).',
        output: 'Salida: texto tecnico sustentado con periodo, fuente y fecha de actualizacion de cada indicador.'
      },
      arriendo: {
        title: 'Objetivo: definir precio de arriendo anual',
        indicators: 'Inflacion IPC, tasa BanRep, vacancia de cartera, tiempo promedio de arriendo y benchmark territorial.',
        reading: 'Si vacancia sube y dias de colocacion se alargan, priorizar absorcion y evitar sobreprecio.',
        output: 'Salida: banda de canon (piso-objetivo-techo) por zona/tipo con seguimiento mensual.'
      },
      venta: {
        title: 'Objetivo: definir precio de venta',
        indicators: 'IPVN, IPVU, accesibilidad, creditos hipotecarios y tiempo promedio de venta.',
        reading: 'Si accesibilidad se deteriora y tiempos de venta suben, ajustar expectativa de cierre y ritmo de descuento.',
        output: 'Salida: precio de lista y precio de cierre esperado con argumento de mercado.'
      },
      captacion: {
        title: 'Objetivo: priorizar captacion',
        indicators: 'Vacancia, absorcion por zona, costos de construccion y dinamica de precios (IPVN/IPVU).',
        reading: 'Priorizar zonas con mejor rotacion y menor riesgo de permanencia en inventario.',
        output: 'Salida: ranking de microzonas objetivo con criterio de margen y velocidad.'
      },
      comite: {
        title: 'Objetivo: preparar comite comercial',
        indicators: 'Semaforo macro, herramientas (accion-riesgo-tareas), comparativos anuales y trazabilidad de fuente.',
        reading: 'Presentar decision con evidencia: indicador, periodo, formula aplicada y fecha de actualizacion.',
        output: 'Salida: decision formal de semana (sube/manten/ajusta) y plan operativo.'
      }
    };

    const renderMacroGoalGuide = () => {
      if (!macroGoalSelect || !macroGoalGuide) return;
      const key = String(macroGoalSelect.value || 'avaluo');
      const cfg = macroGoalRules[key] || macroGoalRules.avaluo;
      macroGoalGuide.innerHTML =
        `<strong>${cfg.title}</strong><br>` +
        `<strong>Indicadores minimos:</strong> ${cfg.indicators}<br>` +
        `<strong>Regla de lectura:</strong> ${cfg.reading}<br>` +
        `<strong>Salida esperada:</strong> ${cfg.output}`;
    };
    if (macroGoalSelect && macroGoalGuide) {
      macroGoalSelect.addEventListener('change', renderMacroGoalGuide);
      renderMacroGoalGuide();
    }

    if (newBtn) newBtn.addEventListener('click', () => {
      resetForm();
      const formDetails = form ? form.closest('details') : null;
      if (formDetails) formDetails.open = true;
      if (form) form.scrollIntoView({ behavior: 'smooth', block: 'start' });
    });
    if (resetBtn) resetBtn.addEventListener('click', resetForm);
  })();
  </script>
</body>
</html>


