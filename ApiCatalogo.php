<?php
// ApiCatalogo.php - Documentación viva de la API de reportes gerenciales.
//
// Rutas, métodos y parámetros se leen del propio código (index.php y el método
// que atiende cada ruta), así que la documentación nunca se queda atrás.
// Los textos (qué hace cada ruta) están en ApiDescripciones.php.
//
// api_contrato.json guarda la última versión registrada: versión, huella y rutas.
// Si el código cambia y no se registra, api/version y api/docs lo muestran
// («cambios sin registrar») y tests/ApiCatalogoTest.php falla.
// Para registrar: php tools/api_registrar.php "qué cambió"
//
// Rutas: GET api/version · GET api/catalogo · GET api/docs (página HTML).

class ApiCatalogo
{
  const CONTRATO = __DIR__ . '/api_contrato.json';

  const GRUPOS = [
    'presupuestos' => 'Presupuestos (metas)',
    'ejecucion' => 'Ejecución',
    'reportes' => 'Informes',
    'reporte-semanal' => 'Reporte semanal',
    'llamadas' => 'Llamadas',
    'compensacion' => 'Compensación',
    'funcionarios' => 'Funcionarios',
    'acceso' => 'Acceso',
    'areas' => 'Áreas',
    'tipos' => 'Tipos de indicador',
    'gestion-inmobiliaria' => 'Gestión inmobiliaria',
    'macro' => 'Contexto macroeconómico',
    'historial' => 'Historial',
    'barrios' => 'Barrios',
    'api' => 'Documentación de la API',
  ];

  // Rutas de esta API que usa el proyecto cartera (Gestión Financiera).
  // Debe coincidir con cartera/app/Services/ReportesApi.php::RUTAS
  // (tests/ApiCatalogoTest.php lo compara si los dos proyectos están lado a lado).
  const CONSUMIDORES = [
    'cartera' => [
      'presupuestos/list', 'presupuestos/create', 'areas/list', 'tipos/list', 'funcionarios/list',
      'funcionarios/others-apps/login', 'ejecucion/mensual', 'reportes/estudios-aseguradoras',
      'reportes/contratos/desocupaciones', 'reportes/captaciones', 'reportes/tickets/conversion',
      'reportes/colocaciones/indicadores', 'reportes/financiero',
      // Inteligencia de demanda (RentalDemand, Seguimiento de los objetivos estratégicos).
      'reportes/tickets', 'llamadas/estadisticas', 'reportes/cotizaciones',
      'reportes/tickets/conversion/detalle', 'reportes/tickets/conversion/eventos', 'reportes/tickets/conversion/tiempos',
      // Cobertura y demanda por barrio (DistrictCoverage): oferta con year=all y corte, por modalidad, y el directorio.
      'reportes/oferta', 'reportes/oferta/cobertura', 'barrios/listar',
      'compensacion/informe-anual', 'compensacion/variables', 'reportes/precaptaciones/conversion',
      // Calidad del servicio (ServiceQuality, AdvisorDevelopment): cierres y postergaciones con su encuesta.
      'reportes/tickets/calidad',
      // Oportunidades de propietarios (OwnerPublicationAudit) y Mercado y publicidad: las seis consultas de portales.
      'reportes/mercadeo/oportunidades', 'reportes/captaciones/eventos', 'reportes/portales/conciliacion', 'reportes/portales/anuncios',
      'reportes/portales/lectura', 'reportes/portales/resultados', 'reportes/portales/origen', 'reportes/portales/cupos',
      'funcionarios/globales', 'historial',
      // API 1.29.0: cierres, mapa oficial, valor contratado, renovaciones, demanda, orígenes y metas aprobadas.
      'reportes/tickets/control-cierres', 'barrios/poligonos', 'reportes/negocios/cerrados', 'reportes/oferta/promocion',
      'reportes/demanda/caracterizacion', 'reportes/demanda/oferta', 'reportes/mercadeo/origenes', 'presupuestos/metas-aprobadas',
      // API 1.53.0: visitas por portal (PortalReview) y cobros de los negocios que recuperó Mercadeo (RecoveryReceipts).
      'reportes/portales/visitas', 'reportes/negocios/recaudos', 'reportes/negocios/recaudos/registrar',
      // Red de relaciones, avisos en fachada y escalas del auxiliar.
      'reportes/club-pph', 'reportes/avisos-en-fachada/listar', 'reportes/avisos-en-fachada/rendimiento', 'compensacion/aux-servicios-escalas',
    ],
    // Panel comercial (control-servicios-comerciales, CommercialBudgetReport): «Mis presupuestos y ejecuciones».
    'panel comercial' => [
      'presupuestos/list', 'ejecucion/mensual', 'ejecucion/funcionario-mensual', 'ejecucion/snapshot-mes',
      'historial', 'reportes/estudios-aseguradoras',
      // Informe de promoción al propietario (OwnerReportSource).
      'reportes/demanda/territorio', 'reportes/oferta/cobertura',
      // Promoción › Campañas y resultados (CampaignResults).
      'reportes/mercadeo/campanas',
    ],
    // Panel inmobiliario (control-servicios-inmobiliarios, EmployeeBudgetReport): Métricas › presupuesto y su API.
    'panel inmobiliario' => [
      'presupuestos/list', 'ejecucion/funcionario-mensual', 'ejecucion/snapshot-mes', 'historial',
      'compensacion/revisiones-stats',
    ],
  ];

