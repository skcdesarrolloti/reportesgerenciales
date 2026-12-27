<?php
// RedSegmentos.php - Cuántas personas cumplen una regla de segmento: qué grupos, en qué barrio, con qué inmueble y a cuántas se les
// puede escribir (SKC Red 03, punto 2; fase 31). Solo gerencia (el panel comercial entra con su token), solo lectura y solo totales.
//
//   GET reportes/mercadeo/red-referidos/segmentos/consulta    los totales de una regla, calculados en el momento
//   GET reportes/mercadeo/red-referidos/segmentos/catalogo    qué se puede pedir en una regla, con su versión
//
// La regla la guarda el panel comercial (src/Commercial/Segments, tabla wp_scm_segments): aquí no se guarda nada. Personas y
// vínculos salen de RedReferidos.php.
//
//   - Los grupos se unen (está en uno o en otro) y las demás condiciones se cumplen todas.
//   - Las condiciones del inmueble, el barrio, el negocio y el valor las cumple UN MISMO vínculo: no se junta el barrio de un
//     inmueble con el precio de otro.
//   - Ser «ex» se mira en toda la empresa: quien sigue vigente en otro barrio no lo es.
//   - A quien le falta el dato de una condición no entra, y sin_dato dice cuántos son. Nunca se adivina.
//   - Canon, precio de venta y presupuesto declarado son tres valores distintos. El rango incluye el mínimo y no el máximo.

require_once __DIR__ . '/RedReferidos.php';
require_once __DIR__ . '/AvisosFachada.php';

class RedSegmentos
{
  /** Sube cuando cambia lo que se puede pedir o lo que significa: una regla guardada con otra versión se revisa antes de usarse. */
  const CATALOGO = 1;
  const RUTA = 'reportes/mercadeo/red-referidos/segmentos/';
  const PENDIENTES = [7, 11, 15, 17];
  const PERIODOS = ['anio' => 'Este año', 'dias_30' => 'Últimos 30 días', 'dias_90' => 'Últimos 90 días', 'dias_365' => 'Últimos 12 meses'];
  const LINEAS = ['arriendo' => 'Arriendo', 'venta' => 'Venta', 'mixta' => 'Arriendo o venta'];
  const DESTINACIONES = ['vivienda' => 'Vivienda', 'comercio' => 'Comercio', 'mixto' => 'Mixto'];
  const ESTRATOS = ['1' => '1', '2' => '2', '3' => '3', '4' => '4', '5' => '5', '6' => '6', 'comercial' => 'Comercial', 'rural' => 'Rural', 'suburbano' => 'Suburbano'];
  const VALORES = ['canon' => 'Canon de arriendo', 'venta' => 'Precio de venta', 'presupuesto' => 'Presupuesto que dijo el cliente'];
  const CANALES = ['whatsapp' => 'WhatsApp', 'email' => 'Correo', 'sms' => 'SMS', 'llamada' => 'Llamada'];
  const RECENCIAS = [30, 90, 180, 365];
  const HISTORIAL = ['refirio' => 'Aliados que ya refirieron un inmueble', 'con_negocio' => 'Han tenido un contrato con nosotros', 'sin_negocio' => 'Nunca han tenido un contrato con nosotros'];
  /** Condiciones que cumple un mismo vínculo: clave => [nombre, a qué responde]. */
  const DEL_VINCULO = ['barrios' => 'Barrio', 'rutas' => 'Ruta', 'edificio' => 'Conjunto o edificio', 'relacion' => 'Relación con el barrio', 'linea' => 'Negocio', 'tipos' => 'Tipo de inmueble', 'destinaciones' => 'Uso del inmueble', 'estratos' => 'Estrato', 'area' => 'Área', 'valor' => 'Valor'];

  // ======================================================================
  //  La regla (sin base de datos; tests/RedSegmentosTest.php)
  // ======================================================================

