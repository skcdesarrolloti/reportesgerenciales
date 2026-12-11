<?php
// Este archivo es cargado por index.php vÃƒÂ­a require_once
// No necesita headers ni requires propios - index.php ya los maneja
if (!function_exists('json')) {
  require_once __DIR__ . '/config.php';
  require_once __DIR__ . '/helpers.php';
}

require_once __DIR__ . '/ColombiaBusinessCalendar.php';

class HistorialAPI
{
  private $db;
  private $tabla = '';
  private $empleados_filtrados = [];

  public function __construct()
  {
    $this->db = db();
    $this->tabla = DB_PREFIX . 'jet_cct_historial_snapshot';
    $this->cargarEmpleadosFiltrados();
  }

  /**
   * Cargar empleados filtrados por roles si se especifica compensacion=1
   */
  private function cargarEmpleadosFiltrados()
  {
    $compensacion = isset($_GET['compensacion']) ? $_GET['compensacion'] : null;

    if ($compensacion === '1') {
      // Filtrar por roles de compensacion
      $rolesCompensacion = ["'Servicio al cliente'", "'Comercial'", "'Gerencia'"];
      $rolesList = implode(',', $rolesCompensacion);
      $sql = "SELECT id_empleado FROM " . DB_PREFIX . "jet_cct_funcionarios WHERE rol IN ({$rolesList})";
      $res = $this->db->query($sql);
      $this->empleados_filtrados = [];
      if ($res) {
        while ($row = $res->fetch_assoc()) {
          $this->empleados_filtrados[] = $row['id_empleado'];
        }
      }
    }
  }

  private function normalizarTexto($valor)
  {
    $texto = trim((string)$valor);
    if ($texto === '') {
      return '';
    }
    $lower = function_exists('mb_strtolower') ? mb_strtolower($texto, 'UTF-8') : strtolower($texto);
    $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT', $lower);
    $normalizado = $ascii !== false ? $ascii : $lower;
    $normalizado = preg_replace('/[^a-z0-9]+/u', ' ', $normalizado);
    $normalizado = preg_replace('/\s+/u', ' ', trim((string)$normalizado));
    return $normalizado;
  }

  private function canonizarTemaTicket($valor)
  {
    $texto = trim((string)$valor);
    if ($texto === '') {
      return '';
    }
    $norm = $this->normalizarTexto($texto);
    $map = [
      // Administrativo
      'procesos juridicos' => 'Procesos juridicos',
      'proceso juridico' => 'Procesos juridicos',
      'proceso juridicos' => 'Procesos juridicos',
      'procesos juridico' => 'Procesos juridicos',
      'solicitud contractual' => 'Solicitud contractual',
      'solicitudes contractuales' => 'Solicitud contractual',
      'solicitud de servicios publicos' => 'Solicitud de servicios publicos',
      'solicitud de servicio publico' => 'Solicitud de servicios publicos',
      'solicitud servicios publicos' => 'Solicitud de servicios publicos',
      'solicitud servicio publico' => 'Solicitud de servicios publicos',
      'retencion de contrato' => 'Retencion de contrato',
      'retencion contractual' => 'Retencion de contrato',
      'retencion contrato' => 'Retencion de contrato',

      // Mantenimiento
      'reparaciones necesarias' => 'Reparaciones necesarias',
      'reparacion necesaria' => 'Reparaciones necesarias',
      'reparaciones locativas' => 'Reparaciones locativas',
      'reparacion locativa' => 'Reparaciones locativas',
      'mejoras utiles' => 'Mejoras utiles',
      'mejora util' => 'Mejoras utiles',
      'reparaciones voluntarias' => 'Reparaciones voluntarias',
      'reparacion voluntaria' => 'Reparaciones voluntarias',
      'reparaciones antes de la entrega' => 'Reparaciones antes de la entrega',
      'reparacion antes de la entrega' => 'Reparaciones antes de la entrega',
      'reparaciones antes entrega' => 'Reparaciones antes de la entrega',
      'reparacion antes entrega' => 'Reparaciones antes de la entrega',

      // Entrega
      'entrega de inmuebles' => 'Entrega de inmuebles',
      'entrega de inmueble' => 'Entrega de inmuebles',
      'entrega inmueble' => 'Entrega de inmuebles',
      'entrega inmuebles' => 'Entrega de inmuebles',
      'entregas de inmuebles' => 'Entrega de inmuebles',

      // Recibo
      'recibo de inmuebles' => 'Recibo de inmuebles',
      'recibo de inmueble' => 'Recibo de inmuebles',
      'recibo inmueble' => 'Recibo de inmuebles',
      'recibo inmuebles' => 'Recibo de inmuebles',
      'recibos de inmuebles' => 'Recibo de inmuebles',

      // Preventivos
      'revision preventiva' => 'Revision preventiva',
      'revisiones preventivas' => 'Revision preventiva',
      'revisiones preventiva' => 'Revision preventiva',
      'revision preventivo' => 'Revision preventiva',
      'revisiones preventivo' => 'Revision preventiva',
      'revision preventiva de inmuebles' => 'Revision preventiva',
      'revision preventiva de inmueble' => 'Revision preventiva',
      'revisiones preventivas de inmuebles' => 'Revision preventiva',
      'revisiones preventivas de inmueble' => 'Revision preventiva',
    ];
    if (isset($map[$norm])) {
      return $map[$norm];
    }
    return $texto;
  }

  private function matchTexto($valor, $filtro)
  {
    if ($filtro === null || $filtro === '') {
      return true;
    }
    return $this->normalizarTexto($valor) === $this->normalizarTexto($filtro);
  }

  private function matchTextoTema($valor, $filtro)
  {
    $valorCanon = $this->canonizarTemaTicket($valor);
    $filtroCanon = $this->canonizarTemaTicket($filtro);
    if ($this->matchTexto($valorCanon, $filtroCanon)) {
      return true;
    }

    if ($this->matchTexto($valor, $filtro)) {
      return true;
    }
    // Evita match parcial (ej. "captacion" dentro de "precaptacion"),
    // porque infla/incorre los conteos de cumplimiento por tema.
    return false;
  }

