<?php
// MotivosCatalogo.php - Códigos y categorías de los motivos de cierre, desistimiento y postergación del panel comercial.
//
// Es una COPIA de las reglas de control-servicios-comerciales (src/Commercial/Closures/ClosureCatalog.php,
// ReasonCategories.php y Quality/QualitySurvey::family): los códigos R, M y P son fijos y el reporte los cuenta igual
// aunque cambie el texto de la lista. Si allá cambia una lista, se copia aquí: tests/MotivosCatalogoTest.php compara
// las dos cuando el panel está en la carpeta de al lado.
//
// La categoría elegida a mano en el panel (Configuración › Motivos y listas) se lee de su configuración
// (wp_jet_cct_confi_sistema, funcion control_servicios_comerciales_config, clave commercial_task_reason_categories) y
// manda sobre la automática: cambiarla reclasifica también lo anterior, como en el panel.

class MotivosCatalogo
{
  /** Resultado del cierre de una tarea de arriendo => [texto, estado comercial en que queda]. */
  const RESULTADOS = [
    'R01' => ['Arrendó con nosotros', 'Entregado'],
    'R02' => ['Arrendó directo con el propietario', 'Desistido'],
    'R03' => ['Arrendó con otra inmobiliaria', 'Desistido'],
    'R04' => ['Arrendó, pero no dijo con quién', 'Desistido'],
    'R05' => ['Ya no va a arrendar', 'Desistido'],
    'R06' => ['No logramos contactarlo', 'Cerrado'],
    'R07' => ['La aseguradora rechazó el estudio', 'Rechazado'],
    'R08' => ['No sabemos qué pasó', 'Cerrado'],
    'A01' => ['Está repetida en otra tarea', 'Duplicado'],
    'A02' => ['Sigue en otra tarea', 'Trasladado'],
  ];
  /** En venta, los mismos códigos con su texto. R01 es la venta registrada con «Marcar inmueble vendido». */
  const RESULTADOS_VENTA = [
    'R01' => 'Compró con nosotros',
    'R02' => 'Compró directo con el propietario',
    'R03' => 'Compró con otra inmobiliaria',
    'R04' => 'Compró, pero no dijo con quién',
    'R05' => 'Ya no va a comprar',
  ];
  /** El cliente arrendó por fuera (pide canal y soporte). */
  const POR_FUERA = ['R02', 'R03', 'R04'];
  /** Siguen en otra tarea: no son pérdidas ni se encuestan. */
  const ENLAZADOS = ['A01', 'A02'];

  /** Las ocho categorías del documento «Cierre, postergación y calidad de atención». «otros» se muestra como Excepción. */
  const CATEGORIAS = [
    'inventario' => 'Inventario', 'precio' => 'Precio', 'atencion' => 'Atención', 'inmueble' => 'Inmueble o propietario',
    'requisitos' => 'Requisitos', 'personal' => 'Decisión personal', 'contacto' => 'Contacto y zona', 'otros' => 'Excepción',
  ];

