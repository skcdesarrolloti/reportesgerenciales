<?php
// PrecaptacionesProceso.php
// Esfuerzo y estado del proceso de llamadas de precaptaciones, para los
// indicadores de Eficiencia y Productividad de la Gestion comercial.
//
// Fuentes (las crea control-servicios-comerciales):
//   wp_scm_precaptacion_proceso   -> estado actual, intentos de llamada, motivo de cierre
//   wp_scm_precaptacion_gestiones -> cada llamada o gestion registrada, con fecha y funcionario
//
// Devuelve tres listas de filas agregadas:
//   estados  : por anio/mes de registro de la precaptacion, responsable, estado y motivo
//   llamadas : por anio/mes de la llamada, funcionario que la hizo y resultado
//   primera  : horas desde el registro hasta la primera llamada, por anio/mes y responsable

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/PrecaptacionesConversion.php';

class PrecaptacionesProceso
{
  const TABLA = 'wp_jet_cct_precaptaciones';
  const TABLA_PROCESO = 'wp_scm_precaptacion_proceso';
  const TABLA_GESTIONES = 'wp_scm_precaptacion_gestiones';

  public static function estadisticas()
  {
    try {
      json(self::calcular(db()));
    } catch (\Throwable $e) {
      json(["error" => true, "message" => "Error calculando el proceso de precaptaciones", "detail" => $e->getMessage()], 500);
    }
  }

  /** Normaliza el estado del proceso; sin registro de proceso => 'sin_proceso'. */
  public static function estado($valor): string
  {
    $v = strtolower(trim((string) $valor));
    $validos = ['por_llamar', 'no_contesto', 'contactado', 'seguimiento', 'pendiente_tarea', 'cerrada', 'convertida'];
    return in_array($v, $validos, true) ? $v : 'sin_proceso';
  }

  /** Una llamada cuenta como contestada si su resultado no es "no contesto" ni "por llamar". */
  public static function contestada($resultado): bool
  {
    $v = strtolower(trim((string) $resultado));
    return $v !== '' && !in_array($v, ['no_contesto', 'por_llamar'], true);
  }

  public static function armarEstados(array $filas, array $nombres): array
  {
    $salida = [];
    foreach ($filas as $f) {
      $id = trim((string) ($f['funcionario_id'] ?? ''));
      $salida[] = [
        'year' => $f['year'] === null ? null : (int) $f['year'],
        'month' => $f['month'] === null ? null : (int) $f['month'],
        'funcionario_id' => $id,
        'funcionario' => self::nombre($id, $nombres),
        'estado' => self::estado($f['estado'] ?? ''),
        'motivo' => trim((string) ($f['motivo'] ?? '')),
        'total' => (int) ($f['total'] ?? 0),
        'convertidas' => (int) ($f['convertidas'] ?? 0),
        'intentos' => (int) ($f['intentos'] ?? 0),
      ];
    }
    return $salida;
  }

  public static function armarLlamadas(array $filas, array $nombres): array
  {
    $salida = [];
    foreach ($filas as $f) {
      $id = trim((string) ($f['funcionario_id'] ?? ''));
      $esLlamada = strtolower(trim((string) ($f['tipo'] ?? ''))) === 'llamada';
      $total = (int) ($f['total'] ?? 0);
      $salida[] = [
        'year' => (int) $f['year'],
        'month' => (int) $f['month'],
        'funcionario_id' => $id,
        'funcionario' => self::nombre($id, $nombres),
        'llamadas' => $esLlamada ? $total : 0,
        'contestadas' => $esLlamada && self::contestada($f['resultado'] ?? '') ? $total : 0,
        'otras' => $esLlamada ? 0 : $total,
        'precaptaciones' => (int) ($f['precaptaciones'] ?? 0),
      ];
    }
    return $salida;
  }

  public static function armarPrimera(array $filas, array $nombres): array
  {
    $salida = [];
    foreach ($filas as $f) {
      $id = trim((string) ($f['funcionario_id'] ?? ''));
      $salida[] = [
        'year' => (int) $f['year'],
        'month' => (int) $f['month'],
        'funcionario_id' => $id,
        'funcionario' => self::nombre($id, $nombres),
        'n' => (int) ($f['n'] ?? 0),
        'horas' => round((float) ($f['horas'] ?? 0), 1),
        'en_24h' => (int) ($f['en_24h'] ?? 0),
      ];
    }
    return $salida;
  }

  private static function nombre(string $id, array $nombres): string
  {
    return $id === '' ? 'Sin responsable' : ($nombres[$id] ?? "Funcionario {$id}");
  }

