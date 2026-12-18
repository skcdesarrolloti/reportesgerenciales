<?php
// api_docs.php - Página de documentación de la API (route=api/docs).
// La arma ApiCatalogo::responderDocs() con $c = ApiCatalogo::catalogo(). No se abre directo.
if (!isset($c) || !is_array($c)) {
  http_response_code(404);
  exit;
}
$e = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$estado = $c['estado'];
$sinRegistrar = $estado['sin_registrar'];
$grupos = [];
foreach ($c['rutas'] as $r) $grupos[$r['grupo']][] = $r;
$orden = array_values(ApiCatalogo::GRUPOS);
uksort($grupos, static function ($a, $b) use ($orden) {
  $ia = array_search($a, $orden, true);
  $ib = array_search($b, $orden, true);
  return ($ia === false ? 99 : $ia) <=> ($ib === false ? 99 : $ib);
});
$base = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . strtok($_SERVER['REQUEST_URI'] ?? '/index.php', '?');
$ancla = static fn($ruta) => 'r-' . preg_replace('/[^a-z0-9]+/', '-', $ruta);
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>API de reportes gerenciales · v<?= $e($estado['version']) ?></title>
<style>
  :root { --tinta:#1f2937; --suave:#6b7280; --linea:#e5e7eb; --fondo:#f8fafc; --azul:#1d4ed8; --verde:#047857; --ambar:#b45309; --rojo:#b91c1c; }
  * { box-sizing: border-box; }
  body { margin:0; font:15px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif; color:var(--tinta); background:var(--fondo); }
  header { background:#fff; border-bottom:1px solid var(--linea); padding:20px 28px; position:sticky; top:0; z-index:2; }
  h1 { font-size:20px; margin:0 0 4px; }
  h2 { font-size:17px; margin:32px 0 10px; }
  h3 { font-size:15px; margin:0; font-family:ui-monospace,Consolas,monospace; }
  main { max-width:1100px; margin:0 auto; padding:8px 28px 60px; }
  .fila { display:flex; flex-wrap:wrap; gap:8px; align-items:center; }
  .meta { color:var(--suave); font-size:13px; }
  .chip { display:inline-block; font-size:12px; font-weight:600; padding:1px 8px; border-radius:999px; border:1px solid currentColor; white-space:nowrap; }
  .get { color:var(--azul); } .post { color:var(--verde); } .escribe { color:var(--rojo); } .usa { color:var(--ambar); }
  .aviso { border-radius:8px; padding:12px 16px; margin:16px 0; border:1px solid; }
  .ok { background:#ecfdf5; border-color:#a7f3d0; } .pend { background:#fffbeb; border-color:#fde68a; }
  .tarjeta { background:#fff; border:1px solid var(--linea); border-radius:8px; padding:14px 16px; margin:10px 0; }
  table { border-collapse:collapse; width:100%; margin-top:8px; font-size:13px; }
  th, td { text-align:left; padding:5px 8px; border-top:1px solid var(--linea); vertical-align:top; }
  th { color:var(--suave); font-weight:600; }
  code, .mono { font-family:ui-monospace,Consolas,monospace; font-size:13px; }
  .ej { display:block; background:var(--fondo); border:1px solid var(--linea); border-radius:6px; padding:6px 8px; margin-top:8px; overflow-x:auto; white-space:nowrap; }
  input[type=search] { width:100%; max-width:420px; padding:8px 10px; border:1px solid var(--linea); border-radius:6px; font:inherit; }
  nav a { color:var(--azul); text-decoration:none; font-size:13px; margin-right:12px; }
  details summary { cursor:pointer; color:var(--suave); font-size:13px; margin-top:6px; }
  .oculto { display:none; }
</style>
</head>
<body>
<header>
  <h1>API de reportes gerenciales</h1>
  <div class="fila meta">
    <span>Versión <strong><?= $e($estado['version']) ?></strong></span>
    <span>· huella <code><?= $e($estado['huella']) ?></code></span>
    <span>· <?= (int) $estado['total_rutas'] ?> rutas</span>
    <?php if ($estado['registrada_el']): ?><span>· registrada el <?= $e($estado['registrada_el']) ?></span><?php endif; ?>
  </div>
  <div class="fila" style="margin-top:10px">
    <input type="search" id="buscar" placeholder="Buscar ruta, parámetro o descripción…" autocomplete="off">
    <label class="meta"><input type="checkbox" id="soloCartera"> Solo las que usan otros sistemas</label>
    <label class="meta"><input type="checkbox" id="soloEscritura"> Solo las que escriben datos</label>
  </div>
</header>
<main>
  <?php if ($estado['al_dia']): ?>
    <div class="aviso ok">La documentación está al día con el código: no hay cambios sin registrar.</div>
  <?php else: ?>
    <div class="aviso pend">
      <strong>La API cambió y el cambio no se ha registrado.</strong>
      La versión <?= $e($estado['version']) ?> tiene la huella <code><?= $e($estado['huella_registrada'] ?: '—') ?></code>; el código actual tiene <code><?= $e($estado['huella']) ?></code>.
      <?php if ($sinRegistrar['agregadas']): ?><div>Rutas nuevas: <code><?= $e(implode(', ', $sinRegistrar['agregadas'])) ?></code></div><?php endif; ?>
      <?php if ($sinRegistrar['quitadas']): ?><div>Rutas quitadas: <code><?= $e(implode(', ', $sinRegistrar['quitadas'])) ?></code></div><?php endif; ?>
      <?php foreach ($sinRegistrar['cambiadas'] as $ruta => $cambio): ?>
        <div><code><?= $e($ruta) ?></code>:
          <?php if (!empty($cambio['parametros_nuevos'])): ?> parámetros nuevos <code><?= $e(implode(', ', $cambio['parametros_nuevos'])) ?></code>.<?php endif; ?>
          <?php if (!empty($cambio['parametros_quitados'])): ?> parámetros quitados <code><?= $e(implode(', ', $cambio['parametros_quitados'])) ?></code>.<?php endif; ?>
          <?php if (!empty($cambio['metodos'])): ?> métodos <?= $e(implode('/', $cambio['metodos']['antes'])) ?> → <?= $e(implode('/', $cambio['metodos']['ahora'])) ?>.<?php endif; ?>
        </div>
      <?php endforeach; ?>
      <div class="meta">Para registrarlo: <code>php tools/api_registrar.php "qué cambió"</code> y subir <code>api_contrato.json</code>.</div>
    </div>
  <?php endif; ?>

  <h2>Cómo se usa</h2>
  <div class="tarjeta">
    <table>
      <tr><th>URL</th><td><code><?= $e($base) ?>?route=&lt;ruta&gt;&amp;parametro=valor</code></td></tr>
      <tr><th>Métodos</th><td><?= $e($c['convenciones']['metodos']) ?></td></tr>
      <tr><th>Respuesta</th><td><?= $e($c['convenciones']['respuesta']) ?></td></tr>
      <tr><th>Seguridad</th><td><?= $e($c['convenciones']['autenticacion']) ?></td></tr>
      <tr><th>Versión</th><td><code>GET ?route=api/version</code> devuelve versión y huella: si la huella cambia, cambió la API. <code>GET ?route=api/catalogo</code> devuelve esta misma documentación en JSON.</td></tr>
    </table>
  </div>

  <nav>
    <?php foreach (array_keys($grupos) as $g): ?><a href="#g-<?= $e(md5($g)) ?>"><?= $e($g) ?></a><?php endforeach; ?>
    <a href="#tokens">Tokens</a>
    <a href="#cartera">API de cartera</a>
    <a href="#historial">Historial de cambios</a>
  </nav>

  <?php foreach ($grupos as $g => $lista): ?>
    <section class="grupo">
      <h2 id="g-<?= $e(md5($g)) ?>"><?= $e($g) ?> <span class="meta">(<?= count($lista) ?>)</span></h2>
      <?php foreach ($lista as $r):
        $texto = strtolower($r['ruta'] . ' ' . $r['descripcion'] . ' ' . implode(' ', array_column($r['parametros'], 'nombre')));
        $ejemplo = $base . '?route=' . $r['ruta'];
        foreach ($r['parametros'] as $p) if (in_array($p['nombre'], ['year', 'month'], true)) $ejemplo .= '&' . $p['nombre'] . '=' . ($p['nombre'] === 'year' ? date('Y') : date('n'));
      ?>
        <article class="tarjeta ruta" id="<?= $e($ancla($r['ruta'])) ?>" data-texto="<?= $e($texto) ?>" data-cartera="<?= $r['usada_por'] ? 1 : 0 ?>" data-escribe="<?= $r['escribe'] ? 1 : 0 ?>">
          <div class="fila">
            <?php foreach ($r['metodos'] as $m): ?><span class="chip <?= strtolower($m) ?>"><?= $e($m) ?></span><?php endforeach; ?>
            <h3><?= $e($r['ruta']) ?></h3>
            <?php if ($r['escribe']): ?><span class="chip escribe">escribe datos</span><?php endif; ?>
            <?php foreach ($r['usada_por'] as $u): ?><span class="chip usa">usada por <?= $e($u) ?></span><?php endforeach; ?>
          </div>
          <p style="margin:6px 0 0"><?= $r['descripcion'] !== null ? $e($r['descripcion']) : '<em class="meta">Sin descripción: agregarla en ApiDescripciones.php.</em>' ?></p>
          <?php if ($r['parametros'] || $r['fijos']): ?>
            <table>
              <tr><th>Parámetro</th><th>Por defecto</th><th>Descripción</th></tr>
              <?php foreach ($r['parametros'] as $p): ?>
                <tr><td class="mono"><?= $e($p['nombre']) ?></td><td class="mono"><?= $p['defecto'] !== null ? $e($p['defecto']) : '—' ?></td><td><?= $e($p['descripcion'] ?? '') ?></td></tr>
              <?php endforeach; ?>
              <?php foreach ($r['fijos'] as $nombre => $valor): ?>
                <tr><td class="mono"><?= $e($nombre) ?></td><td class="mono"><?= $e($valor) ?></td><td class="meta">Lo fija la ruta; no se envía.</td></tr>
              <?php endforeach; ?>
            </table>
          <?php endif; ?>
          <?php if ($r['respuesta']): ?><div class="meta" style="margin-top:6px">Respuesta: <?= $e($r['respuesta']) ?></div><?php endif; ?>
          <?php if (in_array('GET', $r['metodos'], true) && !$r['escribe']): ?>
            <code class="ej"><?= $e($ejemplo) ?></code>
          <?php endif; ?>
          <details><summary>Código</summary><div class="meta mono"><?= $e($r['manejador'] ?: 'index.php') ?></div></details>
        </article>
      <?php endforeach; ?>
    </section>
  <?php endforeach; ?>

  <h2 id="tokens">Tokens y quién llama</h2>
  <div class="tarjeta">
    <?php if ($accesos): ?>
      <p style="margin-top:0">Modo <strong><?= $e($accesos['modo']) ?></strong>. Sistemas con token configurado: <?= $accesos['sistemas_con_token'] ? $e(implode(', ', $accesos['sistemas_con_token'])) : 'ninguno' ?>.</p>
      <?php if (!$accesos['por_sistema']): ?>
        <p class="meta">Todavía no hay llamadas registradas<?= $accesos['modo'] === 'abierta' ? ' (en modo abierta no se registra nada)' : '' ?>.</p>
      <?php else: ?>
        <table>
          <tr><th>Quién llamó (últimos <?= (int) $accesos['dias'] ?> días)</th><th>Llamadas</th></tr>
          <?php foreach ($accesos['por_sistema'] as $sistema => $n): ?><tr><td><?= $e($sistema) ?></td><td><?= number_format($n, 0, ',', '.') ?></td></tr><?php endforeach; ?>
        </table>
        <?php if ($accesos['anonimas']): ?>
          <details><summary>Rutas llamadas sin token ni sesión (<?= number_format($accesos['escrituras_anonimas'], 0, ',', '.') ?> escrituras)</summary>
            <table><?php foreach (array_slice($accesos['anonimas'], 0, 40, true) as $ruta => $d): ?><tr><td class="mono"><?= $e($ruta) ?></td><td><?= number_format($d['llamadas'], 0, ',', '.') ?></td></tr><?php endforeach; ?></table>
            <p class="meta">IP y navegador de cada una: <code>php tools/api_accesos.php</code> en el servidor.</p>
          </details>
        <?php endif; ?>
      <?php endif; ?>
      <p class="meta">Antes de pasar a <code>exigir_escritura</code>, las escrituras sin token deben ser 0 (salvo pruebas). Antes de <code>exigir</code>, todas las llamadas sin token.</p>
    <?php endif; ?>
  </div>

  <h2 id="cartera">API de cartera que usa reportes</h2>
  <div class="tarjeta">
    <?php $ca = $c['cartera']; if ($ca): ?>
      <p style="margin-top:0">Reportes consulta a cartera (Gestión Financiera) el presupuesto y resultado de sus indicadores para Compensación y el informe financiero. Si la API de cartera no responde o no tiene clave, se usa la conexión directa a su base de datos, como antes.</p>
      <table>
        <tr><th>URL</th><td><code><?= $e($ca['url']) ?></code></td></tr>
        <tr><th>Clave</th><td><?= $ca['configurada'] ? 'Configurada (cabecera X-Reportes-Clave).' : 'Sin configurar: se usa la base de datos de cartera.' ?></td></tr>
      </table>
      <table>
        <tr><th>Ruta de cartera</th><th>La usa</th></tr>
        <?php foreach ($ca['rutas'] as $ruta => $uso): ?><tr><td class="mono">GET <?= $e($ruta) ?></td><td><?= $e($uso) ?></td></tr><?php endforeach; ?>
      </table>
    <?php else: ?>
      <p class="meta">No disponible.</p>
    <?php endif; ?>
  </div>

  <h2 id="historial">Historial de cambios</h2>
  <?php if (!$c['historial']): ?><p class="meta">Todavía no hay versiones registradas.</p><?php endif; ?>
  <?php foreach ($c['historial'] as $h): ?>
    <div class="tarjeta">
      <div class="fila"><strong>v<?= $e($h['version']) ?></strong><span class="meta"><?= $e($h['fecha']) ?> · huella <code><?= $e($h['huella']) ?></code></span></div>
      <p style="margin:6px 0 0"><?= $e($h['resumen']) ?></p>
      <?php $d = $h['detalle'] ?? []; ?>
      <?php if (!empty($d['agregadas'])): ?><div class="meta">Rutas nuevas: <code><?= $e(implode(', ', $d['agregadas'])) ?></code></div><?php endif; ?>
      <?php if (!empty($d['quitadas'])): ?><div class="meta">Rutas quitadas: <code><?= $e(implode(', ', $d['quitadas'])) ?></code></div><?php endif; ?>
      <?php foreach ($d['cambiadas'] ?? [] as $ruta => $cambio): ?>
        <div class="meta"><code><?= $e($ruta) ?></code>
          <?= !empty($cambio['parametros_nuevos']) ? ' + ' . $e(implode(', ', $cambio['parametros_nuevos'])) : '' ?>
          <?= !empty($cambio['parametros_quitados']) ? ' − ' . $e(implode(', ', $cambio['parametros_quitados'])) : '' ?>
          <?= !empty($cambio['metodos']) ? ' métodos ' . $e(implode('/', $cambio['metodos']['antes'])) . ' → ' . $e(implode('/', $cambio['metodos']['ahora'])) : '' ?>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endforeach; ?>
</main>
<script>
  const buscar = document.getElementById('buscar');
  const soloCartera = document.getElementById('soloCartera');
  const soloEscritura = document.getElementById('soloEscritura');
  function filtrar() {
    const q = buscar.value.trim().toLowerCase();
    document.querySelectorAll('.ruta').forEach((el) => {
      const ver = (!q || el.dataset.texto.includes(q))
        && (!soloCartera.checked || el.dataset.cartera === '1')
        && (!soloEscritura.checked || el.dataset.escribe === '1');
      el.classList.toggle('oculto', !ver);
    });
    document.querySelectorAll('.grupo').forEach((g) => {
      g.classList.toggle('oculto', !g.querySelector('.ruta:not(.oculto)'));
    });
  }
  [buscar, soloCartera, soloEscritura].forEach((el) => el.addEventListener('input', filtrar));
</script>
</body>
</html>
