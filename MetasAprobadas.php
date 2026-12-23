<?php
// MetasAprobadas.php - Metas mensuales aprobadas por gerencia, con versiones.
//
//   GET  presupuestos/metas-aprobadas            lo cargado en Presupuestos frente a lo aprobado, y todas las versiones
//   POST presupuestos/metas-aprobadas/aprobar    aprueba lo que está cargado (solo sesión de administrador)
//
// Presupuestos guarda la meta de hoy y se puede cambiar en cualquier momento sin dejar rastro. Aprobar toma una copia de los 12
// meses con quién, cuándo y por qué, y nunca se reescribe: si la meta cambia después, se nota y se aprueba otra versión.
// No cambia Presupuestos, Ejecución ni Compensación, que siguen leyendo lo de siempre.
//
// null = no hay meta cargada; 0 = hay una meta en cero. No es lo mismo: en cero también se puede aprobar.

require_once __DIR__ . '/helpers.php';

class MetasAprobadas
{
  const VERSION = 1;
  const TABLA = 'rg_metas_aprobadas';

  /** clave => [nombre, área, tipo de presupuesto, cantidad o valor, qué cuenta]. Área y tipo, como están en la base. */
  const METAS = [
    'captaciones_arriendo' => ['Captaciones nuevas de arriendo', 'Arrendamientos', 'Captaciones', 'cantidad', 'Solo captaciones nuevas. Las recaptaciones no suman.'],
    'captaciones_venta' => ['Captaciones nuevas de venta', 'Ventas', 'Captaciones', 'cantidad', 'Solo captaciones nuevas. Las recaptaciones no suman.'],
    'tareas_arriendo' => ['Tareas asignadas en arriendo', 'Arrendamientos', 'Tareas asignadas en colocacion', 'cantidad', 'Tareas de clientes que buscan en arriendo.'],
    'negocios_arriendo' => ['Negocios de arriendo', 'Arrendamientos', 'Numero de negocios', 'cantidad', 'Inmuebles entregados en arriendo.'],
    'valor_arriendo' => ['Valor de los negocios de arriendo', 'Arrendamientos', 'Numero de negocios', 'valor', 'En pesos.'],
  ];

  // ======================================================================
  //  Reglas (sin base de datos; tests/MetasAprobadasTest.php)
  // ======================================================================

  /** Suma por mes de las filas de Presupuestos de una meta; null en el mes que no tiene ninguna fila. @return array<int,?float> 1..12 */
  public static function cargado(array $filas, string $clave): array
  {
    [, $area, $tipo, $medida] = self::METAS[$clave];
    $n = fn($v) => mb_strtolower(trim((string) $v), 'UTF-8');
    $out = array_fill(1, 12, null);
    foreach ($filas as $f) {
      $mes = (int) $f['month'];
      if ($mes < 1 || $mes > 12 || $n($f['area']) !== $n($area) || $n($f['tipo_presupuesto']) !== $n($tipo)) continue;
      if (($n($f['tipo_valor'] ?? '') ?: 'cantidad') !== $medida) continue;
      $v = $medida === 'valor' ? $f['amount'] : $f['cantidad'];
      $out[$mes] = ($out[$mes] ?? 0) + (is_numeric($v) ? (float) $v : 0);
    }
    return $out;
  }

  /** Estado de un mes: sin_meta, por_aprobar, aprobada o cambio (lo cargado ya no es lo aprobado). */
  public static function estado(?float $cargado, bool $hayVersion, ?float $aprobado): string
  {
    if (!$hayVersion) return $cargado === null ? 'sin_meta' : 'por_aprobar';
    if ($cargado === null && $aprobado === null) return 'sin_meta';
    if ($aprobado === null) return 'por_aprobar';
    return $cargado !== null && abs($cargado - $aprobado) < 0.005 ? 'aprobada' : 'cambio';
  }