  /** Código => [categoría, texto, textos que significan lo mismo]. */
  const MOTIVOS = [
    'M01' => ['inventario', 'No teníamos en el barrio que quería', []],
    'M02' => ['inventario', 'No teníamos el tipo de inmueble', []],
    'M03' => ['inventario', 'Lo que teníamos no cumplía lo que buscaba', ['No hay inmuebles que cumplan lo que busca']],
    'M04' => ['inventario', 'El inmueble ya no estaba disponible', ['El inmueble ya no está disponible']],
    'M05' => ['precio', 'No le alcanzaba el presupuesto', ['Presupuesto del cliente insuficiente']],
    'M06' => ['precio', 'Recibió una mejor oferta económica', ['Mejor oferta económica']],
    'M07' => ['precio', 'No hubo acuerdo económico', ['No hubo acuerdo en condiciones del contrato', 'No pago de valores iniciales']],
    'M08' => ['atencion', 'Demoramos en responderle', ['Se cansó de esperar']],
    'M09' => ['atencion', 'Demoramos en cotizarle', []],
    'M10' => ['atencion', 'Perdió interés por falta de seguimiento', ['Falta de seguimiento']],
    'M11' => ['atencion', 'Demoramos en mostrarle el inmueble', []],
    'M12' => ['atencion', 'No le gustó la atención', ['Demora operativa']],
    'M13' => ['inmueble', 'Encontró problemas en el inmueble', ['Inmueble no apto para entrega', 'Falta de acuerdo en reparaciones']],
    'M14' => ['inmueble', 'El propietario desistió', ['Propietario desistio']],
    'M15' => ['requisitos', 'No cumple los requisitos', ['Tuvo dificultades con los requisitos contractuales', 'Documentacion incompleta']],
    'M16' => ['requisitos', 'No consiguió codeudor', []],
    'M17' => ['requisitos', 'Estudio rechazado por la aseguradora', ['No aprobado por aseguradora']],
    'M18' => ['personal', 'Cambió su decisión por circunstancias personales', ['Motivo personal del cliente']],
    'M19' => ['personal', 'Ya no necesita el inmueble', ['El cliente desistió', 'Arrendatario desistio']],
    'M20' => ['personal', 'Decidió comprar', []],
    'M21' => ['contacto', 'Sin respuesta del cliente', ['Falta de respuesta del cliente']],
    'M22' => ['contacto', 'Datos de contacto errados', []],
    'M23' => ['contacto', 'Fuera de la zona o del servicio', []],
    'M25' => ['requisitos', 'No le aprobaron el crédito', []],
    'M26' => ['personal', 'Decidió arrendar en vez de comprar', []],
  ];
  const OTRO = 'M24';
  const DESCONOCIDO = 'M00';
  const DESCONOCIDO_TEXTO = 'Motivo desconocido';

  /** Código de los motivos de postergación => textos que lo significan. */
  const PAUSAS = [
    'P01' => ['El cliente pidió que lo contactemos más adelante'],
    'P02' => ['Se muda más adelante'],
    'P03' => ['Espera que termine su contrato actual'],
    'P04' => ['Esperando disponibilidad de un inmueble'],
    'P05' => ['Esperando que entre un inmueble que le sirva'],
    'P06' => ['Esperando documentos del cliente'],
    'P07' => ['Está buscando codeudor'],
    'P08' => ['Esperando respuesta de la aseguradora'],
    'P09' => ['Esperando respuesta del propietario'],
    'P10' => ['Negociación pendiente', 'Esperando aprobación interna'],
    'P11' => ['Reparaciones o adecuaciones pendientes'],
    'P12' => ['El cliente está de viaje o sin tiempo'],
    'P13' => ['Lo está decidiendo con su familia o empresa'],
    'P14' => ['Sin respuesta del cliente por ahora'],
    'P16' => ['Esperando respuesta del banco'],
    'P17' => ['Tiene que vender primero su inmueble'],
  ];
  const OTRA_PAUSA = 'P15';
  /** Las postergaciones van en las mismas ocho categorías. */
  const PAUSA_CATEGORIA = [
    'P01' => 'personal', 'P02' => 'personal', 'P03' => 'personal', 'P04' => 'inventario', 'P05' => 'inventario', 'P06' => 'requisitos', 'P07' => 'requisitos', 'P08' => 'requisitos',
    'P09' => 'inmueble', 'P10' => 'precio', 'P11' => 'inmueble', 'P12' => 'personal', 'P13' => 'personal', 'P14' => 'contacto', 'P16' => 'requisitos', 'P17' => 'personal',
  ];
  /** Comparte código con otro pero depende de nosotros. */
  const PAUSA_POR_TEXTO = ['Esperando aprobación interna' => 'atencion'];
  /** Categorías anteriores a las del documento => la de ahora (lo que ya estaba guardado en la configuración del panel). */
  const ANTERIORES = ['competencia' => 'otros', 'negocio' => 'otros', 'interno' => 'otros', 'cliente' => 'personal'];
  const ANTERIORES_PAUSA = ['interno' => 'atencion'];
  const LISTAS = ['cierre', 'desistimiento', 'postergacion'];

  /** ¿La postergación se habló con el cliente? */
  const PAUSA_ACORDADA = ['si' => 'Sí, el cliente lo pidió o estuvo de acuerdo', 'no' => 'No, es una pausa nuestra', 'desconocido' => 'No hemos podido hablarlo con el cliente'];

