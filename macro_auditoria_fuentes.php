<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
require __DIR__ . '/includes/db.php';

function h(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
}

function qv(string $k): string
{
    return trim((string)($_GET[$k] ?? ''));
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

$areas = [];
$areasCandidates = [];
$prefix = defined('DB_PREFIX') ? (string)DB_PREFIX : 'wp_';
$areasCandidates[] = trim($prefix) . 'jet_cct_areas_presupuesto';
if ($areasCandidates[0] !== 'wp_jet_cct_areas_presupuesto') $areasCandidates[] = 'wp_jet_cct_areas_presupuesto';
$areasCandidates[] = 'areas';
foreach (array_values(array_unique($areasCandidates)) as $tbl) {
    try {
        if ($tbl === 'areas') {
            $rsAreas = $mysqli->query(
                "SELECT id AS id, nombre AS nombre
                 FROM `areas`
                 WHERE COALESCE(TRIM(nombre), '') <> ''
                 ORDER BY nombre"
            );
        } else {
            $safeTbl = $mysqli->real_escape_string($tbl);
            $rsAreas = $mysqli->query(
                "SELECT _ID AS id, nombre_area AS nombre
                 FROM `{$safeTbl}`
                 WHERE COALESCE(TRIM(nombre_area), '') <> ''
                 ORDER BY nombre_area"
            );
        }
        if ($rsAreas instanceof mysqli_result) {
            $areas = $rsAreas->fetch_all(MYSQLI_ASSOC);
            $rsAreas->close();
            if (count($areas) > 0) break;
        }
    } catch (Throwable $e) {
        // Sigue con siguiente fuente.
    }
}
if (count($areas) === 0) {
    http_response_code(400);
    exit('No se encontraron areas disponibles para auditoria.');
}
$areasById = [];
foreach ($areas as $a) { $areasById[(int)$a['id']] = (string)$a['nombre']; }

$economicaAreaId = 0;
foreach ($areas as $a) {
    $name = (string)($a['nombre'] ?? '');
    if (preg_match('/econ/i', $name) === 1) {
        $economicaAreaId = (int)($a['id'] ?? 0);
        break;
    }
}

if (qv('unlock_area') === '1') unset($_SESSION['locked_area_id']);
$requestedAreaId = (int)(qv('area_id') !== '' ? qv('area_id') : 0);
$lockAreaRequested = qv('lock_area') === '1';
if ($lockAreaRequested && $requestedAreaId > 0 && isset($areasById[$requestedAreaId])) {
    $_SESSION['locked_area_id'] = $requestedAreaId;
}
$lockedAreaId = (int)($_SESSION['locked_area_id'] ?? 0);
$isAreaLocked = $lockedAreaId > 0 && isset($areasById[$lockedAreaId]);

$defaultAreaId = 0;
if ($isAreaLocked) $defaultAreaId = $lockedAreaId;
elseif ($economicaAreaId > 0) $defaultAreaId = $economicaAreaId;
elseif (count($areas) > 0) $defaultAreaId = (int)$areas[0]['id'];

$areaId = $requestedAreaId > 0 ? $requestedAreaId : $defaultAreaId;
if ($isAreaLocked) $areaId = $lockedAreaId;
if ($areaId <= 0 || !isset($areasById[$areaId])) {
    http_response_code(400);
    exit('No hay area valida para cargar auditoria.');
}
if ($isAreaLocked) {
    $areas = array_values(array_filter(
        $areas,
        static fn(array $row): bool => (int)($row['id'] ?? 0) === $lockedAreaId
    ));
}
$areaName = (string)$areasById[$areaId];

$estado = strtolower(qv('estado'));
if (!in_array($estado, ['todos', 'ok', 'warning', 'error'], true)) $estado = 'todos';
$q = qv('q');

$indicators = [];
$stI = $mysqli->prepare('SELECT id,codigo,nombre,fuente_tipo,fuente_nombre,fuente_url FROM macro_indicadores WHERE area_id=? AND activo=1 ORDER BY categoria,orden_vis,nombre');
$stI->bind_param('i', $areaId);
$stI->execute();
$indicators = $stI->get_result()->fetch_all(MYSQLI_ASSOC);
$stI->close();

$latestDataByIndicator = [];
if (count($indicators) > 0) {
    $ids = [];
    foreach ($indicators as $i) {
        $id = (int)($i['id'] ?? 0);
        if ($id > 0) $ids[] = $id;
    }
    if (count($ids) > 0) {
        $idList = implode(',', array_map('intval', $ids));
        $sqlLatest = "
            SELECT mv.*
            FROM macro_indicadores_valores mv
            INNER JOIN (
                SELECT indicador_id, MAX(id) AS max_id
                FROM macro_indicadores_valores
                WHERE indicador_id IN ($idList)
                GROUP BY indicador_id
            ) x ON x.max_id = mv.id
        ";
        $rsL = $mysqli->query($sqlLatest);
        if ($rsL) {
            $rowsL = $rsL->fetch_all(MYSQLI_ASSOC);
            foreach ($rowsL as $r) {
                $iid = (int)($r['indicador_id'] ?? 0);
                if ($iid > 0) $latestDataByIndicator[$iid] = $r;
            }
            $rsL->close();
        }
    }
}

$latestSyncByIndicator = [];
if (tableExists($mysqli, 'macro_sync_log')) {
    $stS = $mysqli->prepare(
        'SELECT sl.*
         FROM macro_sync_log sl
         INNER JOIN (
            SELECT indicador_id, MAX(id) AS max_id
            FROM macro_sync_log
            WHERE area_id=?
            GROUP BY indicador_id
         ) x ON x.max_id = sl.id'
    );
    if ($stS) {
        $stS->bind_param('i', $areaId);
        $stS->execute();
        $rowsS = $stS->get_result()->fetch_all(MYSQLI_ASSOC);
        $stS->close();
        foreach ($rowsS as $r) {
            $iid = (int)($r['indicador_id'] ?? 0);
            if ($iid > 0) $latestSyncByIndicator[$iid] = $r;
        }
    }
}

$rows = [];
foreach ($indicators as $ind) {
    $iid = (int)($ind['id'] ?? 0);
    if ($iid <= 0) continue;
    $sync = $latestSyncByIndicator[$iid] ?? null;
    $estadoRaw = strtolower(trim((string)($sync['estado'] ?? '')));
    if (!in_array($estadoRaw, ['ok', 'warning', 'error'], true)) $estadoRaw = 'na';
    if ($estado !== 'todos' && $estadoRaw !== $estado) continue;

    $syncAtRaw = trim((string)($sync['checked_at'] ?? ''));
    $syncAt = 'N/D';
    if ($syncAtRaw !== '') {
        $ts = strtotime($syncAtRaw);
        $syncAt = $ts !== false ? date('Y-m-d H:i:s', $ts) : $syncAtRaw;
    }

    $dataAt = 'Sin datos';
    if (isset($latestDataByIndicator[$iid]) && is_array($latestDataByIndicator[$iid])) {
        $d = $latestDataByIndicator[$iid];
        $obs = trim((string)($d['observado_en'] ?? ''));
        if ($obs !== '') {
            $ts = strtotime($obs);
            $dataAt = $ts !== false ? date('Y-m-d H:i:s', $ts) : $obs;
        } else {
            $ref = trim((string)($d['fecha_referencia'] ?? ''));
            if ($ref !== '') {
                $ts = strtotime($ref);
                $dataAt = $ts !== false ? date('Y-m-d', $ts) : $ref;
            }
        }
    }

    $estadoLbl = 'Sin verificacion';
    if ($estadoRaw === 'ok') $estadoLbl = 'OK';
    elseif ($estadoRaw === 'warning') $estadoLbl = 'Advertencia';
    elseif ($estadoRaw === 'error') $estadoLbl = 'Error';

    $urlConfig = trim((string)($ind['fuente_url'] ?? ''));
    $urlDirect = trim((string)($sync['source_url_directa'] ?? ''));
    if ($urlDirect === '') $urlDirect = trim((string)($sync['source_url_config'] ?? ''));
    if ($urlDirect === '') $urlDirect = $urlConfig;

    $detail = trim((string)($sync['detalle'] ?? ''));
    $err = trim((string)($sync['error_detalle'] ?? ''));
    if ($err !== '') $detail = $detail !== '' ? ($detail . ' | ' . $err) : $err;

    $haystack = strtolower(
        (string)($ind['nombre'] ?? '') . ' ' .
        (string)($ind['codigo'] ?? '') . ' ' .
        $urlDirect . ' ' . $detail . ' ' . $estadoLbl
    );
    if ($q !== '' && !str_contains($haystack, strtolower($q))) continue;

    $rows[] = [
        'id' => $iid,
        'nombre' => (string)($ind['nombre'] ?? ''),
        'codigo' => (string)($ind['codigo'] ?? ''),
        'fuente_tipo' => (string)($ind['fuente_tipo'] ?? 'manual'),
        'fuente_nombre' => (string)($ind['fuente_nombre'] ?? ''),
        'url_config' => $urlConfig,
        'url_direct' => $urlDirect,
        'sync_at' => $syncAt,
        'data_at' => $dataAt,
        'estado' => $estadoLbl,
        'periodo' => trim((string)($sync['latest_periodo'] ?? '')),
        'inserted' => (int)($sync['inserted_count'] ?? 0),
        'updated' => (int)($sync['updated_count'] ?? 0),
        'unchanged' => (int)($sync['unchanged_count'] ?? 0),
        'detalle' => $detail,
    ];
}

$base = ['area_id' => $areaId];
if ($isAreaLocked) $base['lock_area'] = 1;
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Auditoria de fuentes</title>
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
  <style>
    body { background:#eef2f8; }
    .shell { max-width: 1500px; margin: 20px auto; }
    .panel { background:#fff; border:1px solid #d8e0ec; border-radius:14px; padding:16px; }
    .mono { font-family: Consolas, "Courier New", monospace; }
    .small-note { color:#5b6f8c; }
  </style>
</head>
<body>
  <div class="shell">
    <section class="panel mb-3">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
        <div>
          <h1 class="h4 mb-1">Auditoria de fuentes oficiales</h1>
          <div class="text-muted">Area: <strong><?php echo h($areaName); ?></strong></div>
        </div>
        <div class="d-flex gap-2">
          <?php
            $backParams = $base;
            if (qv('indicator_id') !== '') $backParams['indicator_id'] = (int)qv('indicator_id');
            $urlBack = 'macro_contexto.php?' . http_build_query($backParams);
          ?>
          <a class="btn btn-outline-secondary" href="<?php echo h($urlBack); ?>">Volver a indicadores</a>
        </div>
      </div>
      <form method="get" class="row g-2 align-items-end">
        <div class="col-md-3">
          <label class="form-label">Area</label>
          <select class="form-select" name="area_id" <?php echo $isAreaLocked ? 'disabled' : ''; ?>>
            <?php foreach ($areas as $a): ?>
              <?php $aid = (int)($a['id'] ?? 0); ?>
              <option value="<?php echo $aid; ?>" <?php echo $aid === $areaId ? 'selected' : ''; ?>><?php echo h((string)($a['nombre'] ?? '')); ?></option>
            <?php endforeach; ?>
          </select>
          <?php if ($isAreaLocked): ?><input type="hidden" name="area_id" value="<?php echo (int)$areaId; ?>"><?php endif; ?>
          <?php if ($isAreaLocked): ?><input type="hidden" name="lock_area" value="1"><?php endif; ?>
        </div>
        <div class="col-md-2">
          <label class="form-label">Estado</label>
          <select class="form-select" name="estado">
            <option value="todos" <?php echo $estado === 'todos' ? 'selected' : ''; ?>>Todos</option>
            <option value="error" <?php echo $estado === 'error' ? 'selected' : ''; ?>>Solo errores</option>
            <option value="warning" <?php echo $estado === 'warning' ? 'selected' : ''; ?>>Advertencias</option>
            <option value="ok" <?php echo $estado === 'ok' ? 'selected' : ''; ?>>OK</option>
          </select>
        </div>
        <div class="col-md-5">
          <label class="form-label">Buscar</label>
          <input class="form-control" name="q" value="<?php echo h($q); ?>" placeholder="Indicador, codigo, URL o error">
        </div>
        <div class="col-md-2 d-flex gap-2">
          <button class="btn btn-primary w-100">Aplicar</button>
          <?php $urlReset = 'macro_auditoria_fuentes.php?' . http_build_query($base); ?>
          <a class="btn btn-outline-dark w-100" href="<?php echo h($urlReset); ?>">Limpiar</a>
        </div>
      </form>
    </section>

    <section class="panel">
      <div class="small-note mb-2">Registros: <?php echo (int)count($rows); ?> | Soporte de trazabilidad para auditoria y conceptos tecnicos.</div>
      <div class="table-responsive">
        <table class="table table-sm align-middle">
          <thead>
            <tr>
              <th>Indicador</th>
              <th>Ultima sincronizacion</th>
              <th>Ultima actualizacion dato</th>
              <th>Estado</th>
              <th>URL consultada</th>
              <th>URL configurada</th>
              <th>Periodo / Movimientos</th>
              <th>Detalle / Error</th>
            </tr>
          </thead>
          <tbody>
            <?php if (count($rows) === 0): ?>
              <tr><td colspan="8" class="text-muted">No hay registros para los filtros seleccionados.</td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $r): ?>
              <tr>
                <td>
                  <div><?php echo h($r['nombre']); ?></div>
                  <div class="small text-muted mono"><?php echo h($r['codigo']); ?> | <?php echo h($r['fuente_tipo']); ?></div>
                </td>
                <td><?php echo h($r['sync_at']); ?></td>
                <td><?php echo h($r['data_at']); ?></td>
                <td><?php echo h($r['estado']); ?></td>
                <td>
                  <?php if ($r['url_direct'] !== ''): ?>
                    <a target="_blank" rel="noopener" href="<?php echo h($r['url_direct']); ?>">Abrir</a>
                  <?php else: ?>
                    <span class="text-muted">N/D</span>
                  <?php endif; ?>
                </td>
                <td class="small">
                  <?php if ($r['url_config'] !== ''): ?>
                    <a target="_blank" rel="noopener" href="<?php echo h($r['url_config']); ?>">Abrir</a>
                  <?php else: ?>
                    <span class="text-muted">N/D</span>
                  <?php endif; ?>
                </td>
                <td class="small">
                  <?php $p = $r['periodo'] !== '' ? $r['periodo'] : 'N/D'; ?>
                  <?php echo h($p); ?><br>
                  I:<?php echo (int)$r['inserted']; ?> U:<?php echo (int)$r['updated']; ?> S:<?php echo (int)$r['unchanged']; ?>
                </td>
                <td class="small"><?php echo h($r['detalle'] !== '' ? $r['detalle'] : 'N/D'); ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>
  </div>
</body>
</html>
