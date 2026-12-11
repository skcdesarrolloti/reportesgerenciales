<?php

// Configuración compartida del selector, independiente del estado activo y los grupos.
class FuncionariosReporteConfig
{
  public static function normalize($payload)
  {
    if (!is_array($payload) || !in_array($payload['mode'] ?? null, ['all', 'selected'], true)
      || !isset($payload['ids']) || !is_array($payload['ids'])) {
      throw new InvalidArgumentException('Envía mode (all o selected) e ids como una lista.');
    }
    $ids = [];
    foreach ($payload['ids'] as $id) {
      if ((!is_string($id) && !is_int($id)) || !preg_match('/^[0-9]+$/D', trim((string) $id))) {
        throw new InvalidArgumentException('Los IDs de funcionarios deben ser números.');
      }
      $id = trim((string) $id);
      if (!in_array($id, $ids, true)) $ids[] = $id;
    }
    return ['mode' => $payload['mode'], 'ids' => $ids];
  }

  public static function read($db)
  {
    $table = DB_PREFIX . 'reportes_funcionarios_config';
    $exists = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($table) . "'");
    if (!$exists) throw new RuntimeException('No se pudo consultar la configuración.');
    if ($exists->num_rows === 0) return ['mode' => 'all', 'ids' => []];
    $result = $db->query("SELECT mode, ids_json FROM `{$table}` WHERE id = 1");
    if (!$result) throw new RuntimeException('No se pudo leer la configuración.');
    $row = $result->fetch_assoc();
    if (!$row) return ['mode' => 'all', 'ids' => []];
    return self::normalize(['mode' => $row['mode'], 'ids' => json_decode($row['ids_json'], true)]);
  }

  public static function save($db, $payload)
  {
    $config = self::normalize($payload);
    // Se admiten IDs inactivos ya guardados; solo los activos aparecen en el selector.
    if ($config['ids']) {
      $people = DB_PREFIX . 'jet_cct_funcionarios';
      $result = $db->query("SELECT COALESCE(NULLIF(TRIM(id_empleado), ''), _ID) AS id FROM `{$people}`");
      if (!$result) throw new RuntimeException('No se pudieron validar los funcionarios.');
      $known = [];
      while ($row = $result->fetch_assoc()) $known[] = (string) $row['id'];
      if (array_diff($config['ids'], $known)) {
        throw new InvalidArgumentException('La selección incluye funcionarios que ya no existen. Recarga la página.');
      }
    }
    $table = DB_PREFIX . 'reportes_funcionarios_config';
    if (!$db->query("CREATE TABLE IF NOT EXISTS `{$table}` (
      id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
      mode VARCHAR(16) NOT NULL,
      ids_json LONGTEXT NOT NULL,
      updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4")) {
      throw new RuntimeException('No se pudo crear la configuración.');
    }
    $stmt = $db->prepare("INSERT INTO `{$table}` (id, mode, ids_json) VALUES (1, ?, ?)
      ON DUPLICATE KEY UPDATE mode = VALUES(mode), ids_json = VALUES(ids_json)");
    if (!$stmt) throw new RuntimeException('No se pudo preparar el guardado.');
    $mode = $config['mode'];
    $idsJson = json_encode($config['ids']);
    $stmt->bind_param('ss', $mode, $idsJson);
    $ok = $stmt->execute();
    $stmt->close();
    if (!$ok) throw new RuntimeException('No se pudo guardar la configuración.');
    return $config;
  }
}
