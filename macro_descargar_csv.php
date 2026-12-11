<?php
declare(strict_types=1);
session_start();
require_once __DIR__ . '/includes/db.php';

function tableExists(mysqli $db, string $table): bool
{
    $safe = preg_replace('/[^a-zA-Z0-9_]+/', '', $table) ?? '';
    if ($safe === '') return false;
    $q = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($safe) . "'");
    return $q instanceof mysqli_result && $q->num_rows > 0;
}

$areaId = isset($_GET['area_id']) ? (int)$_GET['area_id'] : 0;
$indicatorId = isset($_GET['indicator_id']) ? (int)$_GET['indicator_id'] : 0;
if ($areaId <= 0) {
    $areasCandidates = [];
    $prefix = defined('DB_PREFIX') ? (string)DB_PREFIX : 'wp_';
    $areasCandidates[] = trim($prefix) . 'jet_cct_areas_presupuesto';
    if ($areasCandidates[0] !== 'wp_jet_cct_areas_presupuesto') $areasCandidates[] = 'wp_jet_cct_areas_presupuesto';
    $areasCandidates[] = 'areas';
    foreach (array_values(array_unique($areasCandidates)) as $tbl) {
        try {
            if ($tbl === 'areas') {
                $rsArea = $mysqli->query(
                    "SELECT id
                     FROM `areas`
                     WHERE COALESCE(TRIM(nombre), '') <> ''
                     ORDER BY (CASE WHEN LOWER(nombre) LIKE '%econ%' THEN 0 ELSE 1 END), nombre
                     LIMIT 1"
                );
                if ($rsArea instanceof mysqli_result) {
                    $rowArea = $rsArea->fetch_assoc();
                    $areaId = (int)($rowArea['id'] ?? 0);
                    $rsArea->close();
                }
            } else {
                $safeTbl = $mysqli->real_escape_string($tbl);
                $rsArea = $mysqli->query(
                    "SELECT _ID
                     FROM `{$safeTbl}`
                     WHERE COALESCE(TRIM(nombre_area), '') <> ''
                     ORDER BY (CASE WHEN LOWER(nombre_area) LIKE '%econ%' THEN 0 ELSE 1 END), nombre_area
                     LIMIT 1"
                );
                if ($rsArea instanceof mysqli_result) {
                    $rowArea = $rsArea->fetch_assoc();
                    $areaId = (int)($rowArea['_ID'] ?? 0);
                    $rsArea->close();
                }
            }
        } catch (Throwable $e) {
            // Sigue intentando.
        }
        if ($areaId > 0) break;
    }
}
if ($areaId <= 0) {
    http_response_code(400);
    exit('Area invalida.');
}
if ($indicatorId <= 0) {
    http_response_code(400);
    exit('Indicador invalido.');
}

$st = $mysqli->prepare('SELECT id,codigo,nombre FROM macro_indicadores WHERE id=? AND area_id=? LIMIT 1');
if (!$st) {
    http_response_code(500);
    exit('No se pudo preparar consulta de indicador.');
}
$st->bind_param('ii', $indicatorId, $areaId);
$st->execute();
$indicator = $st->get_result()->fetch_assoc();
$st->close();
if (!is_array($indicator)) {
    http_response_code(404);
    exit('Indicador no encontrado para esta area.');
}

$rows = [];
if (tableExists($mysqli, 'macro_accesibilidad_ciudad_anual')) {
    $stRows = $mysqli->prepare(
        'SELECT periodo_anio,scope_code,valor,observaciones
         FROM macro_accesibilidad_ciudad_anual
         WHERE indicador_id=?
         ORDER BY periodo_anio ASC, scope_code ASC'
    );
    if ($stRows) {
        $stRows->bind_param('i', $indicatorId);
        $stRows->execute();
        $rows = $stRows->get_result()->fetch_all(MYSQLI_ASSOC);
        $stRows->close();
    }
}

$code = strtoupper(trim((string)($indicator['codigo'] ?? 'INDICADOR')));
$stamp = date('Ymd_His');
$filename = 'macro_' . $code . '_comparativo_' . $stamp . '.csv';
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store, no-cache, must-revalidate');

$out = fopen('php://output', 'wb');
if (!is_resource($out)) {
    http_response_code(500);
    exit('No se pudo generar CSV.');
}
fwrite($out, "\xEF\xBB\xBF");
fputcsv($out, ['anio', 'scope_code', 'valor', 'observaciones'], ';');
foreach ($rows as $r) {
    fputcsv($out, [
        (int)($r['periodo_anio'] ?? 0),
        (string)($r['scope_code'] ?? ''),
        (string)($r['valor'] ?? ''),
        (string)($r['observaciones'] ?? ''),
    ], ';');
}
fclose($out);
exit;