  /**
   * La regla limpia, o el primer error. Lo que no se pide no aparece.
   * @param array $p parámetros sin revisar @param array $barrios id => nombre @param array $rutas id => nombre @param string[] $tipos
   * @return array{0:array, 1:?string}
   */
  public static function regla(array $p, array $barrios, array $rutas, array $tipos): array
  {
    $texto = fn(string $k) => is_scalar($p[$k] ?? null) ? trim((string) $p[$k]) : '';
    $lista = fn(string $k) => array_values(array_unique(array_filter(array_map('trim', explode(',', $texto($k))), 'strlen')));
    $r = ['segmentos' => array_map('intval', $lista('segmentos'))];
    sort($r['segmentos']);
    if (!$r['segmentos']) return [$r, 'Elige al menos un grupo.'];
    foreach ($r['segmentos'] as $n) if ($n < 1 || $n > 17) return [$r, 'segmentos son los números del 1 al 17.'];
    foreach (['barrios' => [$barrios, 'Uno de los barrios ya no está en el directorio.'], 'rutas' => [$rutas, 'Una de las rutas ya no existe.']] as $k => [$valen, $error]) {
      $ids = $lista($k);
      foreach ($ids as $id) if (!ctype_digit($id) || !isset($valen[(int) $id])) return [$r, $error];
      if ($ids) $r[$k] = array_map('intval', $ids);
    }
    foreach (['tipos' => array_combine($tipos, $tipos), 'destinaciones' => self::DESTINACIONES, 'estratos' => self::ESTRATOS] as $k => $valen) {
      $vs = $lista($k);
      foreach ($vs as $v) if (!isset($valen[$v])) return [$r, mb_strtolower(self::DEL_VINCULO[$k], 'UTF-8') . ": «{$v}» no está en el catálogo."];
      if ($vs) $r[$k] = $vs;
    }
    foreach (['relacion' => RedReferidos::RELACIONES, 'linea' => self::LINEAS, 'historial' => self::HISTORIAL, 'canal' => self::CANALES] as $k => $valen) {
      $v = $texto($k);
      if ($v === '') continue;
      if (!isset($valen[$v])) return [$r, "{$k} debe ser " . implode(', ', array_keys($valen)) . '.'];
      $r[$k] = $v;
    }
    $edificio = BarriosMapa::normalizar(mb_substr($texto('edificio'), 0, 80, 'UTF-8'));
    if ($edificio !== '') {
      if (strlen($edificio) < 4) return [$r, 'Escribe al menos cuatro letras del conjunto o edificio.'];
      $r['edificio'] = $edificio;
    }
    foreach (['area' => 100000, 'valor' => 100000000000] as $k => $tope) foreach (['min', 'max'] as $l) {
      $v = $texto("{$k}_{$l}");
      if ($v === '') continue;
      if (!preg_match('/^\d{1,12}$/D', $v) || (int) $v > $tope) return [$r, ($k === 'area' ? 'El área' : 'El valor') . ' va en números enteros, sin puntos.'];
      $r["{$k}_{$l}"] = (int) $v;
    }
    foreach (['area', 'valor'] as $k) if (isset($r["{$k}_min"], $r["{$k}_max"]) && $r["{$k}_min"] >= $r["{$k}_max"]) return [$r, ($k === 'area' ? 'El área mínima' : 'El valor mínimo') . ' debe ser menor que el máximo.'];
    $de = $texto('valor_de');
    if (isset($r['valor_min']) || isset($r['valor_max'])) {
      if (!isset(self::VALORES[$de])) return [$r, 'Di si el valor es canon, venta o presupuesto.'];
      $r['valor_de'] = $de;
    }
    $dias = $texto('recencia');
    if ($dias !== '') {
      if (!in_array((int) $dias, self::RECENCIAS, true) || !ctype_digit($dias)) return [$r, 'recencia debe ser ' . implode(', ', self::RECENCIAS) . ' días.'];
      $r['recencia'] = (int) $dias;
    }
    $r['periodo'] = $texto('periodo') ?: 'anio';
    if (!isset(self::PERIODOS[$r['periodo']])) return [$r, 'periodo debe ser ' . implode(', ', array_keys(self::PERIODOS)) . '.'];
    $r['finalidad'] = $texto('finalidad') ?: 'referidos';
    if (!isset(PermisosContacto::FINALIDADES[$r['finalidad']])) return [$r, 'finalidad debe ser ' . implode(', ', array_keys(PermisosContacto::FINALIDADES)) . '.'];
    return [$r, null];
  }

