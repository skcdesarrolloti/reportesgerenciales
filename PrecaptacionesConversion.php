<?php
// PrecaptacionesConversion.php
// "Conversión a tarea" de precaptaciones, con la misma regla que usa
// control-servicios-comerciales (Precaptacion/LegacyPanel::render_metrics):
//   convertida = razones IN ('ticket creado','tarea creada')
//             OR algún campo de tarea/ticket con valor distinto de '' y '0'
//             OR tiene_ticket IN ('si','sí','1','true')
// y el funcionario es el responsable del proceso (Workflow::responsible):
//   responsable del proceso → id_empleado → cct_author_id → captador_precat.
// Además envía `filas_registro`: las mismas cifras agrupadas por quien REGISTRÓ la
// precaptación (id_empleado exacto, igual que reportes/precaptaciones y la meta).
// El responsable del proceso cambia cuando un asesor se retira (sus precaptaciones
// abiertas pasan a otra persona y solo le quedan las convertidas): por eso los
// indicadores por consultor usan `filas_registro`.
//
// Devuelve filas por año, mes y funcionario; el frontend arma con ellas las
// vistas (total, mes actual, por mes, año, acumulado y comparativos).

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/VinculoTareaInmueble.php';

class PrecaptacionesConversion
{
  const TABLA = 'wp_jet_cct_precaptaciones';
  const TABLA_PROCESO = 'wp_scm_precaptacion_proceso';
  const TABLA_TAREAS = 'wp_jet_cct_tickets';
  const CAMPOS_TAREA = ['id_ticket_asignado', 'ticket_asignado', 'id_ticket', 'ticket', 'numero_de_ticket', 'url_ticket', 'url_ticket_precap'];
  const CAMPOS_RESPONSABLE = ['id_empleado', 'cct_author_id', 'captador_precat'];
  const TABLA_INMUEBLES = 'wp_jet_cct_inmuebles';
  // Antes de 2026 el campo "contactado" quedaba siempre en "Si": solo se usa desde esta fecha.
  const CONTACTADO_FIABLE_DESDE = '2026-01-01';
  // Resultados de la llamada (campo razones) que implican haber hablado con el propietario.
  const RAZONES_CON_CONTACTO = [
    'ticket creado', 'tarea creada', 'no desea inmobiliaria', 'otro intermediario', 'arrendado',
    'se encuentra arrendado', 'ya no se ecnuentra disponible', 'ya no se encuentra disponible',
    'ya lo vendieron', 'directo', 'son inmobiliaria', 'exclusivo de una inmobiliaria',
    'cuando tenga clientes llama', 'ellos nos avisan', 'no entrega documentos', 'acepto pero sin aviso',
  ];
  // Estados del proceso nuevo (wp_scm_precaptacion_proceso.status) en los que ya se habló con el propietario.
  const ESTADOS_CON_CONTACTO = ['contactado', 'seguimiento', 'pendiente_tarea', 'convertida'];
  // Valores de razones que son un estado del registro y no un resultado de la llamada.
  const RAZONES_SIN_RESULTADO = ['', 'creado', 'en proceso', 'sin dato'];

  public static function estadisticas()
  {
    try {
      json(self::calcular(db()));
    } catch (\Throwable $e) {
      json(["error" => true, "message" => "Error calculando la conversión a tarea", "detail" => $e->getMessage()], 500);
    }
  }

  /** Condición SQL de "convertida a tarea" según las columnas que existan. */
  public static function condicionConvertida(array $columnas): string
  {
    $condiciones = [];
    if (in_array('razones', $columnas, true)) {
      $condiciones[] = "LOWER(TRIM(COALESCE(p.`razones`, ''))) IN ('ticket creado','tarea creada')";
    }
    foreach (self::CAMPOS_TAREA as $campo) {
      if (in_array($campo, $columnas, true)) {
        $condiciones[] = "TRIM(COALESCE(p.`{$campo}`, '')) NOT IN ('', '0')";
      }
    }
    if (in_array('tiene_ticket', $columnas, true)) {
      $condiciones[] = "LOWER(TRIM(COALESCE(p.`tiene_ticket`, ''))) IN ('si','sí','1','true')";
    }
    return $condiciones ? '(' . implode(' OR ', $condiciones) . ')' : '(1=0)';
  }