  private function filtrarAvisosSnapshot($avisos, $tipo_inmueble, $categoria)
  {
    if (!is_array($avisos)) {
      return null;
    }

    $tipo = $tipo_inmueble ?: '';
    $cat = $categoria ?: '';

    if ($tipo !== '' && $cat !== '' && !empty($avisos['por_tipo_categoria'])) {
      foreach ($avisos['por_tipo_categoria'] as $item) {
        if (
          $this->matchTexto($item['tipo_inmueble'] ?? '', $tipo)
          && $this->matchTexto($item['categoria'] ?? '', $cat)
        ) {
          return $item;
        }
      }
      return null;
    }

    if ($tipo !== '' && !empty($avisos['por_tipo'])) {
      foreach ($avisos['por_tipo'] as $item) {
        if ($this->matchTexto($item['tipo_inmueble'] ?? '', $tipo)) {
          return $item;
        }
      }
      return null;
    }

    if ($cat !== '' && !empty($avisos['por_categoria'])) {
      foreach ($avisos['por_categoria'] as $item) {
        if ($this->matchTexto($item['categoria'] ?? '', $cat)) {
          return $item;
        }
      }
      return null;
    }

    return $avisos;
  }

  private function filtrarActualizacionesSnapshot($actualizaciones, $tipo_inmueble, $categoria)
  {
    if (!is_array($actualizaciones)) {
      return null;
    }

    $tipo = $tipo_inmueble ?: '';
    $cat = $categoria ?: '';

    if ($tipo !== '' && $cat !== '' && !empty($actualizaciones['por_tipo_categoria'])) {
      foreach ($actualizaciones['por_tipo_categoria'] as $item) {
        if (
          $this->matchTexto($item['tipo_inmueble'] ?? '', $tipo)
          && $this->matchTexto($item['categoria'] ?? '', $cat)
        ) {
          return $item;
        }
      }
      return null;
    }

    if ($tipo !== '' && !empty($actualizaciones['por_tipo'])) {
      foreach ($actualizaciones['por_tipo'] as $item) {
        if ($this->matchTexto($item['tipo_inmueble'] ?? '', $tipo)) {
          return $item;
        }
      }
      return null;
    }

    if ($cat !== '' && !empty($actualizaciones['por_categoria'])) {
      foreach ($actualizaciones['por_categoria'] as $item) {
        if ($this->matchTexto($item['categoria'] ?? '', $cat)) {
          return $item;
        }
      }
      return null;
    }

    return $actualizaciones;
  }

  private function buscarBucket($lista, $filtro)
  {
    if (!is_array($lista)) {
      return null;
    }
    foreach ($lista as $item) {
      if ($this->matchTexto($item['categoria'] ?? '', $filtro)) {
        return $item;
      }
    }
    return null;
  }

  private function extraerListaFiltro($valor)
  {
    if ($valor === null) {
      return [];
    }

    $items = [];
    if (is_array($valor)) {
      $items = $valor;
    } else {
      $texto = trim((string)$valor);
      if ($texto === '') {
        return [];
      }
      $items = strpos($texto, ',') !== false
        ? preg_split('/\s*,\s*/', $texto)
        : [$texto];
    }

    $out = [];
    $seen = [];
    foreach ($items as $item) {
      $txt = trim((string)$item);
      if ($txt === '') {
        continue;
      }
      $key = $this->normalizarTexto($txt);
      if ($key === '' || isset($seen[$key])) {
        continue;
      }
      $seen[$key] = true;
      $out[] = $txt;
    }

    return $out;
  }

  private function combinarBucketsPorCategorias($lista, $categorias)
  {
    if (!is_array($lista) || !is_array($categorias) || empty($categorias)) {
      return null;
    }

    $total = 0;
    $cumple = 0;
    $incumple = 0;
    $categoriasEncontradas = [];
    $seen = [];
    $bucketsTomados = [];

    foreach ($categorias as $categoria) {
      foreach ($lista as $bucket) {
        if (!$this->matchTextoTema($bucket['categoria'] ?? '', $categoria)) {
          continue;
        }

        $bucketCategoriaRaw = trim((string)($bucket['categoria'] ?? $categoria));
        $bucketKeyRaw = $this->normalizarTexto($bucketCategoriaRaw);
        if ($bucketKeyRaw !== '' && isset($bucketsTomados[$bucketKeyRaw])) {
          continue;
        }
        if ($bucketKeyRaw !== '') {
          $bucketsTomados[$bucketKeyRaw] = true;
        }

        $total += (int)($bucket['total'] ?? 0);
        $cumple += (int)($bucket['cumple'] ?? 0);
        $incumple += (int)($bucket['incumple'] ?? 0);

        $nombreCategoria = $this->canonizarTemaTicket($bucketCategoriaRaw);
        if ($nombreCategoria !== '') {
          $key = $this->normalizarTexto($nombreCategoria);
          if ($key !== '' && !isset($seen[$key])) {
            $seen[$key] = true;
            $categoriasEncontradas[] = $nombreCategoria;
          }
        }
      }
    }

    if (empty($categoriasEncontradas)) {
      return null;
    }

    $porcentajeCumple = $total > 0 ? round(($cumple / $total) * 100, 1) : 0;
    $porcentajeIncumple = $total > 0 ? round(($incumple / $total) * 100, 1) : 0;

    return [
      'categoria' => implode(' / ', $categoriasEncontradas),
      'total' => $total,
      'cumple' => $cumple,
      'incumple' => $incumple,
      'porcentaje_cumple' => $porcentajeCumple,
      'porcentaje_incumple' => $porcentajeIncumple,
    ];
  }