  /** Negocio de la tarea según su tema (CommercialReasonsReport::GROUPS). */
  const NEGOCIOS = ['arriendo' => 'Arriendo', 'venta' => 'Venta', 'arriendo_venta' => 'Arriendo o venta', 'otros' => 'Captación y otros'];
  /** Temas de tarea comercial (CommercialTicketsRepository::COMMERCIAL_TOPICS). */
  const TEMAS_COMERCIALES = ['Avaluo', 'Actualizacion', 'Captacion', 'Recaptacion', 'Arriendo', 'Venta', 'Arriendo o venta', 'Ruta', 'Retoque', 'Retencion de contrato'];
  /** Estados comerciales de una tarea cerrada y postergada (CommercialStatusCatalog). */
  const CERRADOS = ['Cerrado', 'Desistido', 'Rechazado', 'Trasladado', 'Finalizado', 'Duplicado', 'Entregado', 'Captado', 'Recaptado', 'Vendido'];
  const POSTERGADOS = ['Postergado'];

  const CONFIG_PANEL = 'control_servicios_comerciales_config';
  const CONFIG_CATEGORIAS = 'commercial_task_reason_categories';

  /** Texto sin tildes, mayúsculas, espacios ni signos (CompetitorAgencies::plain + [^a-z0-9]). */
  public static function clave(string $texto): string
  {
    $t = strtr(mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $texto)), 'UTF-8'), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    return (string) preg_replace('/[^a-z0-9]/', '', $t);
  }

  public static function resultado(string $codigo, string $tema): ?string
  {
    return (self::negocio($tema) === 'venta' ? self::RESULTADOS_VENTA[$codigo] ?? null : null) ?? self::RESULTADOS[$codigo][0] ?? null;
  }

  public static function esOtro(string $motivo): bool
  {
    return mb_strtolower(trim($motivo), 'UTF-8') === 'otro';
  }

  /** Código de un motivo de cierre o desistimiento: vacío o «Motivo desconocido» = M00; uno que no está en la lista = M24. */
  public static function codigoMotivo(string $motivo): string
  {
    $k = self::clave($motivo);
    if ($k === '' || $k === self::clave(self::DESCONOCIDO_TEXTO)) return self::DESCONOCIDO;
    foreach (self::MOTIVOS as $codigo => [, $texto, $iguales]) {
      foreach (array_merge([$texto], $iguales) as $t) if (self::clave($t) === $k) return $codigo;
    }
    return self::OTRO;
  }

  public static function codigoPausa(string $motivo): string
  {
    $k = self::clave($motivo);
    foreach (self::PAUSAS as $codigo => $textos) {
      foreach ($textos as $t) if (self::clave($t) === $k) return $codigo;
    }
    return self::OTRA_PAUSA;
  }

  /** Categoría automática (la que el motivo trae). */
  public static function automatica(string $lista, string $motivo): string
  {
    if ($lista === 'postergacion') {
      foreach (self::PAUSA_POR_TEXTO as $t => $c) if (self::clave($t) === self::clave($motivo)) return $c;
      return self::PAUSA_CATEGORIA[self::codigoPausa($motivo)] ?? 'otros';
    }
    return self::MOTIVOS[self::codigoMotivo($motivo)][0] ?? 'otros';
  }

  /** Categoría de un motivo: la elegida en el panel o la automática. Un motivo vacío no tiene categoría. */
  public static function categoria(string $lista, string $motivo, array $elegidas = []): ?string
  {
    if (trim($motivo) === '') return null;
    if (self::esOtro($motivo)) return 'otros';
    return $elegidas[$lista][self::clave($motivo)] ?? self::automatica($lista, $motivo);
  }

  /**
   * Las categorías elegidas a mano, como las guarda el panel (lista => clave del motivo => categoría), ya llevadas a las
   * del documento (ReasonCategories::chosen).
   */
  public static function elegidas($crudo): array
  {
    $out = [];
    if (!is_array($crudo)) return $out;
    foreach (self::LISTAS as $lista) {
      foreach (is_array($crudo[$lista] ?? null) ? $crudo[$lista] : [] as $clave => $cat) {
        if (!is_string($cat)) continue;
        $cat = ($lista === 'postergacion' ? self::ANTERIORES_PAUSA[$cat] ?? null : null) ?? self::ANTERIORES[$cat] ?? $cat;
        if (isset(self::CATEGORIAS[$cat])) $out[$lista][(string) $clave] = $cat;
      }
    }
    return $out;
  }

  /** Lee las categorías elegidas en la configuración del panel comercial. Sin la fila o con JSON inválido, ninguna. */
  public static function elegidasDeLaBase(mysqli $db): array
  {
    $t = DB_PREFIX . 'jet_cct_confi_sistema';
    $r = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($t) . "'");
    if (!$r || $r->num_rows === 0) return [];
    $res = $db->query("SELECT valor FROM `{$t}` WHERE funcion = '" . self::CONFIG_PANEL . "' LIMIT 1");
    $fila = $res ? $res->fetch_assoc() : null;
    $doc = json_decode((string) ($fila['valor'] ?? ''), true);
    if (!is_array($doc)) return [];
    $conf = $doc['settings'] ?? $doc;
    return self::elegidas(is_array($conf) ? ($conf[self::CONFIG_CATEGORIAS] ?? []) : []);
  }

  /** Negocio de un tema de tarea (CommercialReasonsReport::group). */
  public static function negocio(string $tema): string
  {
    $k = strtr(mb_strtolower(trim($tema), 'UTF-8'), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    $k = str_replace('arriendo y venta', 'arriendo o venta', (string) preg_replace('/\s+/', ' ', $k));
    $arriendo = strpos($k, 'arriendo') !== false;
    $venta = strpos($k, 'venta') !== false;
    return $arriendo && $venta ? 'arriendo_venta' : ($arriendo ? 'arriendo' : ($venta ? 'venta' : 'otros'));
  }

  /**
   * Familia del motivo para compararla con la respuesta del cliente en la encuesta (QualitySurvey::family): inventario,
   * precio, requisitos, servicio, personal, propietario, otro o desconocido.
   */
  public static function familia(string $codigo): string
  {
    if ($codigo === 'M13') return 'inventario';
    $cat = self::MOTIVOS[$codigo][0] ?? '';
    switch ($cat) {
      case 'inventario': case 'precio': case 'requisitos': case 'personal': return $cat;
      case 'atencion': return 'servicio';
      case 'inmueble': return 'propietario';
      default: return $codigo === self::OTRO ? 'otro' : 'desconocido';
    }
  }

  /** Lo que la encuesta compara de un cierre (QualitySurvey::RESULT_MAP): skc, directo, otra, externo, desiste o desconocido. */
  public static function resultadoEncuesta(string $resultado): string
  {
    return ['R01' => 'skc', 'R02' => 'directo', 'R03' => 'otra', 'R04' => 'externo', 'R05' => 'desiste'][$resultado] ?? 'desconocido';
  }

  /** Catálogo para la respuesta de la API y la pantalla. */
  public static function catalogo(): array
  {
    $resultados = [];
    foreach (self::RESULTADOS as $c => [$t, $estado]) {
      $resultados[$c] = ['nombre' => $t, 'estado' => $estado, 'perdida' => in_array($c, ['R02', 'R03', 'R04', 'R05'], true), 'aparte' => in_array($c, self::ENLAZADOS, true)];
    }
    $motivos = [self::DESCONOCIDO => ['nombre' => self::DESCONOCIDO_TEXTO, 'categoria' => 'otros']];
    foreach (self::MOTIVOS as $c => [$cat, $t]) $motivos[$c] = ['nombre' => $t, 'categoria' => $cat];
    $motivos[self::OTRO] = ['nombre' => 'Otro (escrito o agregado por la empresa)', 'categoria' => 'otros'];
    $pausas = [];
    foreach (self::PAUSAS as $c => $textos) $pausas[$c] = ['nombre' => $textos[0], 'categoria' => self::PAUSA_CATEGORIA[$c] ?? 'otros'];
    $pausas[self::OTRA_PAUSA] = ['nombre' => 'Otro', 'categoria' => 'otros'];
    return ['categorias' => self::CATEGORIAS, 'resultados' => $resultados, 'motivos' => $motivos, 'pausas' => $pausas, 'pausa_acordada' => self::PAUSA_ACORDADA, 'negocios' => self::NEGOCIOS];
  }
}