  /** Expresión SQL del responsable: proceso → id_empleado → autor → captador. */
  public static function expresionResponsable(array $columnas, bool $hayProceso): string
  {
    // Las tablas pueden tener colaciones distintas: se igualan para que COALESCE no falle.
    $texto = fn(string $col): string => "NULLIF(TRIM(CONVERT({$col} USING utf8mb4) COLLATE utf8mb4_unicode_ci), '')";
    $candidatos = [];
    if ($hayProceso) $candidatos[] = $texto('w.`responsible_id`');
    foreach (self::CAMPOS_RESPONSABLE as $campo) {
      if (in_array($campo, $columnas, true)) $candidatos[] = $texto("p.`{$campo}`");
    }
    $candidatos[] = "_utf8mb4'' COLLATE utf8mb4_unicode_ci";
    return 'COALESCE(' . implode(', ', $candidatos) . ')';
  }

  /** La fecha puede venir como timestamp o como texto 'Y-m-d ...'. */
  public static function expresionFecha(string $campo = 'fecha', string $alias = 'p'): string
  {
    return "(CASE WHEN {$alias}.`{$campo}` REGEXP '^[0-9]+$' THEN FROM_UNIXTIME(CAST({$alias}.`{$campo}` AS UNSIGNED))"
      . " ELSE STR_TO_DATE(LEFT({$alias}.`{$campo}`, 10), '%Y-%m-%d') END)";
  }

  /** Id de la tarea vinculada: la del proceso y luego los campos de tarea de la precaptacion (numericos). */
  public static function expresionTarea(array $columnas, bool $hayProceso): string
  {
    $candidatos = [];
    if ($hayProceso) $candidatos[] = "NULLIF(w.`task_id`, 0)";
    foreach (['id_ticket_asignado', 'ticket_asignado', 'id_ticket', 'ticket', 'numero_de_ticket'] as $campo) {
      if (in_array($campo, $columnas, true)) {
        $candidatos[] = "NULLIF(CAST(NULLIF(TRIM(p.`{$campo}`), '') AS UNSIGNED), 0)";
      }
    }
    return $candidatos ? 'COALESCE(' . implode(', ', $candidatos) . ')' : 'NULL';
  }

  /**
   * Contacto con el propietario, comparable entre años:
   * 0) proceso nuevo (2026): con primer contacto registrado (contacted_by, quien logró hablar con el propietario) o
   *    estado contactado/seguimiento/pendiente de tarea/convertida → contactada; así una cerrada con «No interesado»
   *    después de hablar con el propietario sigue contando como contactada;
   *    no contestó → no contactada;
   * 1) convertida a tarea, o una razón que implica haber hablado → contactada;
   * 2) cualquier otra razón (no contestó, volver a llamar, teléfono dañado, duplicada...) → no contactada;
   * 3) sin razón: el campo "contactado", solo desde 2026 (antes quedaba siempre en "Si").
   * Ojo: en 2026 el campo "contactado" = Sí también se marca cuando el propietario no contestó
   * (significa "se llamó"), por eso la razón y el estado del proceso van antes.
   */
  public static function expresionContacto(array $columnas, string $convertida, string $fecha, bool $hayProceso = false, bool $hayContactadoPor = false): string
  {
    $lista = fn(array $v): string => implode(',', array_map(fn($x) => "'" . $x . "'", $v));
    $partes = ["WHEN {$convertida} THEN 1"];
    if ($hayProceso && $hayContactadoPor) $partes[] = "WHEN COALESCE(w.`contacted_by`, '') <> '' THEN 1";
    if ($hayProceso) {
      $estado = "LOWER(TRIM(COALESCE(w.`status`, '')))";
      $partes[] = "WHEN {$estado} IN (" . $lista(self::ESTADOS_CON_CONTACTO) . ") THEN 1";
      $partes[] = "WHEN {$estado} = 'no_contesto' THEN 0";
    }
    if (in_array('razones', $columnas, true)) {
      $razon = "LOWER(TRIM(COALESCE(p.`razones`, '')))";
      $partes[] = "WHEN {$razon} IN (" . $lista(self::RAZONES_CON_CONTACTO) . ") THEN 1";
      $partes[] = "WHEN {$razon} NOT IN (" . $lista(self::RAZONES_SIN_RESULTADO) . ") THEN 0";
    }
    if (in_array('contactado', $columnas, true)) {
      $partes[] = "WHEN {$fecha} >= '" . self::CONTACTADO_FIABLE_DESDE . "' AND LOWER(TRIM(COALESCE(p.`contactado`, ''))) IN ('si','sí','1','true') THEN 1";
    }
    return '(CASE ' . implode(' ', $partes) . ' ELSE 0 END)';
  }