  private function sanitizarFecha($fecha)
  {
    $valor = trim((string)$fecha);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor) && SkcColombiaBusinessCalendar::parse($valor)) {
      return $valor;
    }
    return null;
  }

  private function resolverFechaSnapshotReferencia($fecha_ref, $id_empleado = null, $fallback_forward = false, $solo_dias_habiles = false)
  {
    if (!$fecha_ref) {
      return null;
    }

    $filtrosComunes = '';
    if ($id_empleado) {
      $filtrosComunes .= " AND id_empleado = " . (int)$id_empleado;
    } elseif (!empty($this->empleados_filtrados)) {
      $ids = array_map('intval', $this->empleados_filtrados);
      if (!empty($ids)) {
        $filtrosComunes .= " AND id_empleado IN (" . implode(',', $ids) . ")";
      }
    }

    // Solo Tickets: buscar un snapshot real en fecha habil, sin alterar otros cortes.
    if ($solo_dias_habiles) {
      $queries = [
        "SELECT DISTINCT fecha_snapshot as fecha FROM {$this->tabla}
         WHERE fecha_snapshot <= '{$fecha_ref}'{$filtrosComunes} ORDER BY fecha_snapshot DESC",
      ];
      if ($fallback_forward) {
        $queries[] = "SELECT DISTINCT fecha_snapshot as fecha FROM {$this->tabla}
          WHERE fecha_snapshot >= '{$fecha_ref}'{$filtrosComunes} ORDER BY fecha_snapshot ASC";
      }
      foreach ($queries as $query) {
        $result = $this->db->query($query);
        if (!$result) continue;
        while ($row = $result->fetch_assoc()) {
          if (SkcColombiaBusinessCalendar::isBusinessDay($row['fecha'] ?? null)) {
            return $row['fecha'];
          }
        }
      }
      return null;
    }

    $sqlPrev = "SELECT MAX(fecha_snapshot) as fecha FROM {$this->tabla}
                WHERE fecha_snapshot <= '{$fecha_ref}'{$filtrosComunes}";
    $resPrev = $this->db->query($sqlPrev);
    $fecha = ($resPrev && $resPrev->num_rows > 0)
      ? ($resPrev->fetch_assoc()['fecha'] ?? null)
      : null;

    if (!$fecha && $fallback_forward) {
      $sqlNext = "SELECT MIN(fecha_snapshot) as fecha FROM {$this->tabla}
                  WHERE fecha_snapshot >= '{$fecha_ref}'{$filtrosComunes}";
      $resNext = $this->db->query($sqlNext);
      $fecha = ($resNext && $resNext->num_rows > 0)
        ? ($resNext->fetch_assoc()['fecha'] ?? null)
        : null;
    }

    return $fecha ?: null;
  }

  private function contarSeguimientosMesEmpleado($id_empleado, $fecha_corte)
  {
    $id = trim((string)$id_empleado);
    $fechaRef = $this->sanitizarFecha($fecha_corte);
    if ($id === '' || !$fechaRef) {
      return 0;
    }

    static $cache = [];
    static $tablaDisponible = null;

    $cacheKey = $id . '|' . $fechaRef;
    if (isset($cache[$cacheKey])) {
      return $cache[$cacheKey];
    }

    $tablaSeguimiento = DB_PREFIX . 'jet_cct_seguimiento_ticket';
    if ($tablaDisponible === null) {
      $tablaEsc = $this->db->real_escape_string($tablaSeguimiento);
      $resTabla = $this->db->query("SHOW TABLES LIKE '{$tablaEsc}'");
      $tablaDisponible = $resTabla && $resTabla->num_rows > 0;
    }
    if (!$tablaDisponible) {
      $cache[$cacheKey] = 0;
      return 0;
    }

    $inicioMes = date('Y-m-01', strtotime($fechaRef));
    $inicioMesEsc = $this->db->real_escape_string($inicioMes . ' 00:00:00');
    $fechaRefEsc = $this->db->real_escape_string($fechaRef . ' 23:59:59');
    $idEsc = $this->db->real_escape_string($id);

    $dateExpr = "CASE
      WHEN s.fecha REGEXP '^[0-9]+$' AND CAST(s.fecha AS UNSIGNED) > 0
        THEN FROM_UNIXTIME(CAST(s.fecha AS UNSIGNED))
      ELSE NULLIF(s.fecha, '0000-00-00 00:00:00')
    END";

    $sql = "SELECT COUNT(*) AS total
            FROM {$tablaSeguimiento} s
            WHERE s.id_empleado COLLATE utf8mb4_unicode_520_ci = '{$idEsc}' COLLATE utf8mb4_unicode_520_ci
              AND ({$dateExpr}) IS NOT NULL
              AND ({$dateExpr}) >= '{$inicioMesEsc}'
              AND ({$dateExpr}) <= '{$fechaRefEsc}'";

    $res = $this->db->query($sql);
    if (!$res) {
      $cache[$cacheKey] = 0;
      return 0;
    }

    $row = $res->fetch_assoc();
    $total = (int)($row['total'] ?? 0);
    $cache[$cacheKey] = $total;
    return $total;
  }

  private function addInmuebleFilters($sql, $id_empleado, $tipo_inmueble, $categoria)
  {
    $sql .= " AND i.id_funcionario = " . (int)$id_empleado;
    if ($tipo_inmueble) {
      $sql .= " AND i.tipo_inmueble LIKE '%{$tipo_inmueble}%'";
    }
    if ($categoria) {
      $sql .= " AND i.tipo_negocio LIKE '%{$categoria}%'";
    }
    return $sql;
  }

  private function colExists($table, $column)
  {
    static $cache = [];
    $key = $table . '|' . $column;
    if (isset($cache[$key])) {
      return $cache[$key];
    }

    $tableEsc = $this->db->real_escape_string($table);
    $colEsc = $this->db->real_escape_string($column);
    $res = $this->db->query("SHOW COLUMNS FROM `{$tableEsc}` LIKE '{$colEsc}'");
    $ok = $res && $res->num_rows > 0;
    $cache[$key] = $ok;
    return $ok;
  }

  private function getConfInt($funcion, $default)
  {
    $tabla = DB_PREFIX . 'jet_cct_confi_sistema';
    $tablaEsc = $this->db->real_escape_string($tabla);
    $check = $this->db->query("SHOW TABLES LIKE '{$tablaEsc}'");
    if (!$check || $check->num_rows === 0) {
      return (int)$default;
    }

    $funcEsc = $this->db->real_escape_string($funcion);
    $res = $this->db->query("SELECT valor FROM {$tabla} WHERE funcion = '{$funcEsc}' LIMIT 1");
    if (!$res || $res->num_rows === 0) {
      return (int)$default;
    }

    $row = $res->fetch_assoc();
    if (!$row || !isset($row['valor']) || !is_numeric($row['valor'])) {
      return (int)$default;
    }

    return (int)$row['valor'];
  }

  private function parseFechaAviso($valor)
  {
    if ($valor === null || $valor === '') {
      return 0;
    }
    if (is_numeric($valor)) {
      return (int)$valor;
    }
    $ts = strtotime((string)$valor);
    return $ts === false ? 0 : (int)$ts;
  }

  private function getDiasInstalacionAviso()
  {
    return $this->getConfInt('dias-atraso-aviso-nuevo', 5);
  }

  private function getMaxRetoqueDias($tipo_negocio)
  {
    $tipo = strtolower(trim((string)$tipo_negocio));
    if (strpos($tipo, 'arriendo') !== false && strpos($tipo, 'venta') === false) {
      return $this->getConfInt('dia-retoque-arriendo', 45);
    }
    if (strpos($tipo, 'venta') !== false && strpos($tipo, 'arriendo') === false) {
      return $this->getConfInt('dia-retoque-venta', 60);
    }
    return $this->getConfInt('dia-retoque-arriendo-venta', 70);
  }

  private function esAvisoRetoque($presenta_aviso)
  {
    return $presenta_aviso === null || stripos((string)$presenta_aviso, 'No') === false;
  }

  private function esAvisoNuevo($presenta_aviso)
  {
    return $presenta_aviso === null
      || trim((string)$presenta_aviso) === ''
      || stripos((string)$presenta_aviso, 'No') !== false;
  }

  private function calcEstadoRetoqueAviso(array $row, $hoy)
  {
    $fecha_ts = 0;
    if (!empty($row['fecha_retoque'])) {
      $ts = $this->parseFechaAviso($row['fecha_retoque']);
      if ($ts > 0) {
        $fecha_ts = $ts;
      }
    }
    if ($fecha_ts === 0 && !empty($row['fecha_aviso'])) {
      $ts = $this->parseFechaAviso($row['fecha_aviso']);
      if ($ts > 0) {
        $fecha_ts = $ts;
      }
    }
    if ($fecha_ts === 0) {
      $fecha_ts = $hoy;
    }

    $dias = (int)floor(($hoy - $fecha_ts) / 86400);
    $max = $this->getMaxRetoqueDias($row['tipo_negocio'] ?? '');
    $alerta = $max - 10;

    $estado = 'OK';
    if ($dias >= $max) {
      $estado = 'Vencido';
    } elseif ($dias >= $alerta) {
      $estado = 'Alerta';
    }

    return ['estado' => $estado, 'dias' => $dias, 'max' => $max];
  }

  private function calcEstadoNuevoAviso(array $row, $hoy)
  {
    $captacion_ts = $this->parseFechaAviso($row['fecha_captacion'] ?? null);
    if ($captacion_ts === 0) {
      $captacion_ts = $this->parseFechaAviso($row['cct_created'] ?? null);
    }
    if ($captacion_ts === 0) {
      $captacion_ts = $hoy;
    }

    $max = $this->getDiasInstalacionAviso();
    $dias = (int)floor(($hoy - $captacion_ts) / 86400);
    $estado = ($dias > $max) ? 'Atrasado' : 'A Tiempo';

    return ['estado' => $estado, 'dias' => $dias, 'max' => $max];
  }

  private function calcularAvisosFiltrados($id_empleado, $tipo_inmueble, $categoria)
  {
    $table_inm = DB_PREFIX . 'jet_cct_inmuebles';
    $hoy = time();

    $selFechaCaptacion = $this->colExists($table_inm, 'fecha_captacion')
      ? "i.fecha_captacion"
      : "NULL AS fecha_captacion";
    if ($this->colExists($table_inm, 'cct_created')) {
      $selCreated = "i.cct_created";
    } elseif ($this->colExists($table_inm, 'created')) {
      $selCreated = "i.created AS cct_created";
    } else {
      $selCreated = "NULL AS cct_created";
    }

    $sql = "SELECT i.tipo_negocio, i.presenta_aviso, i.fecha_retoque, i.fecha_aviso,
                   {$selFechaCaptacion}, {$selCreated}
            FROM {$table_inm} i
            WHERE i.estado='Publico'
              AND i.desea_aviso LIKE '%Si%'";
    $sql = $this->addInmuebleFilters($sql, $id_empleado, $tipo_inmueble, $categoria);

    $res = $this->db->query($sql);
    $retoques = ['total' => 0, 'ok' => 0, 'alerta' => 0, 'vencido' => 0];
    $nuevosEstados = ['total' => 0, 'a_tiempo' => 0, 'atrasado' => 0];

    $total_deseados = 0;
    $nuevos_count = 0;

    if ($res && $res->num_rows > 0) {
      while ($row = $res->fetch_assoc()) {
        $total_deseados++;

        $presenta = array_key_exists('presenta_aviso', $row) ? $row['presenta_aviso'] : null;
        if ($this->esAvisoRetoque($presenta)) {
          $calc = $this->calcEstadoRetoqueAviso($row, $hoy);
          $estado = $calc['estado'];

          $retoques['total']++;
          if ($estado === 'OK') {
            $retoques['ok']++;
          } elseif ($estado === 'Alerta') {
            $retoques['alerta']++;
          } elseif ($estado === 'Vencido') {
            $retoques['vencido']++;
          }
        }

        if ($this->esAvisoNuevo($presenta)) {
          $calcNuevo = $this->calcEstadoNuevoAviso($row, $hoy);
          $key = ($calcNuevo['estado'] === 'Atrasado') ? 'atrasado' : 'a_tiempo';
          $nuevos_count++;
          $nuevosEstados['total']++;
          $nuevosEstados[$key]++;
        }
      }
    }

    $total_colocados = $retoques['total'];
    $total_pendientes = $total_deseados - $total_colocados;
    $porcentaje_total = $total_deseados > 0
      ? round(($total_colocados / $total_deseados) * 100, 1)
      : 0;

    return [
      'total_deseados' => $total_deseados,
      'total_colocados' => $total_colocados,
      'total_pendientes' => $total_pendientes,
      'porcentaje_cumple' => $porcentaje_total,
      'retoques' => $retoques,
      'nuevos' => $nuevos_count,
      'nuevos_estados' => $nuevosEstados,
    ];
  }

  private function obtenerLimitesXTipo($tipo_negocio)
  {
    $tipo = strtolower($tipo_negocio);
    $max = 90;
    $min = 80;

    if (strpos($tipo, 'venta') !== false && strpos($tipo, 'arriendo') === false) {
      $max = 120;
      $min = 110;
    } elseif (strpos($tipo, 'venta') !== false && strpos($tipo, 'arriendo') !== false) {
      $max = 110;
      $min = 100;
    }

    return ['max' => $max, 'min' => $min];
  }

  private function calcularEstadoActualizacion($dias, $limites)
  {
    $estado = 'OK';
    if ($dias >= $limites['max']) {
      $estado = 'Vencido';
    } elseif ($dias >= $limites['min']) {
      $estado = 'Alerta';
    }
    return $estado;
  }

  private function calcularActualizacionesFiltradas($id_empleado, $tipo_inmueble, $categoria)
  {
    $table_inm = DB_PREFIX . 'jet_cct_inmuebles';
    $hoy = time();

    $sql = "SELECT i.tipo_negocio, i.fecha_actualizacion, i.fecha_publicacion FROM {$table_inm} i
            WHERE i.estado = 'Publico'";
    $sql = $this->addInmuebleFilters($sql, $id_empleado, $tipo_inmueble, $categoria);

    $res = $this->db->query($sql);
    $total = 0;
    $ok = 0;
    $alerta = 0;
    $vencido = 0;

    if ($res && $res->num_rows > 0) {
      while ($row = $res->fetch_assoc()) {
        $fecha_ref = (!empty($row['fecha_actualizacion'])
          && is_numeric($row['fecha_actualizacion'])
          && (int)$row['fecha_actualizacion'] > 0)
          ? (int)$row['fecha_actualizacion']
          : (int)$row['fecha_publicacion'];

        if (empty($fecha_ref)) {
          continue;
        }

        $dias = floor(($hoy - $fecha_ref) / 86400);
        $limites = $this->obtenerLimitesXTipo($row['tipo_negocio']);
        $estado = $this->calcularEstadoActualizacion($dias, $limites);

        $total++;
        if ($estado === 'OK') {
          $ok++;
        } elseif ($estado === 'Alerta') {
          $alerta++;
        } elseif ($estado === 'Vencido') {
          $vencido++;
        }
      }
    }

    $porcentaje_cumple = $total > 0 ? round(($ok / $total) * 100, 1) : 0;

    return [
      'total' => $total,
      'al_dia' => $ok,
      'alerta' => $alerta,
      'vencido' => $vencido,
      'porcentaje_cumple' => $porcentaje_cumple,
      'por_categoria' => [],
    ];
  }

  /**
   * Obtener historial de avisos (parseando JSON)
   * Params: fecha_inicio, fecha_fin, id_empleado, tipo_inmueble, categoria, compensacion=1
   */
  public function avisos()
  {
    $fecha_inicio = isset($_GET['fecha_inicio']) ? $_GET['fecha_inicio'] : date('Y-m-01');
    $fecha_fin = isset($_GET['fecha_fin']) ? $_GET['fecha_fin'] : date('Y-m-d');
    $id_empleado = isset($_GET['id_empleado']) ? intval($_GET['id_empleado']) : null;
    $fecha_ref = isset($_GET['fecha_ref']) ? $this->sanitizarFecha($_GET['fecha_ref']) : null;
    $fallback_forward = isset($_GET['fallback_forward']) && $_GET['fallback_forward'] === '1';
    $tipo_inmueble = isset($_GET['tipo_inmueble'])
      ? $this->db->real_escape_string(trim($_GET['tipo_inmueble']))
      : null;
    $categoria = isset($_GET['categoria'])
      ? $this->db->real_escape_string(trim($_GET['categoria']))
      : null;

    $fecha_snapshot_ref = null;
    if ($fecha_ref) {
      $fecha_snapshot_ref = $this->resolverFechaSnapshotReferencia(
        $fecha_ref,
        $id_empleado,
        $fallback_forward
      );
      if (!$fecha_snapshot_ref) {
        echo json_encode([
          'success' => true,
          'tipo' => 'avisos',
          'fecha_inicio' => $fecha_inicio,
          'fecha_fin' => $fecha_fin,
          'fecha_ref' => $fecha_ref,
          'fecha_snapshot_ref' => null,
          'total_registros' => 0,
          'data' => [],
        ]);
        return;
      }
      $sql = "SELECT fecha_snapshot, id_empleado, datos_json FROM {$this->tabla}
              WHERE fecha_snapshot = '{$fecha_snapshot_ref}'";
    } else {
      $sql = "SELECT fecha_snapshot, id_empleado, datos_json FROM {$this->tabla}
              WHERE fecha_snapshot BETWEEN '{$fecha_inicio}' AND '{$fecha_fin}'";
    }

    if ($id_empleado) {
      $sql .= " AND id_empleado = $id_empleado";
    }

    $sql .= " ORDER BY fecha_snapshot DESC, id_empleado";

    $res = $this->db->query($sql);
    $data = [];
    $table_inm = DB_PREFIX . 'jet_cct_inmuebles';
    $tomados = [];

    if ($res && $res->num_rows > 0) {
      while ($row = $res->fetch_assoc()) {
        // quedarnos solo con el snapshot mÃƒÂ¡s reciente dentro del rango por empleado
        if (isset($tomados[$row['id_empleado']])) {
          continue;
        }
        if (
          !empty($this->empleados_filtrados)
          && !in_array($row['id_empleado'], $this->empleados_filtrados)
        ) {
          continue;
        }

        $json = json_decode($row['datos_json'], true);
        if (!$json || !isset($json['avisos'])) {
          continue;
        }

        $avisos = ($tipo_inmueble || $categoria)
          ? $this->filtrarAvisosSnapshot($json['avisos'], $tipo_inmueble, $categoria)
          : $json['avisos'];

        if (!$avisos) {
          continue;
        }

        $data[] = [
          'fecha_snapshot' => $row['fecha_snapshot'],
          'id_empleado' => $row['id_empleado'],
          'nombre_empleado' => $json['funcionario']['nombre'] ?? 'N/A',
          'total_deseados' => $avisos['total_deseados'],
          'total_colocados' => $avisos['total_colocados'],
          'total_pendientes' => $avisos['total_pendientes'],
          'porcentaje_cumple' => $avisos['porcentaje_cumple'],
          'retoques' => $avisos['retoques'] ?? null,
          'nuevos' => $avisos['nuevos'] ?? 0,
          'nuevos_estados' => $avisos['nuevos_estados'] ?? null,
        ];

        $tomados[$row['id_empleado']] = true;
      }
    }

    echo json_encode([
      'success' => true,
      'tipo' => 'avisos',
      'fecha_inicio' => $fecha_inicio,
      'fecha_fin' => $fecha_fin,
      'fecha_ref' => $fecha_ref,
      'fecha_snapshot_ref' => $fecha_snapshot_ref,
      'total_registros' => count($data),
      'data' => $data,
    ]);
  }

  /**
   * Obtener historial de actualizaciones (parseando JSON)
   * Params: fecha_inicio, fecha_fin, id_empleado, tipo_inmueble, categoria, compensacion=1
   */
  public function actualizaciones()
  {
    $fecha_inicio = isset($_GET['fecha_inicio']) ? $_GET['fecha_inicio'] : date('Y-m-01');
    $fecha_fin = isset($_GET['fecha_fin']) ? $_GET['fecha_fin'] : date('Y-m-d');
    $id_empleado = isset($_GET['id_empleado']) ? intval($_GET['id_empleado']) : null;
    $fecha_ref = isset($_GET['fecha_ref']) ? $this->sanitizarFecha($_GET['fecha_ref']) : null;
    $fallback_forward = isset($_GET['fallback_forward']) && $_GET['fallback_forward'] === '1';
    $tipo_inmueble = isset($_GET['tipo_inmueble'])
      ? $this->db->real_escape_string(trim($_GET['tipo_inmueble']))
      : null;
    $categoria = isset($_GET['categoria'])
      ? $this->db->real_escape_string(trim($_GET['categoria']))
      : null;

    $fecha_snapshot_ref = null;
    if ($fecha_ref) {
      $fecha_snapshot_ref = $this->resolverFechaSnapshotReferencia(
        $fecha_ref,
        $id_empleado,
        $fallback_forward
      );
      if (!$fecha_snapshot_ref) {
        echo json_encode([
          'success' => true,
          'tipo' => 'actualizaciones',
          'fecha_inicio' => $fecha_inicio,
          'fecha_fin' => $fecha_fin,
          'fecha_ref' => $fecha_ref,
          'fecha_snapshot_ref' => null,
          'total_registros' => 0,
          'data' => [],
        ]);
        return;
      }
      $sql = "SELECT fecha_snapshot, id_empleado, datos_json FROM {$this->tabla}
              WHERE fecha_snapshot = '{$fecha_snapshot_ref}'";
    } else {
      $sql = "SELECT fecha_snapshot, id_empleado, datos_json FROM {$this->tabla}
              WHERE fecha_snapshot BETWEEN '{$fecha_inicio}' AND '{$fecha_fin}'";
    }

    if ($id_empleado) {
      $sql .= " AND id_empleado = $id_empleado";
    }

    $sql .= " ORDER BY fecha_snapshot DESC, id_empleado";

    $res = $this->db->query($sql);
    $data = [];
    $table_inm = DB_PREFIX . 'jet_cct_inmuebles';
    $tomados = [];

    if ($res && $res->num_rows > 0) {
      while ($row = $res->fetch_assoc()) {
        if (isset($tomados[$row['id_empleado']])) {
          continue;
        }
        if (
          !empty($this->empleados_filtrados)
          && !in_array($row['id_empleado'], $this->empleados_filtrados)
        ) {
          continue;
        }

        $json = json_decode($row['datos_json'], true);
        if (!$json || !isset($json['actualizaciones'])) {
          continue;
        }

        $act = ($tipo_inmueble || $categoria)
          ? $this->filtrarActualizacionesSnapshot($json['actualizaciones'], $tipo_inmueble, $categoria)
          : $json['actualizaciones'];

        if (!$act) {
          continue;
        }

        $data[] = [
          'fecha_snapshot' => $row['fecha_snapshot'],
          'id_empleado' => $row['id_empleado'],
          'nombre_empleado' => $json['funcionario']['nombre'] ?? 'N/A',
          'total' => $act['total'],
          'al_dia' => $act['al_dia'],
          'alerta' => $act['alerta'],
          'vencido' => $act['vencido'],
          'porcentaje_cumple' => $act['porcentaje_cumple'],
          'por_categoria' => $act['por_categoria'],
        ];

        $tomados[$row['id_empleado']] = true;
      }
    }

    echo json_encode([
      'success' => true,
      'tipo' => 'actualizaciones',
      'fecha_inicio' => $fecha_inicio,
      'fecha_fin' => $fecha_fin,
      'fecha_ref' => $fecha_ref,
      'fecha_snapshot_ref' => $fecha_snapshot_ref,
      'total_registros' => count($data),
      'data' => $data,
    ]);
  }

  public function live()
  {
    $tipo = isset($_GET['tipo']) ? trim((string)$_GET['tipo']) : 'avisos';
    $id_empleado = isset($_GET['id_empleado']) ? intval($_GET['id_empleado']) : null;
    if (!$id_empleado) {
      echo json_encode([
        'success' => false,
        'message' => 'Parametro id_empleado requerido para historial/live.',
      ]);
      return;
    }

    $tipo_inmueble = isset($_GET['tipo_inmueble'])
      ? $this->db->real_escape_string(trim($_GET['tipo_inmueble']))
      : null;
    $categoria = isset($_GET['categoria'])
      ? $this->db->real_escape_string(trim($_GET['categoria']))
      : null;

    if ($tipo === 'avisos') {
      $avisos = $this->calcularAvisosFiltrados($id_empleado, $tipo_inmueble, $categoria);
      echo json_encode([
        'success' => true,
        'tipo' => 'avisos',
        'live' => true,
        'fecha_ref' => date('Y-m-d'),
        'total_registros' => 1,
        'data' => [[
          'id_empleado' => $id_empleado,
          'total_deseados' => $avisos['total_deseados'] ?? 0,
          'total_colocados' => $avisos['total_colocados'] ?? 0,
          'total_pendientes' => $avisos['total_pendientes'] ?? 0,
          'porcentaje_cumple' => $avisos['porcentaje_cumple'] ?? 0,
          'retoques' => $avisos['retoques'] ?? null,
          'nuevos' => $avisos['nuevos'] ?? 0,
          'nuevos_estados' => $avisos['nuevos_estados'] ?? null,
        ]],
      ]);
      return;
    }

    if ($tipo === 'actualizaciones') {
      $act = $this->calcularActualizacionesFiltradas($id_empleado, $tipo_inmueble, $categoria);
      echo json_encode([
        'success' => true,
        'tipo' => 'actualizaciones',
        'live' => true,
        'fecha_ref' => date('Y-m-d'),
        'total_registros' => 1,
        'data' => [[
          'id_empleado' => $id_empleado,
          'total' => $act['total'] ?? 0,
          'al_dia' => $act['al_dia'] ?? 0,
          'alerta' => $act['alerta'] ?? 0,
          'vencido' => $act['vencido'] ?? 0,
          'porcentaje_cumple' => $act['porcentaje_cumple'] ?? 0,
          'por_categoria' => $act['por_categoria'] ?? [],
        ]],
      ]);
      return;
    }

    echo json_encode([
      'success' => false,
      'message' => 'Tipo invalido para historial/live.',
      'tipo' => $tipo,
    ]);
  }

  /**
   * Obtener historial de tickets (parseando JSON)
   * Params: fecha_inicio, fecha_fin, id_empleado, compensacion=1
   */
  public function tickets()
  {
    $now = new DateTimeImmutable('now', new DateTimeZone(SkcColombiaBusinessCalendar::TIMEZONE));
    $fecha_inicio = isset($_GET['fecha_inicio']) ? $this->sanitizarFecha($_GET['fecha_inicio']) : $now->format('Y-m-01');
    $fecha_fin = isset($_GET['fecha_fin']) ? $this->sanitizarFecha($_GET['fecha_fin']) : $now->format('Y-m-d');
    $id_empleado = isset($_GET['id_empleado']) ? intval($_GET['id_empleado']) : null;
    $fecha_ref = isset($_GET['fecha_ref']) ? $this->sanitizarFecha($_GET['fecha_ref']) : null;
    if (!$fecha_inicio || !$fecha_fin || $fecha_inicio > $fecha_fin || (isset($_GET['fecha_ref']) && !$fecha_ref)) {
      http_response_code(400);
      echo json_encode(['success' => false, 'message' => 'Fechas invalidas; use YYYY-MM-DD y un rango ordenado.']);
      return;
    }
    $fallback_forward = isset($_GET['fallback_forward']) && $_GET['fallback_forward'] === '1';
    $temas = $this->extraerListaFiltro($_GET['temas'] ?? null);
    if (empty($temas)) {
      $temas = $this->extraerListaFiltro($_GET['tema'] ?? null);
    }
    $casosAlDia = ($_GET['casos_al_dia'] ?? '') === '1';
    $departamentos = $this->extraerListaFiltro($_GET['departamentos'] ?? null);
    if (empty($departamentos)) {
      $departamentoSingle = isset($_GET['departamento']) ? trim($_GET['departamento']) : null;
      if ($departamentoSingle !== null && $departamentoSingle !== '') {
        $departamentos = [$departamentoSingle];
      }
    }
    $estado = isset($_GET['estado']) ? trim($_GET['estado']) : null;
    $medio = isset($_GET['medio']) ? trim($_GET['medio']) : null;
    $estado_comercial = isset($_GET['estado_comercial']) ? trim($_GET['estado_comercial']) : null;
    $estado_administrativo = isset($_GET['estado_administrativo']) ? trim($_GET['estado_administrativo']) : null;

    $fecha_snapshot_ref = null;
    if ($fecha_ref) {
      $fecha_snapshot_ref = $this->resolverFechaSnapshotReferencia(
        $fecha_ref,
        $id_empleado,
        $fallback_forward,
        true
      );
      if (!$fecha_snapshot_ref) {
        echo json_encode([
          'success' => true,
          'tipo' => 'tickets',
          'dias_no_habiles_excluidos' => true,
          'fecha_inicio' => $fecha_inicio,
          'fecha_fin' => $fecha_fin,
          'fecha_ref' => $fecha_ref,
          'fecha_snapshot_ref' => null,
          'total_registros' => 0,
          'catalogos' => [
            'tema' => [],
            'estado' => [],
            'medio' => [],
            'departamento' => [],
            'estado_comercial' => [],
            'estado_administrativo' => [],
          ],
          'data' => [],
        ]);
        return;
      }
      $sql = "SELECT fecha_snapshot, id_empleado, datos_json FROM {$this->tabla}
              WHERE fecha_snapshot = '{$fecha_snapshot_ref}'";
    } else {
      $sql = "SELECT fecha_snapshot, id_empleado, datos_json FROM {$this->tabla}
              WHERE fecha_snapshot BETWEEN '{$fecha_inicio}' AND '{$fecha_fin}'";
    }

    if ($id_empleado) {
      $sql .= " AND id_empleado = $id_empleado";
    }

    $sql .= " ORDER BY fecha_snapshot DESC, id_empleado";

    $res = $this->db->query($sql);
    $data = [];
    $tomados = [];
    $catalogos = [
      'tema' => [],
      'estado' => [],
      'medio' => [],
      'departamento' => [],
      'estado_comercial' => [],
      'estado_administrativo' => [],
    ];
    $catalogosMap = [
      'tema' => [],
      'estado' => [],
      'medio' => [],
      'departamento' => [],
      'estado_comercial' => [],
      'estado_administrativo' => [],
    ];

    $addCatalogo = function (&$lista, &$map, $items, $tipoCatalogo = '') {
      if (!is_array($items)) {
        return;
      }
      foreach ($items as $item) {
        $valor = trim((string)($item['categoria'] ?? ''));
        if ($valor === '') {
          continue;
        }
        if ($tipoCatalogo === 'tema') {
          $valor = $this->canonizarTemaTicket($valor);
          if ($valor === '') {
            continue;
          }
        }
        $key = $this->normalizarTexto($valor);
        if ($key === '' || isset($map[$key])) {
          continue;
        }
        $map[$key] = true;
        $lista[] = $valor;
      }
    };

    if ($res && $res->num_rows > 0) {
      while ($row = $res->fetch_assoc()) {
        // Excluir antes de deduplicar: un domingo no debe ocultar el sabado.
        if (!SkcColombiaBusinessCalendar::isBusinessDay($row['fecha_snapshot'] ?? null)) {
          continue;
        }
        if (isset($tomados[$row['id_empleado']])) {
          continue;
        }

        if (
          !empty($this->empleados_filtrados)
          && !in_array($row['id_empleado'], $this->empleados_filtrados)
        ) {
          continue;
        }

        $json = json_decode($row['datos_json'], true);
        if (!$json || !isset($json['tickets'])) {
          continue;
        }

        $tickets = $json['tickets'];

        $addCatalogo($catalogos['tema'], $catalogosMap['tema'], $tickets['por_tema'] ?? [], 'tema');
        $addCatalogo($catalogos['estado'], $catalogosMap['estado'], $tickets['por_estado'] ?? []);
        $addCatalogo($catalogos['medio'], $catalogosMap['medio'], $tickets['por_medio'] ?? []);
        $addCatalogo($catalogos['departamento'], $catalogosMap['departamento'], $tickets['por_departamento'] ?? []);
        $addCatalogo($catalogos['estado_comercial'], $catalogosMap['estado_comercial'], $tickets['por_estado_comercial'] ?? []);
        $addCatalogo($catalogos['estado_administrativo'], $catalogosMap['estado_administrativo'], $tickets['por_estado_administrativo'] ?? []);

        $bucket = $tickets;
        $filtroAplicado = null;
        if (!empty($temas)) {
          // Snapshots anteriores no tienen el conteo por categoria.
          $porTema = $casosAlDia && isset($tickets['por_tema_casos'])
            ? $tickets['por_tema_casos']
            : ($tickets['por_tema'] ?? []);
          $bucket = $this->combinarBucketsPorCategorias($porTema, $temas);
          $filtroAplicado = implode(', ', $temas);
        } elseif ($estado) {
          $bucket = $this->buscarBucket($tickets['por_estado'] ?? [], $estado);
          $filtroAplicado = $estado;
        } elseif ($medio) {
          $bucket = $this->buscarBucket($tickets['por_medio'] ?? [], $medio);
          $filtroAplicado = $medio;
        } elseif (!empty($departamentos)) {
          $bucket = $this->combinarBucketsPorCategorias(
            $tickets['por_departamento'] ?? [],
            $departamentos
          );
          $filtroAplicado = implode(', ', $departamentos);
        } elseif ($estado_comercial) {
          $bucket = $this->buscarBucket($tickets['por_estado_comercial'] ?? [], $estado_comercial);
          $filtroAplicado = $estado_comercial;
        } elseif ($estado_administrativo) {
          $bucket = $this->buscarBucket($tickets['por_estado_administrativo'] ?? [], $estado_administrativo);
          $filtroAplicado = $estado_administrativo;
        }

        if (!$bucket) {
          if (!empty($temas)) {
            $bucket = [
              'categoria' => implode(' / ', $temas),
              'total' => 0,
              'cumple' => 0,
              'incumple' => 0,
              'porcentaje_cumple' => 0,
              'porcentaje_incumple' => 0,
            ];
          } else {
            continue;
          }
        }

        $fechaSeguimientoRef = $fecha_ref ?: ($row['fecha_snapshot'] ?? null);
        $seguimientosRealizados = $this->contarSeguimientosMesEmpleado(
          $row['id_empleado'],
          $fechaSeguimientoRef
        );

        $data[] = [
          'fecha_snapshot' => $row['fecha_snapshot'],
          'id_empleado' => $row['id_empleado'],
          'nombre_empleado' => $json['funcionario']['nombre'] ?? 'N/A',
          'total' => $bucket['total'] ?? 0,
          'cumple' => $bucket['cumple'] ?? 0,
          'incumple' => $bucket['incumple'] ?? 0,
          'porcentaje_cumple' => $bucket['porcentaje_cumple'] ?? 0,
          'porcentaje_incumple' => $bucket['porcentaje_incumple'] ?? 0,
          'seguimientos_realizados' => $seguimientosRealizados,
          'total_seguimientos' => $seguimientosRealizados,
          'categoria_filtro' => $bucket['categoria'] ?? $filtroAplicado,
          'temas_casos' => $casosAlDia ? ($tickets['por_tema_casos'] ?? []) : [],
          'serie_mensual' => $tickets['serie_mensual'] ?? [],
          'serie_anual' => $tickets['serie_anual'] ?? [],
          // Los agregados antiguos no se pueden reconstruir con el estado actual del ticket.
          'sla_calendar' => $tickets['sla_calendar'] ?? ['version' => 'legacy_calendar_days'],
        ];

        $tomados[$row['id_empleado']] = true;
      }
    }

    echo json_encode([
      'success' => true,
      'tipo' => 'tickets',
      'dias_no_habiles_excluidos' => true,
      'fecha_inicio' => $fecha_inicio,
      'fecha_fin' => $fecha_fin,
      'fecha_ref' => $fecha_ref,
      'fecha_snapshot_ref' => $fecha_snapshot_ref,
      'total_registros' => count($data),
      'catalogos' => $catalogos,
      'data' => $data,
    ]);
  }

  /**
   * Retorna pendientes de revision (preventiva anual + servicios trimestrales)
   * capturados en el snapshot del empleado objetivo (id=9).
   * Logica identica a los plugins WordPress sucasa-preventiva-pendientes
   * y revisiones-servicios-publicos-pendientes.
   */
  public function pendientesRevisiones()
  {
    $fecha_inicio = isset($_GET['fecha_inicio']) ? $this->sanitizarFecha($_GET['fecha_inicio']) : date('Y-m-01');
    $fecha_fin    = isset($_GET['fecha_fin'])    ? $this->sanitizarFecha($_GET['fecha_fin'])    : date('Y-m-d');
    $id_empleado  = isset($_GET['id_empleado'])  ? intval($_GET['id_empleado'])                 : 9;
    $fecha_ref    = isset($_GET['fecha_ref'])    ? $this->sanitizarFecha($_GET['fecha_ref'])    : null;
    $fallback_forward = isset($_GET['fallback_forward']) && $_GET['fallback_forward'] === '1';

    $fecha_snapshot_ref = null;
    if ($fecha_ref) {
      $fecha_snapshot_ref = $this->resolverFechaSnapshotReferencia(
        $fecha_ref,
        $id_empleado,
        $fallback_forward
      );
      if (!$fecha_snapshot_ref) {
        echo json_encode([
          'success'            => true,
          'tipo'               => 'pendientes_revisiones',
          'fecha_inicio'       => $fecha_inicio,
          'fecha_fin'          => $fecha_fin,
          'fecha_ref'          => $fecha_ref,
          'fecha_snapshot_ref' => null,
          'total_registros'    => 0,
          'data'               => [],
        ]);
        return;
      }
      $sql = "SELECT fecha_snapshot, id_empleado, datos_json FROM {$this->tabla}
              WHERE fecha_snapshot = '{$fecha_snapshot_ref}'
                AND id_empleado = " . (int)$id_empleado;
    } else {
      $sql = "SELECT fecha_snapshot, id_empleado, datos_json FROM {$this->tabla}
              WHERE fecha_snapshot BETWEEN '{$fecha_inicio}' AND '{$fecha_fin}'
                AND id_empleado = " . (int)$id_empleado;
    }

    $sql .= " ORDER BY fecha_snapshot DESC";

    $res  = $this->db->query($sql);
    $data = [];

    if ($res && $res->num_rows > 0) {
      while ($row = $res->fetch_assoc()) {
        $json = json_decode($row['datos_json'], true);
        if (!$json || !isset($json['pendientes_revisiones']) || !is_array($json['pendientes_revisiones'])) {
          continue;
        }

        $pr = $json['pendientes_revisiones'];

        $pendPrev  = (int)($pr['pendientes_preventiva'] ?? 0);
        $pendServ  = (int)($pr['pendientes_servicios']  ?? 0);

        $data[] = [
          'fecha_snapshot'        => $row['fecha_snapshot'],
          'id_empleado'           => (int)$row['id_empleado'],
          'nombre_empleado'       => $json['funcionario']['nombre'] ?? 'N/A',
          'aplica'                => (bool)($pr['aplica'] ?? false),
          'fecha_corte'           => $pr['fecha_corte'] ?? ($pr['fecha_captura'] ?? $row['fecha_snapshot']),
          'origen'                => $pr['origen'] ?? 'desconocido',
          'pendientes_preventiva' => $pendPrev,
          'pendientes_servicios'  => $pendServ,
          'total_pendientes'      => $pendPrev + $pendServ,
          'por_mes_preventiva'    => isset($pr['por_mes_preventiva']) && is_array($pr['por_mes_preventiva'])
            ? array_values($pr['por_mes_preventiva'])
            : [],
          'por_mes_servicios'     => isset($pr['por_mes_servicios']) && is_array($pr['por_mes_servicios'])
            ? array_values($pr['por_mes_servicios'])
            : [],
        ];
      }
    }

    echo json_encode([
      'success'            => true,
      'tipo'               => 'pendientes_revisiones',
      'fecha_inicio'       => $fecha_inicio,
      'fecha_fin'          => $fecha_fin,
      'fecha_ref'          => $fecha_ref,
      'fecha_snapshot_ref' => $fecha_snapshot_ref,
      'total_registros'    => count($data),
      'data'               => $data,
    ]);
  }
}

// Auto-ejecuciÃƒÂ³n removida - ahora se llama desde index.php router