  /** Desde cuándo cuentan los nuevos, según el período de la regla. */
  public static function desde(string $periodo, int $corte): int
  {
    $z = new DateTimeZone('America/Bogota');
    $d = (new DateTimeImmutable('@' . $corte))->setTimezone($z)->setTime(0, 0);
    return ($periodo === 'anio' ? $d->setDate((int) $d->format('Y'), 1, 1) : $d->modify('-' . ((int) substr($periodo, 5) - 1) . ' days'))->getTimestamp();
  }

  /**
   * Si un vínculo cumple una condición: true, false o null si no tiene el dato.
   * @param array $a vínculo @param array $inm inmuebles por id @param array $rutas barrio => ruta
   */
  public static function cumple(string $k, array $r, array $a, array $inm, array $rutas): ?bool
  {
    $i = $a['inmueble'] !== null ? ($inm[$a['inmueble']] ?? null) : null;
    $rango = function ($v, string $k) use ($r): ?bool {
      if ($v === null) return null;
      return (!isset($r["{$k}_min"]) || $v >= $r["{$k}_min"]) && (!isset($r["{$k}_max"]) || $v < $r["{$k}_max"]);
    };
    $en = fn($v, array $lista): ?bool => $v === null || $v === '' ? null : in_array($v, $lista, true);
    switch ($k) {
      case 'barrios': return $en($a['barrio'], $r['barrios']);
      case 'rutas': return $a['barrio'] === null ? null : $en($rutas[$a['barrio']] ?? null, $r['rutas']);
      case 'relacion': return $a['relacion'] === $r['relacion'];
      case 'linea': return $en($a['linea'] !== 'captacion' ? $a['linea'] : ($i['linea'] ?? ''), [$r['linea']]);
      case 'edificio': $c = $a['conjunto'] !== '' ? $a['conjunto'] : ($i['conjunto'] ?? ''); return $c === '' ? null : strpos($c, $r['edificio']) !== false;
      case 'tipos': return $en($i['tipo'] ?? null, $r['tipos']);
      case 'destinaciones': return $en($i['destinacion'] ?? null, $r['destinaciones']);
      case 'estratos': return $en($i['estrato'] ?? null, array_map('strval', $r['estratos']));
      case 'area': return $rango($i['area'] ?? null, 'area');
      case 'valor': return $rango($r['valor_de'] === 'presupuesto' ? $a['presupuesto'] : ($i[$r['valor_de']] ?? null), 'valor');
    }
    return true;
  }

  /** Condiciones del vínculo que pide la regla. */
  private static function pide(array $r): array
  {
    return array_values(array_filter(array_keys(self::DEL_VINCULO), fn($k) => isset($r[$k]) || isset($r["{$k}_min"]) || isset($r["{$k}_max"])));
  }