  /**
   * Inmueble publicado: la tarea de la precaptación aparece en un inmueble. El vínculo tarea → inmueble se lee de
   * todas sus fuentes ($vinculos = VinculoTareaInmueble::derivada); sin ella, solo de wp_jet_cct_inmuebles.id_ticket.
   * La tarea es, en orden: la del proceso nuevo, id_ticket_asignado y el id_ticket antiguo
   * (este solo si no está repetido: hay valores viejos que comparten muchas precaptaciones).
   * Devuelve [joins, expresión 0/1].
   */
  public static function publicacion(array $columnas, bool $hayProceso, ?string $vinculos = null): array
  {
    $valido = fn(string $col): string => "CASE WHEN TRIM(COALESCE({$col}, '')) NOT IN ('', '0') THEN TRIM({$col}) END";
    $candidatos = [];
    if ($hayProceso) $candidatos[] = "CASE WHEN COALESCE(w.`task_id`, 0) <> 0 THEN CAST(w.`task_id` AS CHAR) END";
    if (in_array('id_ticket_asignado', $columnas, true)) $candidatos[] = $valido('p.`id_ticket_asignado`');
    $joins = '';
    if (in_array('id_ticket', $columnas, true)) {
      $joins .= " LEFT JOIN (SELECT BINARY TRIM(id_ticket) AS tid, COUNT(*) AS veces FROM `" . self::TABLA . "`"
        . " WHERE TRIM(COALESCE(id_ticket, '')) NOT IN ('', '0') GROUP BY BINARY TRIM(id_ticket)) rep ON rep.tid = BINARY TRIM(p.`id_ticket`)";
      $candidatos[] = "CASE WHEN rep.veces = 1 THEN TRIM(p.`id_ticket`) END";
    }
    if (!$candidatos) return ['', '0'];
    $fuente = $vinculos !== null
      ? "(SELECT DISTINCT BINARY TRIM(v.ref) AS tid FROM {$vinculos} v)"
      : "(SELECT DISTINCT BINARY TRIM(id_ticket) AS tid FROM `" . self::TABLA_INMUEBLES . "`"
        . " WHERE TRIM(COALESCE(id_ticket, '')) NOT IN ('', '0'))";
    $joins .= " LEFT JOIN {$fuente} inm ON inm.tid = BINARY COALESCE(" . implode(', ', $candidatos) . ")";
    return [$joins, 'CASE WHEN inm.tid IS NOT NULL THEN 1 ELSE 0 END'];
  }

  const CAMPOS_SUMA = ['total', 'convertidas', 'total_corte', 'convertidas_corte', 'contactadas', 'contactadas_corte', 'publicadas', 'publicadas_corte', 'dias_sum', 'dias_n', 'en_15'];

  /** Expresión SQL de quien registró la precaptación (id_empleado exacto); sin la columna, el responsable. */
  public static function expresionRegistrador(array $columnas, string $responsable): string
  {
    if (!in_array('id_empleado', $columnas, true)) return $responsable;
    return "COALESCE(NULLIF(TRIM(CONVERT(p.`id_empleado` USING utf8mb4) COLLATE utf8mb4_unicode_ci), ''), _utf8mb4'' COLLATE utf8mb4_unicode_ci)";
  }

  /**
   * Suma las filas (agrupadas por año, mes, responsable y registrador) por año, mes y la clave dada:
   * 'funcionario_id' = responsable del proceso, 'registrador_id' = quien la registró.
   * La clave elegida queda en funcionario_id.
   */
  public static function agrupar(array $filas, string $clave): array
  {
    $mapa = [];
    foreach ($filas as $f) {
      $id = trim((string) ($f[$clave] ?? ''));
      $k = ($f['year'] ?? '') . '|' . ($f['month'] ?? '') . '|' . $id;
      if (!isset($mapa[$k])) {
        $mapa[$k] = ['year' => $f['year'] ?? null, 'month' => $f['month'] ?? null, 'funcionario_id' => $id];
        foreach (self::CAMPOS_SUMA as $c) $mapa[$k][$c] = 0;
      }
      foreach (self::CAMPOS_SUMA as $c) {
        $defecto = $c === 'total_corte' ? ($f['total'] ?? 0) : ($c === 'convertidas_corte' ? ($f['convertidas'] ?? 0) : 0);
        $mapa[$k][$c] += (int) ($f[$c] ?? $defecto);
      }
    }
    return array_values($mapa);
  }