  // Rutas confirmadas para un consumidor que todavía no las llama (el traslado de la inteligencia de demanda al panel
  // comercial). La prueba exige que existan y acepten GET; cuando el panel las llame, pasan a CONSUMIDORES.
  const CONSUMIDORES_PREVISTOS = [
    // Propuesta «Oportunidades de Mercadeo y resultados comerciales» (fase 1.1, solo lectura): cuando Gestión Financiera la
    // llame, pasa a CONSUMIDORES['cartera'] y a ReportesApi::RUTAS de cartera.
    'cartera' => ['reportes/mercadeo/medios',
      // Descartes de llamadas con corte y detalle (el agregado ya lo lee en llamadas/estadisticas).
      'reportes/llamadas/descartes',
      // Red de relaciones y oportunidades comerciales (SKC Red 01 y 02): solo totales.
      'reportes/mercadeo/red-referidos/resumen'],
    'panel comercial' => [
      // Promoción › Segmentos: la regla se guarda en el panel y se calcula aquí cada vez.
      'reportes/mercadeo/red-referidos/segmentos/catalogo', 'reportes/mercadeo/red-referidos/segmentos/consulta',
      'reportes/tickets/conversion', 'reportes/tickets', 'llamadas/estadisticas', 'reportes/cotizaciones',
      'ejecucion/mensual', 'reportes/colocaciones/indicadores',
      'reportes/tickets/conversion/detalle', 'reportes/tickets/conversion/eventos', 'reportes/tickets/conversion/tiempos',
    ],
  ];

  // Carpeta de cada consumidor junto a reportes, para que la prueba compare con su código.
  const CONSUMIDORES_CARPETA = [
    'panel comercial' => 'control-servicios-comerciales',
    'panel inmobiliario' => 'control-servicios-inmobiliarios',
  ];

  // Palabras que, en una ruta que acepta GET y POST, indican que escribe datos.
  const PALABRAS_ESCRITURA = '/(create|update|delete|save|guardar|eliminar|sync|seed|setup|upsert|cerrar|vincular|regenerar|actualizar|corregir|migrate|manual-)/';