  /** Una meta del año: lo cargado, lo aprobado y sus versiones (de la última a la primera). */
  public static function armar(string $clave, array $cargado, array $versiones): array
  {
    [$nombre, , , $medida, $ayuda] = self::METAS[$clave];
    usort($versiones, fn($a, $b) => $b['version'] <=> $a['version']);
    $vigente = $versiones[0] ?? null;
    $meses = [];
    foreach ($cargado as $m => $v) {
      $ap = $vigente['valores'][$m] ?? null;
      $meses[] = ['mes' => $m, 'cargado' => $v, 'aprobado' => $ap, 'estado' => self::estado($v, $vigente !== null, $ap)];
    }
    $suma = function (string $k) use ($meses) { $x = array_filter(array_column($meses, $k), fn($v) => $v !== null); return $x ? array_sum($x) : null; };
    $estados = array_column($meses, 'estado');
    return ['clave' => $clave, 'nombre' => $nombre, 'unidad' => $medida === 'valor' ? 'COP' : 'cantidad', 'ayuda' => $ayuda,
      'estado' => in_array('cambio', $estados, true) ? 'cambio' : (in_array('por_aprobar', $estados, true) ? 'por_aprobar' : (in_array('aprobada', $estados, true) ? 'aprobada' : 'sin_meta')),
      'meses_sin_meta' => count(array_keys($estados, 'sin_meta', true)), 'total_cargado' => $suma('cargado'), 'total_aprobado' => $suma('aprobado'),
      'version' => $vigente['version'] ?? null, 'meses' => $meses, 'versiones' => $versiones];
  }

  /** Si lo que la persona vio en pantalla sigue siendo lo cargado. @param mixed $vistos 12 valores, null donde no hay meta */
  public static function coincide(array $cargado, $vistos): bool
  {
    if (!is_array($vistos) || count($vistos) !== 12) return false;
    $vistos = array_values($vistos);
    foreach (array_values($cargado) as $i => $v) {
      $x = $vistos[$i];
      if (($v === null) !== ($x === null)) return false;
      if ($v !== null && (!is_numeric($x) || abs((float) $x - $v) >= 0.005)) return false;
    }
    return true;
  }

  // ======================================================================
  //  Rutas
  // ======================================================================

  /** GET presupuestos/metas-aprobadas */
  public static function listar(): void
  {
    $year = self::anio(param('year', date('Y')));
    $db = db();
    $filas = self::presupuestos($db, $year);
    $versiones = self::versiones($db, $year);
    $metas = [];
    foreach (array_keys(self::METAS) as $k) $metas[] = self::armar($k, self::cargado($filas, $k), $versiones[$k] ?? []);
    json(['success' => true, 'version' => self::VERSION, 'generado' => date('c'), 'year' => $year, 'puede_aprobar' => self::administrador() !== null, 'metas' => $metas,
      'meta' => [
        'cargado' => 'La suma de lo que hoy está en Presupuestos para esa meta y ese mes. null = no hay ninguna fila; 0 = hay una meta en cero.',
        'aprobado' => 'La copia que aprobó gerencia en su última versión. No cambia aunque cambie Presupuestos.',
        'estado' => 'sin_meta: no hay nada cargado. por_aprobar: hay meta y nadie la ha aprobado. aprobada: lo cargado es lo aprobado. cambio: Presupuestos cambió después de aprobar.',
        'uso' => 'Compensación, Ejecución y el tablero siguen leyendo Presupuestos. Esta ruta dice cuáles de esas metas están aprobadas.',
      ]]);
  }