  /** Une las filas agregadas con el nombre de cada funcionario. */
  public static function armar(array $filas, array $nombres): array
  {
    $salida = [];
    foreach ($filas as $fila) {
      $id = trim((string) ($fila['funcionario_id'] ?? ''));
      $salida[] = [
        'year' => $fila['year'] === null ? null : (int) $fila['year'],
        'month' => $fila['month'] === null ? null : (int) $fila['month'],
        'funcionario_id' => $id,
        'funcionario' => $id === '' ? 'Sin responsable' : ($nombres[$id] ?? "Funcionario {$id}"),
        'total' => (int) $fila['total'],
        'convertidas' => (int) $fila['convertidas'],
        // Registros del mes con dia <= el dia de hoy (comparacion del mes en curso).
        'total_corte' => (int) ($fila['total_corte'] ?? $fila['total']),
        'convertidas_corte' => (int) ($fila['convertidas_corte'] ?? $fila['convertidas']),
        // Contactadas (regla comparable entre años) e inmuebles publicados, con su corte del día.
        'contactadas' => (int) ($fila['contactadas'] ?? 0),
        'contactadas_corte' => (int) ($fila['contactadas_corte'] ?? $fila['contactadas'] ?? 0),
        'publicadas' => (int) ($fila['publicadas'] ?? 0),
        'publicadas_corte' => (int) ($fila['publicadas_corte'] ?? $fila['publicadas'] ?? 0),
        // Dias de precaptacion a tarea: suma y cantidad (para el promedio) y cuantas en 15 dias o menos.
        'dias_sum' => (int) ($fila['dias_sum'] ?? 0),
        'dias_n' => (int) ($fila['dias_n'] ?? 0),
        'en_15' => (int) ($fila['en_15'] ?? 0),
      ];
    }
    return $salida;
  }