  private static function existeTabla(mysqli $db, string $tabla): bool
  {
    $rs = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($tabla) . "'");
    return $rs instanceof mysqli_result && $rs->num_rows > 0;
  }

  private static function filas(mysqli $db, string $sql): array
  {
    $rs = $db->query($sql);
    if (!$rs) throw new \RuntimeException($db->error);
    return $rs->fetch_all(MYSQLI_ASSOC);
  }

  private static function calcular(mysqli $db): array
  {
    $columnas = [];
    $rs = $db->query("SHOW COLUMNS FROM `" . self::TABLA . "`");
    while ($rs && ($c = $rs->fetch_assoc())) $columnas[] = $c['Field'];

    $hayProceso = self::existeTabla($db, self::TABLA_PROCESO);
    $hayGestiones = self::existeTabla($db, self::TABLA_GESTIONES);

    $campoFecha = in_array('fecha', $columnas, true) ? 'fecha' : 'cct_created';
    $fecha = PrecaptacionesConversion::expresionFecha($campoFecha);
    $convertida = PrecaptacionesConversion::condicionConvertida($columnas);
    $responsable = PrecaptacionesConversion::expresionResponsable($columnas, $hayProceso);
    $joinProceso = $hayProceso ? "LEFT JOIN `" . self::TABLA_PROCESO . "` w ON w.precaptacion_id = p._ID" : '';
    $estado = $hayProceso ? "COALESCE(w.`status`, '')" : "''";
    $motivo = $hayProceso ? "COALESCE(w.`closure_reason`, '')" : "''";
    $intentos = $hayProceso ? "COALESCE(w.`attempts`, 0)" : "0";

    $estados = self::filas($db, "
      SELECT YEAR(f.fecha) AS year, MONTH(f.fecha) AS month, f.funcionario_id, f.estado, f.motivo,
             COUNT(*) AS total, SUM(f.convertida) AS convertidas, SUM(f.intentos) AS intentos
      FROM (
        SELECT {$fecha} AS fecha, {$responsable} AS funcionario_id,
               {$estado} AS estado, {$motivo} AS motivo, {$intentos} AS intentos,
               CASE WHEN {$convertida} THEN 1 ELSE 0 END AS convertida
        FROM `" . self::TABLA . "` p
        {$joinProceso}
      ) f
      GROUP BY YEAR(f.fecha), MONTH(f.fecha), f.funcionario_id, f.estado, f.motivo
    ");

    $llamadas = [];
    $primera = [];
    if ($hayGestiones) {
      $fechaGestion = "STR_TO_DATE(g.`recorded_at`, '%Y-%m-%d %H:%i:%s')";
      $llamadas = self::filas($db, "
        SELECT YEAR({$fechaGestion}) AS year, MONTH({$fechaGestion}) AS month,
               TRIM(g.`employee_id`) AS funcionario_id, g.`event_type` AS tipo, g.`outcome` AS resultado,
               COUNT(*) AS total, COUNT(DISTINCT g.`precaptacion_id`) AS precaptaciones
        FROM `" . self::TABLA_GESTIONES . "` g
        WHERE g.`event_type` IN ('llamada', 'administrativa')
          AND {$fechaGestion} IS NOT NULL
        GROUP BY YEAR({$fechaGestion}), MONTH({$fechaGestion}), TRIM(g.`employee_id`), g.`event_type`, g.`outcome`
      ");

      $primera = self::filas($db, "
        SELECT YEAR(x.fecha) AS year, MONTH(x.fecha) AS month, x.funcionario_id,
               COUNT(*) AS n,
               SUM(GREATEST(TIMESTAMPDIFF(MINUTE, x.fecha, x.primera), 0)) / 60 AS horas,
               SUM(CASE WHEN TIMESTAMPDIFF(HOUR, x.fecha, x.primera) <= 24 THEN 1 ELSE 0 END) AS en_24h
        FROM (
          SELECT {$fecha} AS fecha, {$responsable} AS funcionario_id, pl.primera
          FROM `" . self::TABLA . "` p
          {$joinProceso}
          JOIN (
            SELECT `precaptacion_id`, MIN(STR_TO_DATE(`recorded_at`, '%Y-%m-%d %H:%i:%s')) AS primera
            FROM `" . self::TABLA_GESTIONES . "`
            WHERE `event_type` = 'llamada'
            GROUP BY `precaptacion_id`
          ) pl ON pl.precaptacion_id = p._ID
        ) x
        WHERE x.fecha IS NOT NULL AND x.primera IS NOT NULL
        GROUP BY YEAR(x.fecha), MONTH(x.fecha), x.funcionario_id
      ");
    }

    $nombres = [];
    $rs = $db->query("SELECT id_empleado, nombre FROM wp_jet_cct_funcionarios");
    while ($rs && ($n = $rs->fetch_assoc())) $nombres[trim((string) $n['id_empleado'])] = trim((string) $n['nombre']);

    return [
      'hay_proceso' => $hayProceso,
      'hay_gestiones' => $hayGestiones,
      'generado' => date('Y-m-d H:i:s'),
      'estados' => self::armarEstados($estados, $nombres),
      'llamadas' => self::armarLlamadas($llamadas, $nombres),
      'primera' => self::armarPrimera($primera, $nombres),
    ];
  }
}
