<?php
// OfertaCobertura.php - Cobertura histórica de la oferta al corte: qué inmuebles estaban publicados (o arrendados) en una
// fecha, por barrio, tipo y modalidad, aunque después se hayan retirado o republicado. Solo lectura.
//
//   GET reportes/oferta/cobertura
//
// reportes/oferta cuenta lo que HOY está en estado Público y se publicó antes del corte: un inmueble retirado en
// diciembre no aparece en noviembre y uno republicado después del corte tampoco. Aquí se reconstruyen los intervalos de
// publicación de cada inmueble con:
//   - inmuebles.fecha_publicacion (la última publicación: el panel la sobrescribe al republicar),
//   - historial del inmueble: Publicado, Despublicado, Cambio de estado ("…" → "Estado") y Vendido,
//   - despublicaciones (fecha y estado del retiro),
// y la ocupación con los contratos de arrendamiento (fecha del contrato, de entrega y de recibo, por separado).
// Lo que no se puede reconstruir sale como «incierto», nunca como cero; la respuesta dice desde cuándo hay historial.
//
// Identificadores de inmueble seudonimizados (HMAC con la clave del servidor). Sin direcciones, propietarios ni
// arrendatarios. El código comercial (promocion.codigo) solo sale para gerencia: el token de servidor o la sesión de un
// administrador.
//
// promocion y fecha_validacion son el plazo oficial de actualización del panel comercial (PlazosActualizacion): qué día
// vence cada inmueble publicado y si hoy se puede cotizar.

require_once __DIR__ . '/DemandaArriendo.php';
require_once __DIR__ . '/PlazosActualizacion.php';
require_once __DIR__ . '/PromocionInmueble.php';
require_once __DIR__ . '/DatosPorTipo.php';

class OfertaCobertura
{
  const VERSION = 2;
  const ZONA = 'America/Bogota';
  const PUBLICOS = ['publico', 'publicado'];
  // Nombres que se escriben distinto y son el mismo barrio (los mismos de cartera, DistrictCoverage::key).
  const EQUIVALENCIAS = ['castillo grande' => 'castillogrande', 'boca grande' => 'bocagrande'];
  // Un retiro registrado dos veces (despublicaciones e historial) a menos de esto, sin publicación entre ellos, es uno.
  const DIAS_MISMO_RETIRO = 2;
  // Un contrato en estos estados no ocupó el inmueble.
  const CONTRATO_SIN_EFECTO = ['desistido', 'anulado', 'cancelado', 'rechazado'];
  // Ocupación del mapa del panel comercial (PropertyMapService / commercial-property-map.js).
  const MAPA_Z = 1.6449;     // 90 % de confianza
  const MAPA_ERROR = 0.20;   // margen de error
  // Marcas de destacado de la ficha (CommercialPropertiesRepository::PORTALS del panel comercial).
  const DESTACADOS = ['mercado_libre_destacado', 'proppit_promocionado', 'ciencuadras_ascendido', 'ciencuadras_destacado', 'finca_raiz_silver', 'finca_raiz_gold', 'finca_raiz_black'];

  // ======================================================================
  //  Ruta
  // ======================================================================

  /** GET reportes/oferta/cobertura */
  public static function cobertura()
  {
    $db = db();
    $ahora = time();
    $corte = self::corteParam($ahora);
    $desde = self::desdeParam($corte);
    $modalidades = self::lista(param('tipo_negocio', ''));
    $modos = array_values(array_filter(array_map([self::class, 'modalidad'], $modalidades)));
    if ($modalidades && count($modos) !== count($modalidades)) {
      json(['success' => false, 'error' => true, 'message' => 'tipo_negocio: Arriendo, Venta o Arriendo/Venta (lista separada por comas).'], 400);
    }
    $tipo = trim((string) param('tipo_inmueble', ''));
    $barrios = array_map([self::class, 'claveBarrio'], self::lista(param('barrio', '')));
    $conInmuebles = (string) param('incluir_inmuebles', '0') === '1';

    $datos = self::cargar($db, $desde, $corte);
    $filtrados = array_values(array_filter($datos['inmuebles'], function ($i) use ($modos, $tipo, $barrios) {
      if ($modos && !in_array($i['modalidad'], $modos, true)) return false;
      if ($tipo !== '' && DemandaArriendo::clave((string) $i['tipo']) !== DemandaArriendo::clave($tipo)) return false;
      if ($barrios && !in_array($i['clave_barrio'], $barrios, true)) return false;
      return true;
    }));
    $ids = self::idsCatalogo($db);
    $agregado = self::agregar($filtrados, $ids, $corte);
    if ($conInmuebles) $filtrados = DatosPorTipo::completar($db, PromocionInmueble::completar($db, $filtrados, $desde, $corte));
    $conCodigo = self::puedeVerCodigo();
    $lista = $conInmuebles ? array_map(fn($i) => self::publico($i, $conCodigo), $filtrados) : null;
    $resp = [
      'success' => true,
      'version' => self::VERSION,
      'generado' => DemandaArriendo::iso($ahora),
      'corte' => ['id' => $lista !== null ? CifrasPropietario::idCorte(DemandaArriendo::iso($corte), $lista) : null, 'fecha' => DemandaArriendo::iso($corte), 'generado_en' => DemandaArriendo::iso($ahora), 'zona_horaria' => self::ZONA, 'extraccion' => DemandaArriendo::iso($ahora), 'ventana_desde' => DemandaArriendo::iso($desde),
        'nota' => 'Disponibilidad al instante del corte. Días publicados y consultas: dentro de la ventana (por defecto, el mes del corte).'],
      'filters' => ['tipo_negocio' => $modos ?: null, 'tipo_inmueble' => $tipo !== '' ? $tipo : null, 'barrio' => $barrios ?: null],
      'cobertura_historica' => self::coberturaHistorica($datos['historial_desde'], $corte),
      'totales' => $agregado['totales'],
      'conciliacion_oferta' => $agregado['conciliacion_oferta'],
      'actualizacion' => self::resumenActualizacion($filtrados, $datos['plazos'], $ahora, $conCodigo),
      'terrenos' => $conInmuebles ? DatosPorTipo::resumen($filtrados) : null,
      'por_barrio' => $agregado['por_barrio'],
      'inmuebles' => $lista,
      'meta' => self::meta(),
    ];
    json($resp);
  }