  /** Rutas leídas de index.php: [ruta => [metodos, manejadores, parametros, fijos, escribe]]. */
  public static function rutas(?string $index = null): array
  {
    $index = $index ?? __DIR__ . '/index.php';
    $lineas = preg_split('/\R/', (string) file_get_contents($index));
    $bloques = [];
    $etiquetas = [];
    $cuerpo = [];
    $cerrar = function () use (&$bloques, &$etiquetas, &$cuerpo) {
      if ($etiquetas && trim(implode('', $cuerpo)) !== '') {
        $bloques[] = [$etiquetas, implode("\n", $cuerpo)];
        $etiquetas = [];
      }
      $cuerpo = [];
    };
    foreach ($lineas as $linea) {
      if (preg_match("/^  case '([^']+)':/", $linea, $m)) {
        // Etiquetas seguidas sin cuerpo comparten el siguiente (case 'a': case 'b': ...).
        if (trim(implode('', $cuerpo)) !== '') $cerrar();
        $cuerpo = [];
        $etiquetas[] = $m[1];
        continue;
      }
      if (preg_match('/^  default:/', $linea)) {
        $cerrar();
        $etiquetas = [];
        continue;
      }
      if ($etiquetas) $cuerpo[] = $linea;
    }
    $cerrar();

    $rutas = [];
    foreach ($bloques as [$nombres, $codigo]) {
      $metodos = ['GET', 'POST'];
      if (preg_match("/method_not_allowed\\('([A-Z, ]+)'\\)/", $codigo, $m)) {
        $metodos = array_values(array_filter(array_map('trim', explode(',', $m[1]))));
      }
      sort($metodos);
      // Parámetros que la ruta fija por su cuenta ($_GET['tipo'] = '...'): no los envía el cliente.
      $fijos = [];
      if (preg_match_all("/\\\$_GET\\['([a-zA-Z0-9_]+)'\\]\\s*=\\s*'([^']*)'/", $codigo, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $f) $fijos[$f[1]] = isset($fijos[$f[1]]) ? $fijos[$f[1]] . ' | ' . $f[2] : $f[2];
      }
      $manejadores = [];
      if (preg_match_all('/\b([A-Z][A-Za-z0-9_]+)::([a-zA-Z0-9_]+)\(/', $codigo, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $h) {
          if ($h[1] === 'RespuestaCache') continue;
          $manejadores[$h[1] . '::' . $h[2]] = true;
        }
      }
      // Clases instanciadas en la ruta: $x = new Clase(); $x->metodo();
      if (preg_match_all('/\$([a-zA-Z0-9_]+)\s*=\s*new\s+([A-Z][A-Za-z0-9_]+)\s*\(/', $codigo, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $inst) {
          if (preg_match_all('/\$' . $inst[1] . '->([a-zA-Z0-9_]+)\(/', $codigo, $llamadas)) {
            foreach ($llamadas[1] as $m) $manejadores[$inst[2] . '::' . $m] = true;
          }
        }
      }
      // Archivos que atienden la ruta completos: include __DIR__ . '/Archivo.php';
      if (preg_match_all("/(?:include|require)(?:_once)?\\s+__DIR__\\s*\\.\\s*'\\/([A-Za-z0-9_]+)\\.php'/", $codigo, $mm)) {
        foreach ($mm[1] as $archivo) {
          $clases = array_map(fn($h) => explode('::', $h)[0], array_keys($manejadores));
          if (!in_array($archivo, $clases, true)) $manejadores[$archivo . '.php'] = true;
        }
      }
      $manejadores = array_keys($manejadores);
      $parametros = self::parametrosDeCodigo($codigo);
      // RespuestaCache::servir lee sin_cache=1 para recalcular.
      if (strpos($codigo, 'RespuestaCache::servir') !== false) $parametros['sin_cache'] = null;
      foreach ($manejadores as $h) {
        $encontrados = substr($h, -4) === '.php'
          ? self::parametrosDeArchivo(substr($h, 0, -4))
          : self::parametrosDeMetodo(...explode('::', $h));
        foreach ($encontrados as $p => $def) {
          if (!isset($parametros[$p])) $parametros[$p] = $def;
        }
      }
      foreach (array_merge(['route', 'r'], array_keys($fijos)) as $quitar) unset($parametros[$quitar]);
      ksort($parametros);
      foreach ($nombres as $ruta) {
        $soloPost = $metodos === ['POST'];
        $rutas[$ruta] = [
          'metodos' => $metodos,
          'manejadores' => $manejadores,
          'parametros' => $parametros,
          'fijos' => $fijos,
          'escribe' => $soloPost || ($metodos === ['GET', 'POST'] && preg_match(self::PALABRAS_ESCRITURA, $ruta) === 1),
        ];
      }
    }
    return $rutas;
  }

