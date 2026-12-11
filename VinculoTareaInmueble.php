<?php
// VinculoTareaInmueble.php
// Tarea -> inmueble, leido de todas las fuentes donde queda guardado:
//
//   cct       wp_jet_cct_inmuebles.id_ticket (espejo que llena SyncInmueblesTickets)
//   postmeta  meta `id-ticket` del post del inmueble (post_id = codigo): formulario
//             de WordPress y control-servicios-comerciales
//   tarea     wp_jet_cct_tickets.id_inmueble_data (= _ID del inmueble): lo escribe
//             control-servicios-comerciales al ingresar o adelantar el codigo
//   historial wp_jet_cct_historial_del_inmueble con tipo Captacion o Codigo adelantado
//
// Antes solo se leia `cct`: si el cron de sincronizacion no corre o un inmueble no
// tiene el meta, la tarea quedaba sin inmueble aunque el vinculo existiera.
// Solo lectura.

class VinculoTareaInmueble
{
  const TABLA_INMUEBLES = 'wp_jet_cct_inmuebles';
  const TABLA_TAREAS = 'wp_jet_cct_tickets';
  const TABLA_POSTMETA = 'wp_postmeta';
  const TABLA_HISTORIAL = 'wp_jet_cct_historial_del_inmueble';
  const TIPOS_HISTORIAL = ['captacion', 'captación', 'codigo adelantado', 'código adelantado'];

  /** Expresion de una referencia de tarea valida (sin vacios ni 0), normalizada. */
  public static function ref(string $col): string
  {
    return "CONVERT(TRIM({$col}) USING utf8mb4) COLLATE utf8mb4_unicode_ci";
  }

  private static function valida(string $col): string
  {
    return "TRIM(COALESCE({$col}, '')) NOT IN ('', '0')";
  }

  /**
   * SELECTs (ref, inmueble_id, fuente) de cada fuente disponible en la base.
   * @return array<string,string> fuente => SELECT
   */
  public static function consultas(mysqli $db): array
  {
    $ci = self::columnas($db, self::TABLA_INMUEBLES);
    $ct = self::columnas($db, self::TABLA_TAREAS);
    $ch = self::columnas($db, self::TABLA_HISTORIAL);
    $i = self::TABLA_INMUEBLES;
    $out = [];
    if (in_array('id_ticket', $ci, true)) {
      $out['cct'] = "SELECT " . self::ref('i.`id_ticket`') . " AS ref, i._ID AS inmueble_id, 'cct' AS fuente
        FROM `{$i}` i WHERE " . self::valida('i.`id_ticket`');
    }
    if (in_array('codigo', $ci, true)) {
      $out['postmeta'] = "SELECT " . self::ref('pm.`meta_value`') . " AS ref, i._ID AS inmueble_id, 'postmeta' AS fuente
        FROM `{$i}` i JOIN `" . self::TABLA_POSTMETA . "` pm ON pm.`post_id` = i.`codigo` AND pm.`meta_key` = 'id-ticket'
        WHERE " . self::valida('pm.`meta_value`') . " AND TRIM(COALESCE(i.`codigo`, '')) REGEXP '^[0-9]+\$'";
    }
    if (in_array('id_inmueble_data', $ct, true)) {
      $out['tarea'] = "SELECT " . self::ref('CAST(t._ID AS CHAR)') . " AS ref, CAST(TRIM(t.`id_inmueble_data`) AS UNSIGNED) AS inmueble_id, 'tarea' AS fuente
        FROM `" . self::TABLA_TAREAS . "` t WHERE TRIM(COALESCE(t.`id_inmueble_data`, '')) REGEXP '^[0-9]+\$' AND CAST(TRIM(t.`id_inmueble_data`) AS UNSIGNED) > 0";
    }
    if ($ch && in_array('id_ticket', $ch, true) && in_array('id_inmueble', $ch, true) && in_array('tipo_reporte', $ch, true) && in_array('codigo', $ci, true)) {
      $tipos = "'" . implode("','", self::TIPOS_HISTORIAL) . "'";
      $out['historial'] = "SELECT " . self::ref('h.`id_ticket`') . " AS ref, i._ID AS inmueble_id, 'historial' AS fuente
        FROM `" . self::TABLA_HISTORIAL . "` h JOIN `{$i}` i ON BINARY TRIM(i.`codigo`) = BINARY TRIM(h.`id_inmueble`)
        WHERE " . self::valida('h.`id_ticket`') . " AND LOWER(TRIM(COALESCE(h.`tipo_reporte`, ''))) IN ({$tipos})";
    }
    return $out;
  }

  /** Tabla derivada (ref, inmueble_id, fuente) con todas las fuentes, o null si no hay ninguna. */
  public static function derivada(mysqli $db): ?string
  {
    $c = self::consultas($db);
    return $c ? '(' . implode("\n UNION ALL \n", $c) . ')' : null;
  }

  /**
   * Primera fecha de captacion por tarea a partir de filas (ref, fecha).
   * @return array<string,string> ref => fecha (Y-m-d)
   */
  public static function primeraPorTarea(array $filas): array
  {
    $out = [];
    foreach ($filas as $f) {
      $ref = trim((string) ($f['ref'] ?? ''));
      $fecha = substr((string) ($f['fecha'] ?? ''), 0, 10);
      if ($ref === '' || $ref === '0' || $fecha === '') continue;
      if (!isset($out[$ref]) || $fecha < $out[$ref]) $out[$ref] = $fecha;
    }
    return $out;
  }

  /**
   * Conteo de inmuebles con vinculo, por anio/mes del inmueble y fuente (para diagnostico).
   * Un inmueble cuenta una vez por fuente; "alguna" = con al menos una fuente.
   */
  public static function resumenFuentes(array $filas): array
  {
    $vistos = [];
    $out = [];
    foreach ($filas as $f) {
      $fecha = substr((string) ($f['fecha'] ?? ''), 0, 7);
      $id = (string) ($f['inmueble_id'] ?? '');
      if ($fecha === '' || $id === '') continue;
      foreach ([(string) ($f['fuente'] ?? ''), 'alguna'] as $fuente) {
        if ($fuente === '' || isset($vistos[$fuente][$id])) continue;
        $vistos[$fuente][$id] = true;
        $k = $fecha . '|' . $fuente;
        $out[$k] = ($out[$k] ?? 0) + 1;
      }
    }
    ksort($out);
    $res = [];
    foreach ($out as $k => $n) {
      [$ym, $fuente] = explode('|', $k);
      $res[] = ['year' => (int) substr($ym, 0, 4), 'month' => (int) substr($ym, 5, 2), 'fuente' => $fuente, 'inmuebles' => $n];
    }
    return $res;
  }

  private static function columnas(mysqli $db, string $tabla): array
  {
    $cols = [];
    try {
      $rs = @$db->query("SHOW COLUMNS FROM `{$tabla}`");
      while ($rs && ($c = $rs->fetch_assoc())) $cols[] = $c['Field'];
    } catch (\Throwable $e) {
      return []; // la tabla no existe en esta base
    }
    return $cols;
  }
}