  // ======================================================================
  //  Carga (base de datos)
  // ======================================================================

  /**
   * Inmuebles con sus intervalos, situación al corte, contrato vigente, días publicados y consultas en [desde, corte].
   * Un código con dos fichas sale una sola vez (fichaVigente); repetidas dice cuántas fichas públicas tiene.
   * @return array{inmuebles: array, historial_desde: array, plazos: array}
   */
  public static function cargar(mysqli $db, int $desde, int $corte, bool $conConsultas = true): array
  {
    $p = DB_PREFIX;
    $inm = "{$p}jet_cct_inmuebles";
    $cols = self::columnas($db, $inm);
    $o = fn(string $c) => isset($cols[$c]) ? "`{$c}`" : "NULL AS `{$c}`";
    // El ascensor o la entrada de camiones marcados en las características son un sí; no marcarlos no es un no.
    $marcas = array_filter(['interiores', 'exteriores', 'zonas_sociales'], fn($c) => isset($cols[$c]));
    $marca = fn(string $texto) => $marcas ? '(CONCAT(' . implode(', ', array_map(fn($c) => "COALESCE(`{$c}`, '')", $marcas)) . ") LIKE '%{$texto}%')" : '0';
    $filas = self::q($db, "SELECT _ID, TRIM(CAST(codigo AS CHAR)) AS codigo, estado, fecha_publicacion, tipo_inmueble, tipo_negocio, barrio,
        precio_arriendo, precio_venta, precio_admin, {$o('area_construida')}, {$o('area_privada')}, {$o('habitaciones')}, {$o('estrato')}, {$o('ruta')},
        {$o('fecha_actualizacion')}, {$o('cct_modified')}, {$o('cct_created')}, {$o('banos')}, {$o('parqueadero')}, {$o('parqueaderos')},
        {$o('amoblado')}, {$o('destinacion')}, {$o('id_funcionario')}, {$o('area_terreno')}, {$marca('scensor')} AS ascensor_ficha, {$marca('cceso para ')} AS carga_ficha, " . implode(', ', array_map($o, self::DESTACADOS)) . "
      FROM {$inm} WHERE TRIM(COALESCE(codigo, '')) <> '' AND TRIM(COALESCE(tipo_negocio, '')) <> ''");
    $filas = self::fichaVigente($filas);
    $plazos = PlazosActualizacion::leer($db);
    $ahora = time();

    $eventos = [];
    $desdeHist = ['despublicaciones' => null, 'historial_del_inmueble' => null, 'contratos' => null];
    $min = function (string $k, ?int $ts) use (&$desdeHist) { if ($ts !== null) $desdeHist[$k] = $desdeHist[$k] === null ? $ts : min($desdeHist[$k], $ts); };
    $des = "{$p}jet_cct_despublicaciones";
    if (self::existe($db, $des)) {
      foreach (self::q($db, "SELECT TRIM(CAST(id_inmueble AS CHAR)) AS codigo, fecha, cct_created, estado FROM {$des}") as $r) {
        $ts = DemandaArriendo::ts($r['fecha']) ?? DemandaArriendo::ts($r['cct_created']);
        if ($ts === null) continue;
        $min('despublicaciones', $ts);
        $eventos[$r['codigo']][] = ['ts' => $ts, 'tipo' => 'retiro', 'motivo' => trim((string) $r['estado']) ?: null, 'fuente' => 'despublicaciones'];
      }
    }
    $his = "{$p}jet_cct_historial_del_inmueble";
    if (self::existe($db, $his)) {
      foreach (self::q($db, "SELECT TRIM(CAST(id_inmueble AS CHAR)) AS codigo, fecha, cct_created, tipo_reporte, LEFT(COALESCE(observacion, ''), 200) AS obs
        FROM {$his} WHERE tipo_reporte IN ('Publicado', 'Publicado nuevamente', 'Despublicado', 'Cambio de estado', 'Vendido')") as $r) {
        $ts = DemandaArriendo::ts($r['fecha']) ?? DemandaArriendo::ts($r['cct_created']);
        $e = self::eventoHistorial((string) $r['tipo_reporte'], (string) $r['obs']);
        if ($ts === null || $e === null) continue;
        $min('historial_del_inmueble', $ts);
        $eventos[$r['codigo']][] = ['ts' => $ts, 'fuente' => 'historial_del_inmueble'] + $e;
      }
    }
    $contratos = [];
    $con = "{$p}jet_cct_contratos_arrendamiento";
    if (self::existe($db, $con)) {
      foreach (self::q($db, "SELECT _ID, TRIM(CAST(id_inmueble AS CHAR)) AS codigo, fecha, inicio_contrato, fin_contrato, fecha_entrega, fecha_recibo, estado
        FROM {$con} WHERE TRIM(COALESCE(id_inmueble, '')) <> ''") as $r) {
        $c = ['id' => (int) $r['_ID'], 'fecha' => DemandaArriendo::ts($r['fecha']), 'inicio' => DemandaArriendo::ts($r['inicio_contrato']),
          'fin' => DemandaArriendo::ts($r['fin_contrato']), 'entrega' => DemandaArriendo::ts($r['fecha_entrega']), 'recibo' => DemandaArriendo::ts($r['fecha_recibo']),
          'estado' => trim((string) $r['estado'])];
        $min('contratos', $c['entrega']);
        $contratos[$r['codigo']][] = $c;
      }
    }
    $consultas = $conConsultas ? self::consultas($db, $desde, $corte) : [];

    $out = [];
    foreach ($filas as $r) {
      $codigo = (string) $r['codigo'];
      $modalidad = self::modalidad($r['tipo_negocio']);
      if ($modalidad === null) continue;
      $intervalos = self::intervalos(DemandaArriendo::ts($r['fecha_publicacion']), $eventos[$codigo] ?? [], (string) $r['estado']);
      $situacion = self::alCorte($intervalos, $corte);
      $contrato = $modalidad !== 'venta' ? self::contratoAlCorte($contratos[$codigo] ?? [], $corte) : null;
      $dias = self::diasPublicado($intervalos, $desde, $corte);
      $fechas = ['fecha_actualizacion' => DemandaArriendo::ts($r['fecha_actualizacion'] ?? null), 'fecha_publicacion' => DemandaArriendo::ts($r['fecha_publicacion']),
        'modificado' => DemandaArriendo::ts($r['cct_modified'] ?? null), 'creado' => DemandaArriendo::ts($r['cct_created'] ?? null)];
      $out[] = [
        'codigo' => $codigo,
        'ref' => self::ref($codigo),
        'barrio' => trim((string) $r['barrio']) ?: null,
        'clave_barrio' => self::claveBarrio((string) $r['barrio']) ?: 'sin barrio',
        'tipo' => trim((string) $r['tipo_inmueble']) ?: null,
        'modalidad' => $modalidad,
        'estado_actual' => trim((string) $r['estado']) ?: null,
        'publico_hoy' => self::esPublico((string) $r['estado']),
        'fecha_publicacion' => DemandaArriendo::ts($r['fecha_publicacion']),
        'intervalos' => $intervalos,
        'situacion' => $situacion,
        'contrato' => $contrato,
        'contratos' => $modalidad !== 'venta' ? ($contratos[$codigo] ?? []) : [],
        'canon' => $modalidad !== 'venta' ? self::numero($r['precio_arriendo']) : null,
        'precio_venta' => $modalidad !== 'arriendo' ? self::numero($r['precio_venta']) : null,
        'administracion' => self::numero($r['precio_admin']),
        'area' => self::area($r['area_privada'] ?? null) ?? self::area($r['area_construida'] ?? null),
        'habitaciones' => ctype_digit(trim((string) ($r['habitaciones'] ?? ''))) ? (int) trim((string) $r['habitaciones']) : null,
        'estrato' => trim((string) ($r['estrato'] ?? '')) ?: null,
        'ruta' => trim((string) ($r['ruta'] ?? '')) ?: null,
        'area_privada' => self::area($r['area_privada'] ?? null),
        'ficha_actualizada' => max($fechas['fecha_actualizacion'] ?? 0, $fechas['modificado'] ?? 0) ?: null,
        'banos' => self::entero($r['banos'] ?? null),
        'parqueaderos' => self::parqueaderos($r['parqueadero'] ?? null, $r['parqueaderos'] ?? null),
        'amoblado' => self::siNo($r['amoblado'] ?? null),
        'destinacion' => trim((string) ($r['destinacion'] ?? '')) ?: null,
        'area_terreno' => $r['area_terreno'] ?? null,
        'ascensor_ficha' => (int) ($r['ascensor_ficha'] ?? 0) === 1,
        'carga_ficha' => (int) ($r['carga_ficha'] ?? 0) === 1,
        'validacion' => self::esPublico((string) $r['estado']) ? PlazosActualizacion::estado($r['tipo_negocio'], $fechas, $plazos, $ahora) : null,
        'id_funcionario' => trim((string) ($r['id_funcionario'] ?? '')),
        'destacados' => count(array_filter(self::DESTACADOS, fn($c) => self::siNo($r[$c] ?? null) === 'Si')),
        'repetidas' => (int) $r['fichas'],
        'dias_publicado' => $dias,
        'consultas' => $consultas[$codigo] ?? ['unicas' => 0, 'tareas' => 0, 'por_canal' => []],
      ];
    }
    return ['inmuebles' => $out, 'historial_desde' => $desdeHist, 'plazos' => $plazos];
  }

  /** Consultas por anuncio (tareas de Arriendo o Venta con id_inmueble) creadas en [desde, hasta]: únicas por contacto. */
  private static function consultas(mysqli $db, int $desde, int $hasta): array
  {
    $fecha = ReporteTickets::fechaSql('t.fecha');
    $out = [];
    $vistos = [];
    foreach (self::q($db, "SELECT TRIM(CAST(t.id_inmueble AS CHAR)) AS codigo, t._ID, t.medio, t.celular_solicitante, t.celular_wsp, t.id_cliente, t.correo_solicitante
      FROM " . DB_PREFIX . "jet_cct_tickets t
      WHERE TRIM(COALESCE(t.id_inmueble, '')) NOT IN ('', '0')
        AND UPPER(TRIM(COALESCE(t.tema_ayuda, ''))) IN ('ARRIENDO', 'VENTA')
        AND {$fecha} BETWEEN '" . date('Y-m-d H:i:s', $desde) . "' AND '" . date('Y-m-d H:i:s', $hasta) . "'") as $r) {
      $c = (string) $r['codigo'];
      $out[$c] = $out[$c] ?? ['unicas' => 0, 'tareas' => 0, 'por_canal' => []];
      $out[$c]['tareas']++;
      $clave = DemandaArriendo::claveContacto($r) ?? ('tarea:' . $r['_ID']);
      if (!isset($vistos[$c][$clave])) {
        $vistos[$c][$clave] = true;
        $out[$c]['unicas']++;
        $canal = trim((string) $r['medio']) ?: 'Sin canal';
        $out[$c]['por_canal'][$canal] = ($out[$c]['por_canal'][$canal] ?? 0) + 1;
      }
    }
    return $out;
  }

  /** Barrios del catálogo: clave => [_ID, …] (para identificar el barrio). */
  public static function idsCatalogo(mysqli $db): array
  {
    $t = DB_PREFIX . 'jet_cct_barrios';
    if (!self::existe($db, $t)) return [];
    $out = [];
    foreach (self::q($db, "SELECT _ID, barrio FROM {$t} WHERE TRIM(COALESCE(barrio, '')) <> '' ORDER BY _ID") as $r) {
      $out[self::claveBarrio((string) $r['barrio'])][] = (int) $r['_ID'];
    }
    return $out;
  }

  // ======================================================================
  //  Reglas (sin base de datos; tests/OfertaCoberturaTest.php)
  // ======================================================================

  /**
   * Una fila por código. Si un código quedó con dos fichas (107370 tenía dos públicas en diciembre de 2026), vale la
   * pública y, entre iguales, la editada más recientemente: la que usa el panel. fichas = cuántas
   * fichas públicas tiene (mínimo 1).
   */
  public static function fichaVigente(array $filas): array
  {
    $por = [];
    foreach ($filas as $f) $por[(string) $f['codigo']][] = $f;
    $out = [];
    foreach ($por as $grupo) {
      $orden = fn($f) => [self::esPublico((string) $f['estado']) ? 1 : 0, max(DemandaArriendo::ts($f['cct_modified'] ?? null) ?? 0, DemandaArriendo::ts($f['fecha_actualizacion'] ?? null) ?? 0), (int) ($f['_ID'] ?? 0)];
      usort($grupo, fn($a, $b) => $orden($b) <=> $orden($a));
      $out[] = ['fichas' => max(1, count(array_filter($grupo, fn($f) => self::esPublico((string) $f['estado']))))] + $grupo[0];
    }
    return $out;
  }

  /**
   * Públicos de hoy por estado de actualización y modalidad, para cuadrar con Inmuebles › Actualizaciones del panel (mismo
   * momento de extracción, no el corte). El panel cuenta fichas; aquí se cuenta cada código una vez.
   */
  public static function resumenActualizacion(array $inmuebles, array $plazos, int $ahora, bool $conCodigo): array
  {
    $vacio = ['publicos' => 0, 'al_dia' => 0, 'alerta' => 0, 'vencido' => 0];
    $tot = $vacio;
    $por = ['arriendo' => $vacio, 'mixta' => $vacio, 'venta' => $vacio];
    $sobran = 0;
    $repetidos = [];
    foreach ($inmuebles as $i) {
      if (!$i['publico_hoy'] || empty($i['validacion'])) continue;
      foreach (['publicos', $i['validacion']['estado']] as $k) { $tot[$k]++; $por[$i['modalidad']][$k]++; }
      if (($i['repetidas'] ?? 1) > 1) { $sobran += $i['repetidas'] - 1; $repetidos[] = $conCodigo ? $i['codigo'] : $i['ref']; }
    }
    return ['al' => DemandaArriendo::iso($ahora)] + $tot + ['fichas_del_panel' => $tot['publicos'] + $sobran, 'codigos_con_varias_fichas' => $repetidos,
      'por_modalidad' => $por, 'plazos_dias' => ['arriendo' => $plazos['arriendo'], 'venta' => $plazos['venta'], 'mixta' => $plazos['arriendo_venta']],
      'nota' => 'Estado al momento de la extracción, no al corte. Los plazos son los de Configuración › Inmuebles › Actualizaciones del panel comercial. '
        . 'fichas_del_panel suma las fichas repetidas de un mismo código, como las cuenta el panel.'];
  }

  /** Clave de un barrio: minúsculas, sin tildes, espacios simples y equivalencias conocidas. */
  public static function claveBarrio(string $nombre): string
  {
    $s = DemandaArriendo::clave(strip_tags($nombre));
    return self::EQUIVALENCIAS[$s] ?? $s;
  }

  /** Modalidad de un tipo de negocio: arriendo, venta o mixta (Arriendo/Venta cuenta una sola vez). null si no es ninguno. */
  public static function modalidad($tipoNegocio): ?string
  {
    $k = DemandaArriendo::clave((string) $tipoNegocio);
    $arr = strpos($k, 'arriendo') !== false;
    $ven = strpos($k, 'venta') !== false;
    if ($arr && $ven) return 'mixta';
    if ($k === 'mixta') return 'mixta';
    if ($arr) return 'arriendo';
    if ($ven) return 'venta';
    return null;
  }

  public static function esPublico(string $estado): bool
  {
    return in_array(DemandaArriendo::clave($estado), self::PUBLICOS, true);
  }

  /** Evento de publicación o retiro de una fila del historial del inmueble, o null. */
  public static function eventoHistorial(string $tipoReporte, string $observacion): ?array
  {
    $t = DemandaArriendo::clave($tipoReporte);
    if ($t === 'publicado' || $t === 'publicado nuevamente') return ['tipo' => 'publicacion', 'motivo' => null];
    if ($t === 'vendido') return ['tipo' => 'retiro', 'motivo' => 'Vendido'];
    if ($t === 'despublicado') {
      return ['tipo' => 'retiro', 'motivo' => preg_match('/despublicado como ([^.]+)\./u', $observacion, $m) ? trim($m[1]) : null];
    }
    if ($t === 'cambio de estado' && preg_match('/→\s*"([^"]*)"/u', $observacion, $m)) {
      return self::esPublico($m[1]) ? ['tipo' => 'publicacion', 'motivo' => null] : ['tipo' => 'retiro', 'motivo' => trim($m[1]) ?: null];
    }
    return null;
  }

  /**
   * Intervalos de publicación. $eventos: [['ts', 'tipo' => publicacion|retiro, 'motivo', 'fuente']]. Cada intervalo:
   * inicio (null = desconocido), fin (null = sigue o sin fecha), origen_inicio, origen_fin, motivo_fin, vigente,
   * fin_desconocido. Un retiro sin publicación conocida antes abre un intervalo de inicio desconocido.
   */
  public static function intervalos(?int $fechaPublicacion, array $eventos, string $estadoActual): array
  {
    if ($fechaPublicacion !== null) $eventos[] = ['ts' => $fechaPublicacion, 'tipo' => 'publicacion', 'motivo' => null, 'fuente' => 'inmuebles.fecha_publicacion'];
    usort($eventos, fn($a, $b) => [$a['ts'], $a['tipo'] === 'publicacion' ? 0 : 1] <=> [$b['ts'], $b['tipo'] === 'publicacion' ? 0 : 1]);
    $out = [];
    $abierto = null;
    $ultimoRetiro = null;
    foreach ($eventos as $e) {
      if ($e['tipo'] === 'publicacion') {
        if ($abierto === null) $abierto = ['inicio' => $e['ts'], 'origen_inicio' => $e['fuente']];
        continue;
      }
      if ($abierto !== null) {
        $out[] = $abierto + ['fin' => $e['ts'], 'origen_fin' => $e['fuente'], 'motivo_fin' => $e['motivo'], 'vigente' => false, 'fin_desconocido' => false];
        $abierto = null;
        $ultimoRetiro = count($out) - 1;
        continue;
      }
      if ($ultimoRetiro !== null && $e['ts'] - $out[$ultimoRetiro]['fin'] <= self::DIAS_MISMO_RETIRO * 86400) {
        if ($out[$ultimoRetiro]['motivo_fin'] === null) $out[$ultimoRetiro]['motivo_fin'] = $e['motivo'];
        continue; // el mismo retiro registrado en otra tabla
      }
      $out[] = ['inicio' => null, 'origen_inicio' => null, 'fin' => $e['ts'], 'origen_fin' => $e['fuente'], 'motivo_fin' => $e['motivo'],
        'vigente' => false, 'fin_desconocido' => false];
      $ultimoRetiro = count($out) - 1;
    }
    $publico = self::esPublico($estadoActual);
    if ($abierto !== null) {
      $out[] = $abierto + ['fin' => null, 'origen_fin' => null, 'motivo_fin' => $publico ? null : ($estadoActual !== '' ? $estadoActual : null),
        'vigente' => $publico, 'fin_desconocido' => !$publico];
    } elseif ($publico && (!$out || $out[count($out) - 1]['fin'] !== null)) {
      // Público hoy sin fecha de publicación posterior al último retiro: publicado en una fecha desconocida.
      $out[] = ['inicio' => null, 'origen_inicio' => null, 'fin' => null, 'origen_fin' => null, 'motivo_fin' => null, 'vigente' => true, 'fin_desconocido' => false,
        'despues_de' => $out ? $out[count($out) - 1]['fin'] : null];
    }
    return $out;
  }

  /** ¿Publicado al corte? disponible, incierto (falta una fecha para saberlo) o no. */
  public static function alCorte(array $intervalos, int $corte): string
  {
    $mejor = 'no';
    foreach ($intervalos as $i) {
      $inicio = $i['inicio'];
      $fin = $i['fin'];
      if ($inicio !== null && $inicio > $corte) continue;
      if ($fin !== null && $fin <= $corte) continue;
      if (isset($i['despues_de']) && $i['despues_de'] !== null && $i['despues_de'] >= $corte) continue;
      $seguro = $inicio !== null && ($fin !== null || $i['vigente']);
      if ($seguro) return 'disponible';
      $mejor = 'incierto';
    }
    return $mejor;
  }

  /** Contrato que ocupaba el inmueble al corte: entregado antes y no recibido todavía. null si ninguno. */
  public static function contratoAlCorte(array $contratos, int $corte): ?array
  {
    $elegido = null;
    foreach ($contratos as $c) {
      $estado = DemandaArriendo::clave((string) ($c['estado'] ?? ''));
      foreach (self::CONTRATO_SIN_EFECTO as $x) if (strpos($estado, $x) === 0) continue 2;
      if ($c['entrega'] === null || $c['entrega'] > $corte) continue;
      if ($c['recibo'] !== null && $c['recibo'] <= $corte) continue;
      if ($elegido === null || $c['entrega'] > $elegido['entrega']) $elegido = $c;
    }
    return $elegido;
  }

  /** Días publicados dentro de [desde, hasta] con los intervalos de fechas conocidas; incierto si alguno no las tiene (cota inferior). */
  public static function diasPublicado(array $intervalos, int $desde, int $hasta): array
  {
    $seg = 0;
    $incierto = false;
    foreach ($intervalos as $i) {
      $fin = $i['fin'] ?? ($i['vigente'] ? $hasta : null);
      if ($i['inicio'] === null || $fin === null) {
        if (($i['fin'] === null || $i['fin'] > $desde) && ($i['inicio'] === null || $i['inicio'] < $hasta)) $incierto = true;
        continue;
      }
      $a = max($i['inicio'], $desde);
      $b = min($fin, $hasta);
      if ($b > $a) $seg += $b - $a;
    }
    // Con un intervalo sin fechas, los días conocidos son una cota inferior; si no hay ninguno, null (nunca cero).
    return ['dias' => $incierto && $seg === 0 ? null : round($seg / 86400, 1), 'incierto' => $incierto];
  }

  /** Ocupación del mapa: arrendados / (publicados de arriendo o mixtos no arrendados + arrendados) × 100. */
  public static function ocupacion(int $publicados, int $arrendados): ?float
  {
    $total = $publicados + $arrendados;
    return $total > 0 ? round($arrendados / $total * 100, 1) : null;
  }

  /**
   * Muestra mínima del mapa para un barrio de N viviendas (proporción desconocida: p = 0,5, la de mayor varianza):
   * n = ⌈N·z²·0,25 / (e²·(N−1) + z²·0,25)⌉. Con z = 1,6449 (90 %) y e = 20 %, 2.085 viviendas piden 17 inmuebles.
   */
  public static function muestraMinima(int $viviendas, float $z = self::MAPA_Z, float $error = self::MAPA_ERROR): int
  {
    if ($viviendas <= 0) return 0;
    return (int) ceil($viviendas * $z * $z * 0.25 / ($error * $error * ($viviendas - 1) + $z * $z * 0.25));
  }

  /** Totales, conciliación con reportes/oferta y por barrio (un inmueble mixto cuenta una vez, en mixta). */
  public static function agregar(array $inmuebles, array $idsCatalogo, int $corte): array
  {
    $vacio = fn() => ['publicados' => ['arriendo' => 0, 'mixta' => 0, 'venta' => 0, 'total' => 0], 'inciertos' => 0, 'arrendados' => 0,
      'retirados_despues_del_corte' => 0, 'republicados_despues_del_corte' => 0, 'consultas_unicas' => 0, '_canon' => [], '_admin' => [], '_area' => [], '_dias' => [],
      'dias_inciertos' => 0, 'por_tipo' => []];
    $tot = $vacio();
    $por = [];
    $nombres = [];
    $oferta = 0;
    foreach ($inmuebles as $i) {
      $k = $i['clave_barrio'];
      $nombres[$k] = $nombres[$k] ?? ($i['barrio'] ?? 'Sin barrio');
      $por[$k] = $por[$k] ?? $vacio();
      $disp = $i['situacion'] === 'disponible';
      $arrendado = $i['contrato'] !== null;
      // Lo que devolvería reportes/oferta con year=all y este corte: público hoy y publicado (última vez) antes del corte.
      $enOferta = $i['publico_hoy'] && $i['fecha_publicacion'] !== null && $i['fecha_publicacion'] <= $corte;
      if ($enOferta) $oferta++;
      foreach ([&$por[$k], &$tot] as &$a) {
        if ($disp && !($arrendado && $i['modalidad'] === 'arriendo')) {
          $a['publicados'][$i['modalidad']]++;
          $a['publicados']['total']++;
          $t = $i['tipo'] ?? 'Sin tipo';
          $a['por_tipo'][$t] = ($a['por_tipo'][$t] ?? 0) + 1;
          if (!$i['publico_hoy']) $a['retirados_despues_del_corte']++;
          elseif ($i['fecha_publicacion'] !== null && $i['fecha_publicacion'] > $corte) $a['republicados_despues_del_corte']++;
          if ($i['canon'] !== null) $a['_canon'][] = $i['canon'];
          if ($i['administracion'] !== null) $a['_admin'][] = $i['administracion'];
          if ($i['area'] !== null) $a['_area'][] = $i['area'];
        }
        if ($i['situacion'] === 'incierto') $a['inciertos']++;
        if ($arrendado) $a['arrendados']++;
        if ($i['dias_publicado']['dias'] > 0) $a['_dias'][] = $i['dias_publicado']['dias'];
        if ($i['dias_publicado']['incierto']) $a['dias_inciertos']++;
        $a['consultas_unicas'] += $i['consultas']['unicas'];
      }
      unset($a);
    }
    $fin = function (array $a) {
      $a['ocupacion_pct'] = self::ocupacion($a['publicados']['arriendo'] + $a['publicados']['mixta'], $a['arrendados']);
      foreach (['canon' => '_canon', 'administracion' => '_admin', 'area_m2' => '_area', 'dias_publicado' => '_dias'] as $k => $src) {
        $a[$k] = ['mediana' => DemandaArriendo::percentil($a[$src], 0.5), 'con_dato' => count($a[$src])];
        unset($a[$src]);
      }
      arsort($a['por_tipo']);
      return $a;
    };
    $lista = [];
    foreach ($por as $k => $a) {
      $lista[] = ['barrio' => $nombres[$k], 'clave' => $k, 'barrio_ids' => $idsCatalogo[$k] ?? [], 'en_catalogo' => isset($idsCatalogo[$k])] + $fin($a);
    }
    usort($lista, fn($a, $b) => [$b['publicados']['total'], $b['arrendados'], $a['clave']] <=> [$a['publicados']['total'], $a['arrendados'], $b['clave']]);
    $totales = $fin($tot);
    return [
      'totales' => $totales,
      'conciliacion_oferta' => [
        'reportes_oferta' => $oferta,
        'cobertura' => $totales['publicados']['total'],
        'retirados_despues_del_corte' => $totales['retirados_despues_del_corte'],
        'republicados_despues_del_corte' => $totales['republicados_despues_del_corte'],
        'nota' => 'reportes_oferta: lo que devuelve reportes/oferta con year=all y este corte (público hoy y publicado antes del corte). '
          . 'La cobertura suma los retirados después del corte y los republicados después del corte que estaban publicados en esa fecha, '
          . 'y descuenta los de arriendo arrendados al corte. La diferencia cambia con la fecha de extracción.',
      ],
      'por_barrio' => $lista,
    ];
  }

  /** Lo que sale de un inmueble; su código, solo si $conCodigo. */
  public static function publico(array $i, bool $conCodigo = false): array
  {
    $v = $i['validacion'] ?? null;
    $dia = fn($ts) => $ts !== null ? substr(DemandaArriendo::iso((int) $ts), 0, 10) : null;
    $iso = fn($ts) => $ts !== null ? DemandaArriendo::iso((int) $ts) : null;
    return [
      'ref' => $i['ref'],
    ] + ($conCodigo ? ['codigo_inmueble' => $i['codigo']] : []) + [
      'barrio' => $i['barrio'], 'clave_barrio' => $i['clave_barrio'], 'tipo' => $i['tipo'], 'modalidad' => $i['modalidad'],
      'situacion_al_corte' => $i['situacion'], 'estado_actual' => $i['estado_actual'],
      'intervalos' => array_map(fn($x) => ['inicio' => $iso($x['inicio']), 'fin' => $iso($x['fin']), 'origen_inicio' => $x['origen_inicio'],
        'origen_fin' => $x['origen_fin'], 'motivo_fin' => $x['motivo_fin'], 'vigente' => $x['vigente'], 'fin_desconocido' => $x['fin_desconocido']], $i['intervalos']),
      'contrato_al_corte' => $i['contrato'] ? ['fecha_contrato' => $iso($i['contrato']['fecha']), 'fecha_entrega' => $iso($i['contrato']['entrega']),
        'inicio' => $iso($i['contrato']['inicio']), 'fin' => $iso($i['contrato']['fin'])] : null,
      'canon' => $i['canon'], 'precio_venta' => $i['precio_venta'], 'administracion' => $i['administracion'], 'area_m2' => $i['area'],
      'area_privada_m2' => $i['area_privada'] ?? null, 'estrato' => $i['estrato'] ?? null, 'ruta' => $i['ruta'] ?? null,
      'ficha_actualizada' => $iso($i['ficha_actualizada'] ?? null),
      'fecha_validacion' => $iso($v['validado'] ?? null), 'origen_validacion' => $v['origen'] ?? null,
      'banos' => $i['banos'] ?? null, 'parqueaderos' => $i['parqueaderos'] ?? null, 'amoblado' => $i['amoblado'] ?? null, 'destinacion' => $i['destinacion'] ?? null,
    ] + ($i['datos_tipo'] ?? []) + [
      'promocion' => ($conCodigo ? ['codigo' => $i['codigo']] + (array_key_exists('consultor', $i) ? ['consultor_asignado' => $i['consultor']] : []) : []) + [
        'vence_revision' => $dia($v['vence'] ?? null), 'estado' => $v['estado'] ?? 'no_publico', 'dias_desde_validacion' => $v['dias'] ?? null,
        'cotizable' => $v !== null && $v['estado'] !== 'vencido',
        'motivo_bloqueo' => $v === null ? 'no_publico' : ($v['estado'] === 'vencido' ? 'actualizacion_vencida' : null),
      ] + ($i['ciclo'] ?? []) + (array_key_exists('aviso', $i) ? ['aviso_al_propietario' => $i['aviso'], 'informe_aprobacion' => $i['aprobacion'] ?? null, 'informe_revision' => $i['revision'] ?? null] : []),
      'habitaciones' => $i['habitaciones'], 'dias_publicado' => $i['dias_publicado'], 'consultas' => $i['consultas'],
    ];
  }

  /** Desde cuándo hay historial de cada fuente y si el corte queda cubierto. */
  public static function coberturaHistorica(array $desde, int $corte): array
  {
    $retiros = array_filter([$desde['despublicaciones'] ?? null, $desde['historial_del_inmueble'] ?? null], fn($v) => $v !== null);
    $inicio = $retiros ? min($retiros) : null;
    return [
      'despublicaciones_desde' => $desde['despublicaciones'] ?? null ? DemandaArriendo::iso($desde['despublicaciones']) : null,
      'historial_del_inmueble_desde' => $desde['historial_del_inmueble'] ?? null ? DemandaArriendo::iso($desde['historial_del_inmueble']) : null,
      'contratos_entregados_desde' => $desde['contratos'] ?? null ? DemandaArriendo::iso($desde['contratos']) : null,
      'completa' => $inicio !== null && $corte >= $inicio,
      'sin_datos_antes_de' => $inicio !== null ? DemandaArriendo::iso($inicio) : null,
      'nota' => 'Antes del primer retiro registrado no se sabe qué inmuebles se retiraron: para esos cortes la cobertura es una cota inferior '
        . 'y los inciertos crecen. El panel sobrescribe fecha_publicacion al republicar: una publicación anterior sin registro en el historial queda con inicio desconocido.',
    ];
  }

  public static function meta(): array
  {
    return [
      'situacion' => 'disponible: publicado al corte con fechas conocidas; incierto: falta una fecha para saberlo (inicio o retiro sin registro); no: no estaba publicado.',
      'modalidad' => 'arriendo, venta o mixta (Arriendo/Venta, Arriendo-Venta, Arriendo y Venta): un inmueble mixto cuenta una sola vez.',
      'arrendados' => 'Contrato de arrendamiento entregado antes del corte y no recibido (fecha_entrega ≤ corte < fecha_recibo), sin contar desistidos o anulados. '
        . 'La fecha del contrato (firma) y la de entrega van por separado. Un inmueble solo en arriendo y arrendado no cuenta como publicado; uno mixto sí (se vende arrendado).',
      'ocupacion' => 'La del mapa del panel comercial: arrendados / (publicados de arriendo o mixtos + arrendados) × 100. Muestra mínima por barrio con N viviendas: '
        . 'n = ⌈N·z²·0,25 / (e²·(N−1) + z²·0,25)⌉ (proporción desconocida p = 0,5; z = 1,6449 al 90 %; e = 20 %). Las viviendas son del Censo DANE 2018 '
        . 'en los polígonos MIDAS 2025 del panel: no están en esta respuesta ni se mezclan con la demanda.',
      'consultas' => 'Tareas de Arriendo o Venta con el inmueble (anuncio) creadas en la ventana; únicas = contactos distintos.',
      'actualizacion' => 'fecha_validacion: última actualización del inmueble en el panel o, sin ella, su publicación (origen_validacion). Es distinta de ficha_actualizada, '
        . 'que cambia con cualquier edición. Cuenta cualquier motivo de actualización del panel, también las fotos. '
        . 'promocion.vence_revision: día en que el panel lo da por vencido. estado: al_dia, alerta, vencido o no_publico. Un vencido sigue publicado, pero el panel no deja cotizarlo '
        . '(cotizable = false, motivo_bloqueo = actualizacion_vencida). Todo al momento de la extracción, no al corte.',
      'promocion_ciclo' => 'promocion.desde y hasta: el ciclo de publicación dentro de la ventana pedida. leads: personas distintas que preguntaron por el inmueble (tareas y registros de llamada). '
        . 'toques: conversaciones en que el interesado respondió (tarea, canal y día). cotizaciones: propuestas que le salieron al cliente, una por tarea. visitas: hechas. '
        . 'llamadas: registros, no personas. Un número es completo; si algo quedó en duda es null y calidad dice por qué y cuánto se vio. Ver docs/informe-propietario.md. estudios y ofertas: los de ese inmueble, con sus fechas. retoques: del aviso en fachada. null: no se puede comprobar (no es cero). '
        . 'aviso_al_propietario: último aviso para confirmar los datos; sin nombres, teléfonos ni lo que escribió. informe_aprobacion: si Mercadeo ya aprobó el último informe. informe_revision: cuándo hay que volver a mirar el inmueble y qué se decidió.',
      'caracteristicas' => 'banos, parqueaderos, amoblado (Si o No) y destinacion salen de la ficha de hoy; null = sin dato. parqueaderos es 0 solo si la ficha dice que no tiene.',
      'terreno' => 'Solo lotes, casas lote y fincas. area_terreno_ofrecida_m2 es la porción que corresponde al precio y terreno_validado es true solo si alguien autorizado la comprobó con su documento (fuente_terreno) y desde entonces no cambiaron ni el precio ni el área. '
        . 'terreno.superficie_ficha_m2 es la de la ficha: sirve de pista, nunca activa la validación. alcance_oferta: total, fraccion, conjunto o por_confirmar. base_precio: total_ofrecido, por_m2 (el precio ya es por m²: no dividir otra vez) o por_confirmar. '
        . 'Si arriendo y venta ofrecen porciones distintas, lo común queda sin validar y cada una va en terreno.por_operacion. En un conjunto el total va solo en el lote que lleva el precio; en los demás, conjunto_de. Todo es de hoy, no del corte.',
      'datos_por_tipo' => 'piso, frente_m, altura_m, acceso_carga, ascensor y administracion_incluida: null = no se sabe; false es una respuesta. no_aplica trae el motivo. ascensor y acceso_carga son true también si están marcados en las características.',
      'pendiente' => [
        'impresiones y campaña por inmueble (los portales no las guardan en esta base)',
        'código del polígono del mapa y tipo de territorio (barrio oficial, sector, urbanización) en el catálogo de barrios',
        'viviendas del mapa por barrio (fuente DANE 2018, en el panel comercial)',
      ],
      'privacidad' => 'ref es un seudónimo estable del inmueble. Sin direcciones, propietarios, arrendatarios ni valores del contrato. promocion.codigo (el código comercial) solo sale para gerencia: token de servidor o sesión de administrador.',
    ];
  }

  // ======================================================================
  //  Utilidades
  // ======================================================================

  private static function corteParam(int $ahora): int
  {
    $f = trim((string) param('fecha_corte', ''));
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $f)) return min($ahora, strtotime($f . ' 23:59:59'));
    $y = (int) param('cutoff_year', 0);
    $m = (int) param('cutoff_month', 0);
    if ($y > 0 && $m >= 1 && $m <= 12) return min($ahora, strtotime(sprintf('%04d-%02d-01 00:00:00', $y, $m) . ' +1 month') - 1);
    return $ahora;
  }

  private static function desdeParam(int $corte): int
  {
    $f = trim((string) param('desde', ''));
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $f)) return min($corte, strtotime($f . ' 00:00:00'));
    return strtotime(date('Y-m-01 00:00:00', $corte));
  }