  /** Parámetros que lee un método (y los métodos de su clase que llama), con su valor por defecto. */
  public static function parametrosDeMetodo(string $clase, string $metodo): array
  {
    static $tokens = [];
    $archivo = __DIR__ . '/' . $clase . '.php';
    if (!preg_match('/^[A-Za-z0-9_]+$/', $clase) || !is_file($archivo)) return [];
    $tokens[$clase] = $tokens[$clase] ?? token_get_all((string) file_get_contents($archivo));
    $t = $tokens[$clase];
    $salida = [];
    $pendientes = [$metodo];
    $vistos = [];
    while ($pendientes && count($vistos) < 25) {
      $actual = array_shift($pendientes);
      if (isset($vistos[$actual])) continue;
      $vistos[$actual] = true;
      $rango = self::rangoFuncion($t, $actual);
      if (!$rango) continue;
      [$desde, $hasta] = $rango;
      $codigo = '';
      // Sin comentarios: un ejemplo en un comentario no es un parámetro.
      for ($i = $desde; $i <= $hasta; $i++) {
        if (is_array($t[$i]) && in_array($t[$i][0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
        $codigo .= is_array($t[$i]) ? $t[$i][1] : $t[$i];
      }
      foreach (self::parametrosDeCodigo($codigo) as $p => $def) {
        if (!isset($salida[$p])) $salida[$p] = $def;
      }
      if (preg_match_all('/\b(?:self|static)::([a-zA-Z0-9_]+)\(/', $codigo, $mm)) {
        foreach ($mm[1] as $f) if (!isset($vistos[$f])) $pendientes[] = $f;
      }
    }
    return $salida;
  }

  /** Parámetros de un archivo que atiende la ruta completo (sin clase). */
  public static function parametrosDeArchivo(string $nombre): array
  {
    $archivo = __DIR__ . '/' . $nombre . '.php';
    if (!preg_match('/^[A-Za-z0-9_]+$/', $nombre) || !is_file($archivo)) return [];
    return self::parametrosDeCodigo((string) file_get_contents($archivo));
  }

  /**
   * Busca param('x', defecto), $_GET['x'], $_POST['x'], $_REQUEST['x'] y las claves leídas
   * del cuerpo ($body = json_body(); $body['x'] ?? defecto) en un trozo de código.
   */
  public static function parametrosDeCodigo(string $codigo): array
  {
    $salida = [];
    $cuerpos = ['body'];
    // Variables con el cuerpo: $x = json_body(); $x = self::body(); $x = $_POST; o un argumento $payload de la función.
    if (preg_match_all('/\$([a-zA-Z0-9_]+)\s*=\s*(?:json_body\(\)|(?:self|static)::body\(\)|\$_POST|\$_GET|\$_REQUEST)\s*;/', $codigo, $mm)) {
      $cuerpos = array_merge($cuerpos, $mm[1]);
    }
    if (preg_match('/^\s*function\s+[a-zA-Z0-9_]+\s*\(([^)]*)\)/', $codigo, $firma) && preg_match('/\$payload\b/', $firma[1])) {
      $cuerpos[] = 'payload';
    }
    // Lecturas $body['x'] (no asignaciones $body['x'] = ...), con su defecto si usa ?? defecto.
    $patron = '/\$(?:' . implode('|', array_unique($cuerpos)) . ')\[\s*[\'"]([a-zA-Z0-9_]+)[\'"]\s*\](?!\s*=[^=>])/';
    if (preg_match_all($patron, $codigo, $mm, PREG_OFFSET_CAPTURE)) {
      foreach ($mm[0] as $i => [$texto, $pos]) {
        $nombre = $mm[1][$i][0];
        $def = null;
        $resto = substr($codigo, $pos + strlen($texto), 400);
        if (preg_match('/^\s*\?\?/', $resto, $q)) $def = self::leerExpresion($resto, strlen($q[0]));
        if (!array_key_exists($nombre, $salida) || ($salida[$nombre] === null && $def !== null)) $salida[$nombre] = $def;
      }
    }
    if (preg_match_all('/\bparam\(\s*[\'"]([a-zA-Z0-9_]+)[\'"]/', $codigo, $mm, PREG_OFFSET_CAPTURE)) {
      foreach ($mm[1] as [$nombre, $pos]) {
        $def = self::valorPorDefecto($codigo, $pos + strlen($nombre) + 1);
        if (!isset($salida[$nombre]) || ($salida[$nombre] === null && $def !== null)) $salida[$nombre] = $def;
      }
    }
    if (preg_match_all('/\$_(?:GET|POST|REQUEST)\[\s*[\'"]([a-zA-Z0-9_]+)[\'"]\s*\]/', $codigo, $mm)) {
      foreach ($mm[1] as $nombre) if (!array_key_exists($nombre, $salida)) $salida[$nombre] = null;
    }
    return $salida;
  }

  /** Texto del segundo argumento de param('x', ...), o null si no tiene. */
  private static function valorPorDefecto(string $codigo, int $pos): ?string
  {
    $len = strlen($codigo);
    while ($pos < $len && $codigo[$pos] !== ',' && $codigo[$pos] !== ')') $pos++;
    if ($pos >= $len || $codigo[$pos] === ')') return null;
    return self::leerExpresion($codigo, $pos + 1);
  }

  /** Lee una expresión PHP desde $pos hasta una coma, paréntesis, corchete o punto y coma de cierre. */
  private static function leerExpresion(string $codigo, int $pos): ?string
  {
    $len = strlen($codigo);
    $nivel = 0;
    $texto = '';
    $comilla = null;
    for (; $pos < $len; $pos++) {
      $c = $codigo[$pos];
      if ($comilla) {
        $texto .= $c;
        if ($c === '\\') { $texto .= $codigo[++$pos] ?? ''; continue; }
        if ($c === $comilla) $comilla = null;
        continue;
      }
      if ($c === '"' || $c === "'") { $comilla = $c; $texto .= $c; continue; }
      if ($c === '(' || $c === '[') $nivel++;
      if ($c === ')' || $c === ']') {
        if ($nivel === 0) break;
        $nivel--;
      }
      if (($c === ',' || $c === ';') && $nivel === 0) break;
      $texto .= $c;
    }
    $texto = trim(preg_replace('/\s+/', ' ', $texto));
    return $texto === '' || $texto === 'null' ? null : $texto;
  }

  /** Índices de tokens del cuerpo de una función de la clase, o null. */
  private static function rangoFuncion(array $t, string $nombre): ?array
  {
    $n = count($t);
    for ($i = 0; $i < $n; $i++) {
      if (!is_array($t[$i]) || $t[$i][0] !== T_FUNCTION) continue;
      $j = $i + 1;
      while ($j < $n && is_array($t[$j]) && $t[$j][0] === T_WHITESPACE) $j++;
      if (!is_array($t[$j]) || $t[$j][0] !== T_STRING || strcasecmp($t[$j][1], $nombre) !== 0) continue;
      while ($j < $n && $t[$j] !== '{' && $t[$j] !== ';') $j++;
      if ($j >= $n || $t[$j] === ';') return null;
      $nivel = 0;
      for ($k = $j; $k < $n; $k++) {
        $tok = $t[$k];
        if ($tok === '{' || (is_array($tok) && in_array($tok[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) $nivel++;
        elseif ($tok === '}') {
          $nivel--;
          if ($nivel === 0) return [$i, $k];
        }
      }
      return null;
    }
    return null;
  }

  /** Lo que define el contrato: si esto cambia, cambia la huella. Las descripciones no cuentan. */
  public static function forma(array $rutas): array
  {
    $forma = [];
    foreach ($rutas as $ruta => $r) {
      $forma[$ruta] = ['metodos' => $r['metodos'], 'parametros' => array_keys($r['parametros'])];
    }
    ksort($forma);
    return $forma;
  }

  public static function huella(array $rutas): string
  {
    return substr(hash('sha256', json_encode(self::forma($rutas), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), 0, 12);
  }

  public static function contratoRegistrado(): array
  {
    $c = is_file(self::CONTRATO) ? json_decode((string) file_get_contents(self::CONTRATO), true) : null;
    return is_array($c) ? $c : ['version' => '0.0.0', 'huella' => '', 'rutas' => [], 'historial' => []];
  }

  /** Diferencias entre dos formas: rutas agregadas, quitadas y cambiadas (métodos o parámetros). */
  public static function diferencias(array $antes, array $ahora): array
  {
    $agregadas = array_values(array_diff(array_keys($ahora), array_keys($antes)));
    $quitadas = array_values(array_diff(array_keys($antes), array_keys($ahora)));
    $cambiadas = [];
    foreach (array_intersect(array_keys($ahora), array_keys($antes)) as $ruta) {
      $a = $antes[$ruta];
      $b = $ahora[$ruta];
      $cambio = [];
      if ($a['metodos'] !== $b['metodos']) $cambio['metodos'] = ['antes' => $a['metodos'], 'ahora' => $b['metodos']];
      $mas = array_values(array_diff($b['parametros'], $a['parametros']));
      $menos = array_values(array_diff($a['parametros'], $b['parametros']));
      if ($mas) $cambio['parametros_nuevos'] = $mas;
      if ($menos) $cambio['parametros_quitados'] = $menos;
      if ($cambio) $cambiadas[$ruta] = $cambio;
    }
    sort($agregadas);
    sort($quitadas);
    ksort($cambiadas);
    return ['agregadas' => $agregadas, 'quitadas' => $quitadas, 'cambiadas' => $cambiadas];
  }

  /** Versión siguiente: mayor si se quita algo (rompe clientes), menor si se agrega, parche si no. */
  public static function siguienteVersion(string $version, array $dif): string
  {
    [$may, $men, $par] = array_map('intval', array_pad(explode('.', $version), 3, 0));
    $rompe = $dif['quitadas'];
    foreach ($dif['cambiadas'] as $c) {
      if (!empty($c['parametros_quitados']) || (isset($c['metodos']) && array_diff($c['metodos']['antes'], $c['metodos']['ahora']))) $rompe = true;
    }
    if ($rompe) return ($may + 1) . '.0.0';
    if ($dif['agregadas'] || $dif['cambiadas']) return $may . '.' . ($men + 1) . '.0';
    return $may . '.' . $men . '.' . ($par + 1);
  }

  public static function descripciones(): array
  {
    $archivo = __DIR__ . '/ApiDescripciones.php';
    $d = is_file($archivo) ? require $archivo : [];
    return is_array($d) ? $d : [];
  }

  public static function grupo(string $ruta): string
  {
    $prefijo = explode('/', $ruta)[0];
    return self::GRUPOS[$prefijo] ?? 'Otros';
  }

  public static function estado(?array $rutas = null): array
  {
    $rutas = $rutas ?? self::rutas();
    $registrado = self::contratoRegistrado();
    $huella = self::huella($rutas);
    $dif = self::diferencias($registrado['rutas'] ?? [], self::forma($rutas));
    return [
      'version' => (string) ($registrado['version'] ?? '0.0.0'),
      'huella' => $huella,
      'huella_registrada' => (string) ($registrado['huella'] ?? ''),
      'al_dia' => $huella === ($registrado['huella'] ?? ''),
      'registrada_el' => $registrado['fecha'] ?? null,
      'total_rutas' => count($rutas),
      'sin_registrar' => $dif,
    ];
  }

  public static function catalogo(): array
  {
    $rutas = self::rutas();
    $textos = self::descripciones();
    $usadas = [];
    foreach (self::CONSUMIDORES as $sistema => $lista) foreach ($lista as $r) $usadas[$r][] = $sistema;
    $salida = [];
    foreach ($rutas as $ruta => $r) {
      $t = $textos[$ruta] ?? [];
      $params = [];
      foreach ($r['parametros'] as $p => $def) {
        $params[] = ['nombre' => $p, 'defecto' => $def, 'descripcion' => $t['parametros'][$p] ?? null];
      }
      $salida[] = [
        'ruta' => $ruta,
        'grupo' => self::grupo($ruta),
        'metodos' => $r['metodos'],
        'escribe' => $r['escribe'],
        'descripcion' => $t['descripcion'] ?? null,
        'parametros' => $params,
        'fijos' => $r['fijos'],
        'respuesta' => $t['respuesta'] ?? null,
        'manejador' => implode(', ', $r['manejadores']),
        'usada_por' => $usadas[$ruta] ?? [],
      ];
    }
    $registrado = self::contratoRegistrado();
    return [
      'success' => true,
      'nombre' => 'API de reportes gerenciales',
      'estado' => self::estado($rutas),
      'convenciones' => [
        'url' => 'index.php?route=<ruta>&parametro=valor',
        'metodos' => 'GET para consultar. POST para crear o cambiar: cuerpo como formulario (application/x-www-form-urlencoded) o JSON.',
        'respuesta' => 'JSON. Éxito: success=true (algunas rutas antiguas responden error=false). Error: error=true o success=false, con message y código HTTP 4xx/5xx.',
        'autenticacion' => self::textoAutenticacion(),
      ],
      'consumidores' => self::CONSUMIDORES,
      'consumidores_previstos' => self::CONSUMIDORES_PREVISTOS,
      'cartera' => class_exists('CarteraApi') ? CarteraApi::documentacion() : null,
      'historial' => $registrado['historial'] ?? [],
      'rutas' => $salida,
    ];
  }

  public static function textoAutenticacion(): string
  {
    $modo = class_exists('ApiClaves') ? ApiClaves::modoEfectivo() : 'abierta';
    $base = 'Servidores (cartera y paneles): el token único de la API en la cabecera X-Reportes-Token (REPORTES_API_TOKEN en config.php, el mismo valor en todos). Navegador y vistas ?embed=1 firmadas: la sesión de acceso por cargo en Authorization: Bearer.'
      . ' Excepción: reportes/tickets/conversion/detalle, /eventos y /tiempos (demanda de arriendo, datos por persona) , reportes/tickets/intervenciones, reportes/captaciones/eventos, reportes/captaciones/calidad, reportes/llamadas/descartes, reportes/ventas/historia, reportes/mercadeo/* y reportes/portales/* (origenes y portales, solo gerencia) piden siempre token o sesión, en cualquier modo; con token se envía rol (gerencia, equipo o consultor) y una sesión que no es de administrador solo ve sus tareas. reportes/tickets/intervenciones/registrar y reportes/negocios/recaudos/registrar solo aceptan el token.';
    if (class_exists('ApiClaves') && ApiClaves::modo() !== ApiClaves::modoEfectivo()) $base .= ' Atención: se pidió el modo ' . ApiClaves::modo() . ', pero falta REPORTES_ENLACE_SECRET y se aplica registrar.';
    return [
      'abierta' => 'Modo abierta: no se pide token. ',
      'registrar' => 'Modo registrar: no se pide token todavía, pero se anota quién llama. ',
      'exigir_escritura' => 'Modo exigir_escritura: crear, cambiar o borrar pide token o sesión; las consultas siguen abiertas. ',
      'exigir' => 'Modo exigir: toda ruta pide token o sesión, salvo la documentación y el acceso. ',
    ][$modo] . $base;
  }

  // ===== Respuestas HTTP =====

  public static function responderVersion(): void
  {
    json(['success' => true, 'nombre' => 'API de reportes gerenciales'] + self::estado());
  }

  public static function responderCatalogo(): void
  {
    $c = self::catalogo();
    // accesos=1: quién llamó en los últimos 7 días (conteos, sin IP), para la página de documentación del frontend.
    if ((string) param('accesos', '') === '1' && class_exists('ApiClaves')) $c['accesos'] = ApiClaves::resumen(7);
    json($c);
  }

  public static function responderDocs(): void
  {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $c = self::catalogo();
    $accesos = class_exists('ApiClaves') ? ApiClaves::resumen(7) : null;
    require __DIR__ . '/api_docs.php';
    exit;
  }
}