  private static function calcular(mysqli $db): array
  {
    $columnas = [];
    $rs = $db->query("SHOW COLUMNS FROM `" . self::TABLA . "`");
    while ($rs && ($c = $rs->fetch_assoc())) $columnas[] = $c['Field'];

    $rs = $db->query("SHOW TABLES LIKE '" . self::TABLA_PROCESO . "'");
    $hayProceso = $rs instanceof mysqli_result && $rs->num_rows > 0;

    $campoFecha = in_array('fecha', $columnas, true) ? 'fecha' : 'cct_created';
    $fecha = self::expresionFecha($campoFecha);
    $convertida = self::condicionConvertida($columnas);
    $responsable = self::expresionResponsable($columnas, $hayProceso);
    $registrador = self::expresionRegistrador($columnas, $responsable);
    $hoyDia = (int) date("j"); // para comparar el mes en curso con los mismos dias de otros anos
    $joinProceso = $hayProceso ? "LEFT JOIN `" . self::TABLA_PROCESO . "` w ON w.precaptacion_id = p._ID" : '';

    // Dias desde la precaptacion hasta que se creo su tarea (solo convertidas con tarea encontrada).
    $rs = $db->query("SHOW TABLES LIKE '" . self::TABLA_TAREAS . "'");
    $hayTareas = $rs instanceof mysqli_result && $rs->num_rows > 0;
    $joinTarea = '';
    $dias = 'NULL';
    if ($hayTareas) {
      $tarea = self::expresionTarea($columnas, $hayProceso);
      $joinTarea = "LEFT JOIN `" . self::TABLA_TAREAS . "` t ON t._ID = {$tarea}";
      $fechaTarea = "COALESCE(" . self::expresionFecha('fecha', 't') . ", " . self::expresionFecha('cct_created', 't') . ")";
      $dias = "CASE WHEN {$convertida} AND t._ID IS NOT NULL THEN DATEDIFF({$fechaTarea}, {$fecha}) END";
    }

    $hayContactadoPor = false;
    if ($hayProceso) {
      $rs = $db->query("SHOW COLUMNS FROM `" . self::TABLA_PROCESO . "` LIKE 'contacted_by'");
      $hayContactadoPor = $rs instanceof mysqli_result && $rs->num_rows > 0;
    }
    $contacto = self::expresionContacto($columnas, $convertida, $fecha, $hayProceso, $hayContactadoPor);
    $rs = $db->query("SHOW TABLES LIKE '" . self::TABLA_INMUEBLES . "'");
    [$joinPublicacion, $publicada] = ($rs instanceof mysqli_result && $rs->num_rows > 0) ? self::publicacion($columnas, $hayProceso, VinculoTareaInmueble::derivada($db)) : ['', '0'];

    $sql = "
      SELECT YEAR(f.fecha) AS year, MONTH(f.fecha) AS month, f.funcionario_id, f.registrador_id,
             COUNT(*) AS total, SUM(f.convertida) AS convertidas,
             SUM(CASE WHEN DAY(f.fecha) <= {$hoyDia} THEN 1 ELSE 0 END) AS total_corte,
             SUM(CASE WHEN DAY(f.fecha) <= {$hoyDia} THEN f.convertida ELSE 0 END) AS convertidas_corte,
             SUM(f.contactada) AS contactadas, SUM(f.publicada) AS publicadas,
             SUM(CASE WHEN DAY(f.fecha) <= {$hoyDia} THEN f.contactada ELSE 0 END) AS contactadas_corte,
             SUM(CASE WHEN DAY(f.fecha) <= {$hoyDia} THEN f.publicada ELSE 0 END) AS publicadas_corte,
             SUM(CASE WHEN f.dias BETWEEN 0 AND 365 THEN f.dias ELSE 0 END) AS dias_sum,
             SUM(CASE WHEN f.dias BETWEEN 0 AND 365 THEN 1 ELSE 0 END) AS dias_n,
             SUM(CASE WHEN f.dias BETWEEN 0 AND 15 THEN 1 ELSE 0 END) AS en_15
      FROM (
        SELECT {$fecha} AS fecha, {$responsable} AS funcionario_id, {$registrador} AS registrador_id,
               CASE WHEN {$convertida} THEN 1 ELSE 0 END AS convertida,
               {$contacto} AS contactada,
               {$publicada} AS publicada,
               {$dias} AS dias
        FROM `" . self::TABLA . "` p
        {$joinProceso}
        {$joinTarea}
        {$joinPublicacion}
      ) f
      GROUP BY YEAR(f.fecha), MONTH(f.fecha), f.funcionario_id, f.registrador_id
    ";
    $rs = $db->query($sql);
    if (!$rs) throw new \RuntimeException($db->error);
    $filas = $rs->fetch_all(MYSQLI_ASSOC);

    // Validación de la regla de contacto: en 2026 (campo fiable) se cruza cada razón con el campo "contactado".
    $validacion = [];
    if (in_array('razones', $columnas, true) && in_array('contactado', $columnas, true)) {
      $rs = $db->query("SELECT LOWER(TRIM(COALESCE(p.`razones`, ''))) AS razon, LOWER(TRIM(COALESCE(p.`contactado`, ''))) AS contactado, COUNT(*) AS total
        FROM `" . self::TABLA . "` p WHERE {$fecha} >= '" . self::CONTACTADO_FIABLE_DESDE . "' GROUP BY 1, 2 ORDER BY 3 DESC LIMIT 60");
      while ($rs && ($v = $rs->fetch_assoc())) $validacion[] = ['razon' => $v['razon'], 'contactado' => $v['contactado'], 'total' => (int) $v['total']];
    }

    $nombres = [];
    $rs = $db->query("SELECT id_empleado, nombre FROM wp_jet_cct_funcionarios");
    while ($rs && ($n = $rs->fetch_assoc())) $nombres[trim((string) $n['id_empleado'])] = trim((string) $n['nombre']);

    return [
      'regla' => 'Convertida a tarea: tarea o ticket vinculado, tiene ticket = Sí, o razón "Ticket creado"/"Tarea creada". Igual que en Control de servicios comerciales.',
      'generado' => date('Y-m-d H:i:s'),
      'regla_contacto' => 'Contactada: convertida a tarea o razón que implica haber hablado con el propietario; otra razón = no contactada; sin razón, el campo contactado (solo desde 2026).',
      'regla_publicada' => 'Publicada: la tarea (del proceso, id_ticket_asignado o id_ticket no repetido) aparece en un inmueble.',
      'validacion_contacto' => $validacion,
      // Por responsable del proceso (quién la tiene a cargo hoy).
      'filas' => self::armar(self::agrupar($filas, 'funcionario_id'), $nombres),
      // Por quien la registró (id_empleado exacto, como reportes/precaptaciones): base de los indicadores por consultor.
      'filas_registro' => self::armar(self::agrupar($filas, 'registrador_id'), $nombres),
    ];
  }
}