  /** Seudónimo estable de un inmueble (el mismo en cobertura y en portales). */
  public static function ref(string $codigo): string
  {
    return 'i_' . substr(hash_hmac('sha256', 'inmueble:' . $codigo, DemandaArriendo::secretoSeudonimo()), 0, 16);
  }

  public static function numero($raw): ?int
  {
    $s = trim((string) $raw);
    if ($s === '') return null;
    // "1500000.00" es un decimal; "1.500.000" son miles.
    if (preg_match('/^\d+[.,]\d{1,2}$/', $s)) $s = preg_replace('/[.,]\d{1,2}$/', '', $s);
    $n = (int) preg_replace('/\D+/', '', $s);
    return $n > 0 ? $n : null;
  }

  /** ¿Quien consulta puede ver el código comercial? Token de servidor o administrador; los demás reciben lo mismo sin él. */
  public static function puedeVerCodigo(): bool
  {
    $quien = class_exists('ApiClaves') ? ApiClaves::identificar($_SERVER) : ['tipo' => 'anonimo'];
    $perfil = $quien['tipo'] === 'sesion' && class_exists('AccesoReportes') ? AccesoReportes::perfilDelPedido() : null;
    return self::codigoPermitido($quien['tipo'], (string) param('rol', ''), $perfil);
  }