  /**
   * @param array $x RedReferidos::armar() @param array $r regla() @param array $contacto PermisosContacto::leer() @param array $rutas barrio => ruta
   */
  public static function consultar(array $x, array $r, array $contacto, array $rutas, int $corte, bool $exacto): array
  {
    $personas = $x['personas'];
    $permiso = RedReferidos::permisos($personas, $contacto, $r['finalidad']);
    $mide = fn(array $ks) => RedReferidos::medir($ks, $personas, $permiso, $exacto);
    $ver = fn(int $n) => !$exacto && $n > 0 && $n < ClubPphFicha::MINIMO ? null : $n;
    $crudos = [];
    $grupos = array_column(RedReferidos::segmentos($x['vinculos'], self::desde($r['periodo'], $corte), $corte, $x, fn(array $ks) => ['identidades' => count($ks)], $crudos), null, 'numero');
    $pide = self::pide($r);

    // Condiciones de la persona, no de un vínculo.
    $reciente = $negocio = [];
    foreach ($x['vinculos'] as $a) {
      if (isset($r['recencia']) && in_array($a['fuente'], ['llamadas', 'tareas'], true) && $a['desde'] !== null && $a['desde'] > $corte - $r['recencia'] * 86400) $reciente[$a['k']] = true;
      if ($a['fuente'] === 'contratos') $negocio[$a['k']] = true;
    }
    $persona = function (string $k) use ($r, $personas, $reciente, $negocio, $x): bool {
      if (isset($r['recencia']) && !isset($reciente[$k])) return false;
      if (isset($r['canal']) && !$personas[$k][$r['canal'] === 'email' ? 'mail' : 'cel']) return false;
      if (!isset($r['historial'])) return true;
      return $r['historial'] === 'refirio' ? isset($x['refirio'][$k]) : isset($negocio[$k]) === ($r['historial'] === 'con_negocio');
    };

    $entra = $casi = $porGrupo = [];
    foreach ($r['segmentos'] as $n) {
      $suyos = [];
      foreach ($crudos[$n] ?? [] as $a) {
        if (!$persona((string) $a['k'])) continue;
        $faltan = [];
        foreach ($pide as $k) {
          $si = self::cumple($k, $r, $a, $x['inmuebles'], $rutas);
          if ($si === false) continue 2;
          if ($si === null) $faltan[] = $k;
        }
        if (!$faltan) $suyos[$a['k']] = $entra[$a['k']] = true;
        else foreach ($faltan as $k) $casi[$k][$a['k']] = true;
      }
      $porGrupo[] = ['numero' => $n, 'nombre' => $grupos[$n]['nombre'], 'estado' => $grupos[$n]['estado'], 'regla' => $grupos[$n]['regla'], 'identidades' => $crudos[$n] === null ? null : $ver(count($suyos)), 'falta' => $crudos[$n] === null || $grupos[$n]['estado'] === 'parcial' ? ($grupos[$n]['falta'] ?? null) : null];
    }
    $pendientes = count(array_filter($porGrupo, fn($g) => $g['estado'] === 'pendiente'));
    return [
      'estado' => $pendientes === count($porGrupo) ? 'pendiente' : ($pendientes || array_filter($porGrupo, fn($g) => $g['estado'] === 'parcial') ? 'parcial' : 'calculado'),
      'seleccion' => $pendientes === count($porGrupo) ? null : $mide(array_map('strval', array_keys($entra))),
      'por_segmento' => $porGrupo,
      // Cumplen lo demás, pero su ficha no dice esto: no entran y no se adivina.
      'sin_dato' => array_map(fn($k) => ['condicion' => $k, 'nombre' => self::DEL_VINCULO[$k], 'identidades' => $ver(count(array_diff_key($casi[$k] ?? [], $entra)))], $pide),
    ];
  }

  // ======================================================================
  //  Rutas
  // ======================================================================

  private static function exige(): bool
  {
    $alcance = DemandaArriendo::alcance();
    if ($alcance['rol'] !== 'gerencia') json(['success' => false, 'error' => true, 'message' => 'Los segmentos de la red solo los ve gerencia, o Mercadeo desde el panel comercial.'], 403);
    return AccesoReportes::perfilDelPedido() !== null;
  }

  /** Barrios, rutas y tipos de inmueble que se pueden elegir. @return array{barrios:array, rutas:array, ruta_de:array, tipos:string[]} */
  private static function directorio(mysqli $db): array
  {
    $d = AvisosFachada::delDirectorio($db);
    $barrios = [];
    foreach (fetch_all_assoc($db->query('SELECT _ID AS id, TRIM(barrio) AS barrio FROM `' . DB_PREFIX . "jet_cct_barrios` WHERE TRIM(COALESCE(barrio, '')) <> '' ORDER BY barrio")) as $b) $barrios[(int) $b['id']] = $b['barrio'];
    $de = [];
    foreach ($d['barrios'] as $id => $b) if (($b['ruta_maestra_id'] ?? null) !== null) $de[(int) $id] = (int) $b['ruta_maestra_id'];
    $tipos = array_column(fetch_all_assoc($db->query('SELECT TRIM(tipo_inmueble) AS t, COUNT(*) AS n FROM `' . DB_PREFIX . "jet_cct_inmuebles` WHERE TRIM(COALESCE(tipo_inmueble, '')) <> '' GROUP BY TRIM(tipo_inmueble) ORDER BY n DESC")), 't');
    return ['barrios' => $barrios, 'rutas' => array_column($d['rutas'], 'nombre', 'ruta_id'), 'ruta_de' => $de, 'tipos' => $tipos];
  }

