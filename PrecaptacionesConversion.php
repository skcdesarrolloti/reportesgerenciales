<?php
// PrecaptacionesConversion.php
// "Conversión a tarea" de precaptaciones, con la misma regla que usa
// control-servicios-comerciales (Precaptacion/LegacyPanel::render_metrics):
//   convertida = razones IN ('ticket creado','tarea creada')
//             OR algún campo de tarea/ticket con valor distinto de '' y '0'
//             OR tiene_ticket IN ('si','sí','1','true')
// y el funcionario es el responsable del proceso (Workflow::responsible):
//   responsable del proceso → id_empleado → cct_author_id → captador_precat.
//
// Devuelve filas por año, mes y funcionario; el frontend arma con ellas las
// vistas (total, mes actual, por mes, año, acumulado y comparativos).

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';

class PrecaptacionesConversion
{
  const TABLA = 'wp_jet_cct_precaptaciones';
  const TABLA_PROCESO = 'wp_scm_precaptacion_proceso';
  const TABLA_TAREAS = 'wp_jet_cct_tickets';
  const CAMPOS_TAREA = ['id_ticket_asignado', 'ticket_asignado', 'id_ticket', 'ticket', 'numero_de_ticket', 'url_ticket', 'url_ticket_precap'];
  const CAMPOS_RESPONSABLE = ['id_empleado', 'cct_author_id', 'captador_precat'];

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

    $sql = "
      SELECT YEAR(f.fecha) AS year, MONTH(f.fecha) AS month, f.funcionario_id,
             COUNT(*) AS total, SUM(f.convertida) AS convertidas,
             SUM(CASE WHEN DAY(f.fecha) <= {$hoyDia} THEN 1 ELSE 0 END) AS total_corte,
             SUM(CASE WHEN DAY(f.fecha) <= {$hoyDia} THEN f.convertida ELSE 0 END) AS convertidas_corte,
             SUM(CASE WHEN f.dias BETWEEN 0 AND 365 THEN f.dias ELSE 0 END) AS dias_sum,
             SUM(CASE WHEN f.dias BETWEEN 0 AND 365 THEN 1 ELSE 0 END) AS dias_n,
             SUM(CASE WHEN f.dias BETWEEN 0 AND 15 THEN 1 ELSE 0 END) AS en_15
      FROM (
        SELECT {$fecha} AS fecha, {$responsable} AS funcionario_id,
               CASE WHEN {$convertida} THEN 1 ELSE 0 END AS convertida,
               {$dias} AS dias
        FROM `" . self::TABLA . "` p
        {$joinProceso}
        {$joinTarea}
      ) f
      GROUP BY YEAR(f.fecha), MONTH(f.fecha), f.funcionario_id
    ";
    $rs = $db->query($sql);
    if (!$rs) throw new \RuntimeException($db->error);
    $filas = $rs->fetch_all(MYSQLI_ASSOC);

    $nombres = [];
    $rs = $db->query("SELECT id_empleado, nombre FROM wp_jet_cct_funcionarios");
    while ($rs && ($n = $rs->fetch_assoc())) $nombres[trim((string) $n['id_empleado'])] = trim((string) $n['nombre']);

    return [
      'regla' => 'Convertida a tarea: tarea o ticket vinculado, tiene ticket = Sí, o razón "Ticket creado"/"Tarea creada". Igual que en Control de servicios comerciales.',
      'generado' => date('Y-m-d H:i:s'),
      'filas' => self::armar($filas, $nombres),
    ];
  }
}