  /** POST presupuestos/metas-aprobadas/aprobar { year, clave, valores[12], justificacion, fuente } */
  public static function aprobar(): void
  {
    $quien = self::administrador();
    if ($quien === null) json(['success' => false, 'message' => 'Solo un administrador puede aprobar metas. Entre desde el panel (Reportes gerenciales).'], 403);
    $b = json_body() ?: $_POST;
    $year = self::anio($b['year'] ?? 0);
    $clave = (string) ($b['clave'] ?? '');
    if (!isset(self::METAS[$clave])) json(['success' => false, 'message' => 'Elija una meta de la lista.'], 400);
    $texto = fn(string $k, int $max) => mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($b[$k] ?? '')))), 0, $max);
    $justificacion = $texto('justificacion', 500);
    if (mb_strlen($justificacion) < 5) json(['success' => false, 'message' => 'Escriba por qué se aprueba.'], 400);
    $db = db();
    $cargado = self::cargado(self::presupuestos($db, $year), $clave);
    if (!array_filter($cargado, fn($v) => $v !== null)) json(['success' => false, 'message' => 'No hay nada cargado en Presupuestos para esta meta. Cárguela primero.'], 409);
    if (!self::coincide($cargado, $b['valores'] ?? null)) json(['success' => false, 'message' => 'La meta cambió mientras la revisaba. Actualice la página y vuelva a mirarla.'], 409);
    self::asegurarTabla($db);
    $previas = self::versiones($db, $year)[$clave] ?? [];
    $ultima = $previas ? max(array_column($previas, 'version')) : 0;
    $vigente = null;
    foreach ($previas as $v) if ($v['version'] === $ultima) $vigente = $v['valores'];
    if ($vigente !== null && self::coincide($cargado, $vigente)) json(['success' => false, 'message' => 'Esa meta ya está aprobada tal como está cargada.'], 409);
    $t = self::tabla();
    $version = $ultima + 1;
    $valores = json_encode($cargado);
    $fuente = $texto('fuente', 250);
    $id = $quien['id_empleado'];
    $nombre = $quien['nombre'];
    $st = $db->prepare("INSERT INTO {$t} (anio, clave, version, valores, justificacion, fuente, aprobada_por, aprobada_por_nombre, aprobada_en) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $cuando = (new DateTimeImmutable('now', new DateTimeZone('America/Bogota')))->format('Y-m-d H:i:s');
    $st->bind_param('isissssss', $year, $clave, $version, $valores, $justificacion, $fuente, $id, $nombre, $cuando);
    // La llave única evita dos versiones iguales si dos personas aprueban a la vez.
    $ok = $st->execute();
    $st->close();
    if (!$ok) json(['success' => false, 'message' => 'Otra persona acaba de aprobar esta meta. Actualice la página.'], 409);
    json(['success' => true, 'version' => $version, 'message' => self::METAS[$clave][0] . " {$year}: aprobada la versión {$version}."]);
  }

  // ======================================================================
  //  Base de datos
  // ======================================================================

  private static function anio($v): int
  {
    $y = (int) $v;
    if ($y < 2024 || $y > 2100) json(['success' => false, 'message' => 'Año no válido.'], 400);
    return $y;
  }

  /** Quien tiene sesión de administrador, o null. @return array{id_empleado:string,nombre:string}|null */
  private static function administrador(): ?array
  {
    if (!class_exists('AccesoReportes')) return null;
    $p = AccesoReportes::perfilDelPedido();
    return $p && !empty($p['permisos']['admin']) ? $p['perfil'] : null;
  }

  private static function tabla(): string
  {
    return DB_PREFIX . self::TABLA;
  }

  private static function asegurarTabla(mysqli $db): void
  {
    $db->query('CREATE TABLE IF NOT EXISTS `' . self::tabla() . "` (
      `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, `anio` SMALLINT NOT NULL, `clave` VARCHAR(40) NOT NULL, `version` INT NOT NULL, `valores` TEXT NOT NULL,
      `justificacion` VARCHAR(500) NOT NULL, `fuente` VARCHAR(250) NOT NULL DEFAULT '', `aprobada_por` VARCHAR(40) NOT NULL, `aprobada_por_nombre` VARCHAR(180) NOT NULL DEFAULT '', `aprobada_en` DATETIME NOT NULL,
      UNIQUE KEY `version_unica` (`anio`, `clave`, `version`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci");
  }

  private static function presupuestos(mysqli $db, int $year): array
  {
    $r = $db->query('SELECT `month`, area, tipo_presupuesto, tipo_valor, cantidad, amount FROM ' . DB_PREFIX . "jet_cct_presupuestos WHERE TRIM(`year`) = '{$year}'");
    if (!$r) json(['success' => false, 'message' => 'No se pudieron leer los presupuestos.', 'detail' => $db->error], 500);
    return fetch_all_assoc($r);
  }

  /** @return array<string,list<array>> clave => versiones */
  private static function versiones(mysqli $db, int $year): array
  {
    $t = self::tabla();
    $hay = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($t) . "'");
    if (!$hay || $hay->num_rows === 0) return [];
    $out = [];
    foreach (fetch_all_assoc($db->query("SELECT * FROM `{$t}` WHERE anio = {$year} ORDER BY version DESC")) as $r) {
      $valores = array_fill(1, 12, null);
      foreach (json_decode((string) $r['valores'], true) ?: [] as $m => $v) if (array_key_exists((int) $m, $valores)) $valores[(int) $m] = $v !== null ? (float) $v : null;
      $out[$r['clave']][] = ['version' => (int) $r['version'], 'valores' => $valores, 'justificacion' => $r['justificacion'], 'fuente' => $r['fuente'] ?: null,
        'aprobada_por' => $r['aprobada_por_nombre'] ?: $r['aprobada_por'], 'aprobada_en' => str_replace(' ', 'T', $r['aprobada_en']) . '-05:00'];
    }
    return $out;
  }
}