  public static function codigoPermitido(string $tipo, string $rol, ?array $perfil): bool
  {
    $a = DemandaArriendo::validarAlcance($tipo, $rol, [], $perfil);
    return $a['ok'] && $a['rol'] === 'gerencia';
  }

  private static function entero($raw): ?int
  {
    $s = trim((string) $raw);
    return ctype_digit($s) ? (int) $s : null;
  }

  /** «Si» o «No» de una casilla de la ficha, que puede venir como lista serializada; null si no dice. */
  public static function siNo($raw): ?string
  {
    $s = trim((string) $raw);
    if (preg_match('/^a:1:\{i:0;s:\d+:"([^"]*)";\}$/', $s, $m)) $s = $m[1];
    return ['si' => 'Si', 'no' => 'No'][DemandaArriendo::clave($s)] ?? null;
  }

  /** Parqueaderos: la cantidad; 0 solo si la ficha dice que no tiene; null si dice que sí sin cuántos, o no dice. */
  public static function parqueaderos($tiene, $cantidad): ?int
  {
    $n = self::entero($cantidad);
    if ($n !== null && $n > 0) return $n;
    return self::siNo($tiene) === 'No' ? 0 : null;
  }

  public static function area($raw): ?float
  {
    $s = str_replace(',', '.', trim((string) $raw));
    if (!is_numeric($s) || (float) $s <= 0) return null;
    return round((float) $s, 1);
  }

  private static function lista($v): array
  {
    if (is_array($v)) $v = implode(',', $v);
    return array_values(array_filter(array_map('trim', explode(',', (string) $v)), fn($x) => $x !== ''));
  }

  private static function q(mysqli $db, string $sql): array
  {
    $res = $db->query($sql);
    if (!$res) json(['success' => false, 'error' => true, 'message' => 'Error consultando la cobertura de la oferta', 'detail' => $db->error], 500);
    return fetch_all_assoc($res);
  }

  private static function existe(mysqli $db, string $tabla): bool
  {
    $r = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($tabla) . "'");
    return $r && $r->num_rows > 0;
  }

  private static function columnas(mysqli $db, string $tabla): array
  {
    $out = [];
    $r = $db->query('SHOW COLUMNS FROM `' . str_replace('`', '``', $tabla) . '`');
    if ($r) while ($c = $r->fetch_assoc()) $out[$c['Field']] = true;
    return $out;
  }
}