  /** GET reportes/mercadeo/red-referidos/segmentos/catalogo */
  public static function catalogo(): void
  {
    self::exige();
    $d = self::directorio(db());
    $crudos = null;
    $grupos = RedReferidos::segmentos([], 0, 0, ['duenos' => [], 'copropiedades' => []], fn() => ['identidades' => 0], $crudos);
    $opciones = fn(array $o) => array_map(fn($k, $v) => ['valor' => (string) $k, 'nombre' => (string) $v], array_keys($o), array_values($o));
    json(['success' => true, 'error' => false, 'version_catalogo' => self::CATALOGO,
      'segmentos' => array_map(fn($g) => ['numero' => $g['numero'], 'nombre' => $g['nombre'], 'regla' => $g['regla'], 'estado' => $g['estado'], 'falta' => $g['falta'] ?? null], $grupos),
      'opciones' => ['barrios' => $opciones($d['barrios']), 'rutas' => $opciones($d['rutas']), 'relacion' => $opciones(RedReferidos::RELACIONES), 'linea' => $opciones(self::LINEAS), 'tipos' => $opciones(array_combine($d['tipos'], $d['tipos'])), 'destinaciones' => $opciones(self::DESTINACIONES), 'estratos' => $opciones(self::ESTRATOS),
        'valor_de' => $opciones(self::VALORES), 'recencia' => array_map(fn($n) => ['valor' => (string) $n, 'nombre' => "En los últimos {$n} días"], self::RECENCIAS), 'historial' => $opciones(self::HISTORIAL), 'periodo' => $opciones(self::PERIODOS), 'finalidad' => $opciones(PermisosContacto::FINALIDADES), 'canal' => $opciones(self::CANALES)]]);
  }

  /** GET reportes/mercadeo/red-referidos/segmentos/consulta */
  public static function consulta(): void
  {
    $exacto = self::exige();
    $db = db();
    $d = self::directorio($db);
    $version = trim((string) param('version_catalogo', ''));
    if ($version !== '' && $version !== (string) self::CATALOGO) json(['success' => false, 'error' => true, 'message' => 'La regla se guardó con otra versión del catálogo: revísala y guárdala de nuevo.'], 409);
    $claves = ['segmentos', 'barrios', 'rutas', 'edificio', 'relacion', 'linea', 'tipos', 'destinaciones', 'estratos', 'area_min', 'area_max', 'valor_de', 'valor_min', 'valor_max', 'recencia', 'historial', 'periodo', 'finalidad', 'canal'];
    $pedido = [];
    foreach ($claves as $k) $pedido[$k] = param($k, '');
    [$r, $error] = self::regla($pedido, $d['barrios'], $d['rutas'], $d['tipos']);
    if ($error !== null) json(['success' => false, 'error' => true, 'message' => $error], 400);
    RespuestaCache::servir(self::RUTA . 'consulta' . ($exacto ? '|sesion' : ''), false);
    if (preg_match('/^(\d+)M$/i', (string) ini_get('memory_limit'), $m) && (int) $m[1] < 512) @ini_set('memory_limit', '512M');
    $corte = time();
    $t = RedReferidos::cargar($db);
    $x = RedReferidos::armar($t, $corte);
    $contacto = PermisosContacto::leer($db);
    $fecha = fn(?int $ts) => $ts === null ? null : (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('America/Bogota'))->format('Y-m-d');
    json(['success' => true, 'error' => false, 'version_catalogo' => self::CATALOGO, 'corte' => $fecha($corte), 'generado_en' => DemandaArriendo::iso($corte), 'nuevos_desde' => $fecha(self::desde($r['periodo'], $corte)), 'regla' => $r]
      + self::consultar($x, $r, $contacto, $d['ruta_de'], $corte, $exacto)
      + ['cobertura_por_fuente' => RedReferidos::cobertura($t, $x, $contacto, $corte, $fecha), 'notas' => [
        'Los grupos se unen; las demás condiciones se cumplen todas, y las del inmueble y el barrio en un mismo vínculo.',
        'No es una lista de envío: habilitados_unicos dice a cuántas se les podría escribir hoy, y se vuelve a comprobar antes de cada envío.',
        'null: son menos de ' . ClubPphFicha::MINIMO . ' personas o ninguna fuente lo guarda (falta lo dice).',
      ]]);
  }
}
