<?php
require_once dirname(__DIR__, 2) . '/config/db.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/layout.php';

require_once dirname(__DIR__, 2) . '/includes/equipacion.php';
require_once dirname(__DIR__, 2) . '/includes/parciales.php';

require_admin_area(['director_tecnico']);

// Estructura agrupada — FINA (claves = nombre en JSON, con emoji para el título)
$FINA_PRUEBAS = [
    '🌊 Libre'    => ['50 libre','100 libre','200 libre','400 libre','800 libre','1500 libre'],
    '↩ Espalda'  => ['50 espalda','100 espalda','200 espalda'],
    '🐸 Braza'    => ['50 braza','100 braza','200 braza'],
    '🦋 Mariposa' => ['50 mariposa','100 mariposa','200 mariposa'],
    '⭐ Estilos'  => ['100 estilos','200 estilos','400 estilos'],
];

// Estructura agrupada — Mínimas (mismos grupos, con códigos de prueba)
$MIN_PRUEBAS_BY_GROUP = [
    '🌊 Libre'    => ['50L','100L','200L','400L','800L','1500L'],
    '↩ Espalda'  => ['50E','100E','200E'],
    '🐸 Braza'    => ['50B','100B','200B'],
    '🦋 Mariposa' => ['50M','100M','200M'],
    '⭐ Estilos'  => ['100X','200X','400X'],
];
// Lista plana de pruebas (para el POST handler)
$MIN_PRUEBAS = array_merge(...array_values($MIN_PRUEBAS_BY_GROUP));

$MIN_CATS = ['alevin'=>'Alevín','infantil'=>'Infantil','junior'=>'Junior','sub20'=>'Sub-20','absoluto'=>'Absoluto'];

$defaultEdades = [
    'alevin'   => ['min' => 12, 'max' => 13],
    'infantil' => ['min' => 14, 'max' => 15],
    'junior'   => ['min' => 16, 'max' => 18],
];

// Mapa categoría → claves de lookup (edades concretas para Alevín/Infantil/Junior,
// clave genérica para Sub-20/Absoluto). Se calcula al cargar datos.

// Temporadas: 2 años antes hasta 3 años después del año actual
$anioActual  = (int)date('Y');
$temporadas = [];
for ($y = $anioActual - 2; $y <= $anioActual + 3; $y++) {
    $temporadas[] = $y . '-' . substr((string)($y + 1), 2);
}

// --- POST: parciales de la calculadora (formulario propio) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'parciales') {
    csrf_verify();
    if (isset($_POST['restaurar'])) {
        $pdo->prepare("DELETE FROM config WHERE clave='parciales_coef'")->execute();
        flash('Parciales restaurados a los valores por defecto.', 'success');
    } else {
        [$coef, $errores] = parciales_validar($_POST['par'] ?? []);
        if ($errores) {
            flash('No se han guardado los parciales: ' . implode(' ', $errores), 'danger');
        } else {
            $json = json_encode($coef);
            $pdo->prepare('INSERT INTO config (clave, valor) VALUES (?,?) ON DUPLICATE KEY UPDATE valor=?')
                ->execute(['parciales_coef', $json, $json]);
            flash('Parciales de la calculadora guardados.', 'success');
        }
    }
    header('Location: /admin/config#parciales');
    exit;
}

// --- POST: guardar ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // Temporada
    $temporada = trim($_POST['temporada_activa'] ?? '');
    if (!in_array($temporada, $temporadas, true)) $temporada = $temporadas[2];
    $pdo->prepare('INSERT INTO config (clave, valor) VALUES (?,?) ON DUPLICATE KEY UPDATE valor=?')
        ->execute(['temporada_activa', $temporada, $temporada]);

    // Tienda de equipación (activa/próximamente)
    $equipacionHabilitada = isset($_POST['equipacion_habilitada']) ? '1' : '0';
    $pdo->prepare('INSERT INTO config (clave, valor) VALUES (?,?) ON DUPLICATE KEY UPDATE valor=?')
        ->execute(['equipacion_habilitada', $equipacionHabilitada, $equipacionHabilitada]);

    // Tiempos FINA
    $finaData = [];
    foreach ($_POST['fina'] ?? [] as $prueba => $sexoArr) {
        foreach ($sexoArr as $sexo => $piscinaArr) {
            foreach ($piscinaArr as $piscina => $val) {
                $val = trim($val);
                if ($val !== '') {
                    $seg = tiempo_a_segundos($val);
                    if ($seg > 0) $finaData["{$prueba}_{$sexo}_{$piscina}"] = round($seg, 2);
                }
            }
        }
    }
    $finaJson = json_encode($finaData);
    $pdo->prepare('INSERT INTO config (clave, valor) VALUES (?,?) ON DUPLICATE KEY UPDATE valor=?')
        ->execute(['fina_times', $finaJson, $finaJson]);

    // Edades por categoría (primero, para usar sus rangos al guardar mínimas)
    $edadesData = [];
    foreach ($defaultEdades as $cat => $defaults) {
        $min = (int)($_POST['edades'][$cat]['min'] ?? $defaults['min']);
        $max = (int)($_POST['edades'][$cat]['max'] ?? $defaults['max']);
        if ($min > 0 && $max >= $min) $edadesData[$cat] = ['min' => $min, 'max' => $max];
    }
    $edadesJson = json_encode($edadesData);
    $pdo->prepare('INSERT INTO config (clave, valor) VALUES (?,?) ON DUPLICATE KEY UPDATE valor=?')
        ->execute(['minimas_edats', $edadesJson, $edadesJson]);

    // Mínimas RFEN — formato:
    //   con edad:    $minData[prueba][piscina][sexo][cat][age]  p.ej. ['alevin']['12']
    //   sin edad:    $minData[prueba][piscina][sexo][cat]        p.ej. ['sub20'] = float|null
    $minData = [];
    foreach ($MIN_PRUEBAS as $prueba) {
        foreach (['25m', '50m'] as $piscina) {
            foreach (['M', 'F'] as $sexo) {
                // Alevín, Infantil, Junior — un valor por edad concreta
                foreach ($edadesData as $cat => $rang) {
                    for ($e = $rang['min']; $e <= $rang['max']; $e++) {
                        $age = (string)$e;
                        $val = trim($_POST['min'][$prueba][$piscina][$sexo][$cat][$age] ?? '');
                        $minData[$prueba][$piscina][$sexo][$cat][$age] = ($val !== '') ? round(tiempo_a_segundos($val), 2) : null;
                    }
                }
                // Sub-20 y Absoluto — valor único directamente
                foreach (['sub20', 'absoluto'] as $cat) {
                    $val = trim($_POST['min'][$prueba][$piscina][$sexo][$cat] ?? '');
                    $minData[$prueba][$piscina][$sexo][$cat] = ($val !== '') ? round(tiempo_a_segundos($val), 2) : null;
                }
            }
        }
    }
    $minJson = json_encode($minData);
    $pdo->prepare('INSERT INTO config (clave, valor) VALUES (?,?) ON DUPLICATE KEY UPDATE valor=?')
        ->execute(['minimas_rfen', $minJson, $minJson]);

    flash('Configuración guardada correctamente.', 'success');
    header('Location: /admin/config');
    exit;
}

// --- Cargar valores desde BD ---
$configRows = $pdo->query('SELECT clave, valor FROM config')->fetchAll(PDO::FETCH_KEY_PAIR);
$finaData   = json_decode($configRows['fina_times']   ?? '{}', true) ?? [];
$minData    = json_decode($configRows['minimas_rfen'] ?? '{}', true) ?? [];
$edadesData  = array_merge($defaultEdades, json_decode($configRows['minimas_edats'] ?? '{}', true) ?? []);
$equipacionHabilitada = equipacion_habilitada($pdo);
$parcialesCoef = parciales_coef($pdo);

// Helper: tiempo FINA formateado para un input
function cfg_fina(array $data, string $prueba, string $sexo, string $piscina): string {
    $key = "{$prueba}_{$sexo}_{$piscina}";
    return isset($data[$key]) ? segundos_a_tiempo((float)$data[$key]) : '';
}

// Para categorías con edad (alevin/infantil/junior): $data[prueba][pisc][sexo][cat][age]
function cfg_min_age(array $data, string $prueba, string $piscina, string $sexo, string $cat, string $age): string {
    $val = $data[$prueba][$piscina][$sexo][$cat][$age] ?? null;
    return ($val !== null) ? segundos_a_tiempo((float)$val) : '';
}

// Para sub20/absoluto: $data[prueba][pisc][sexo][cat] (valor directo)
function cfg_min(array $data, string $prueba, string $piscina, string $sexo, string $cat): string {
    $val = $data[$prueba][$piscina][$sexo][$cat] ?? null;
    if (is_array($val)) return '';
    return ($val !== null) ? segundos_a_tiempo((float)$val) : '';
}

render_header('Configuración', 'admin-config');
render_admin_layout('config', function() use ($configRows, $finaData, $minData, $edadesData, $FINA_PRUEBAS, $MIN_PRUEBAS_BY_GROUP, $MIN_CATS, $temporadas, $equipacionHabilitada, $parcialesCoef) {
?>

<h1>Configuración</h1>

<?php render_flash(); ?>

<form method="POST" id="form-config">

  <!-- ========== General ========== -->
  <div class="card mb-6">
    <h2 style="font-size:16px;font-weight:700;margin-bottom:20px;">
      <i class="bi bi-gear-fill"></i> General
    </h2>
    <div class="form-group" style="max-width:300px;">
      <label class="form-label">Temporada activa</label>
      <select name="temporada_activa" class="form-control">
        <?php foreach ($temporadas as $t): ?>
          <option value="<?= e($t) ?>" <?= ($configRows['temporada_activa'] ?? '') === $t ? 'selected' : '' ?>><?= e($t) ?></option>
        <?php endforeach; ?>
      </select>
      <div class="form-hint">Se usa en marcas y rankings.</div>
    </div>
    <div class="form-group" style="margin-top:16px;margin-bottom:0;">
      <label class="form-label" style="display:flex;align-items:center;gap:8px;font-weight:400;">
        <input type="checkbox" name="equipacion_habilitada" value="1" style="width:auto;" <?= $equipacionHabilitada ? 'checked' : '' ?>>
        Tienda de equipación activa para socios
      </label>
      <div class="form-hint">Si está desmarcado, los socios ven "Próximamente" en vez del catálogo. La directiva sigue pudiendo gestionar el catálogo (fotos, artículos, tallas) mientras tanto.</div>
    </div>
  </div>

  <!-- ========== Tiempos FINA ========== -->
  <div class="card mb-6">
    <div class="card-header">
      <div>
        <h2 class="card-title"><i class="bi bi-stopwatch-fill"></i> Tiempos FINA</h2>
        <p class="text-muted text-sm" style="margin-top:4px;">
          Tiempos mundiales de referencia para el cálculo de puntos AQUA.<br>
          Formato: <code>ss.cc</code> o <code>m:ss.cc</code> &nbsp;·&nbsp; <strong>Masc.</strong> = Masculino &nbsp;·&nbsp; <strong>Fem.</strong> = Femenino
        </p>
      </div>
    </div>

    <?php foreach ($FINA_PRUEBAS as $grupo => $pruebas): ?>
    <div class="marks-section">
      <div class="marks-section-title"><?= $grupo ?></div>
      <div class="table-wrapper">
        <table class="config-table">
          <thead>
            <tr>
              <th rowspan="2" style="min-width:120px;">Prueba</th>
              <th colspan="2" style="text-align:center;background:#eef2ff;color:var(--blue);">Masculino</th>
              <th colspan="2" style="text-align:center;background:#fdf2f8;color:#9d174d;">Femenino</th>
            </tr>
            <tr>
              <th style="background:#f0f4ff;">25m</th>
              <th style="background:#f0f4ff;">50m</th>
              <th style="background:#fdf2f8;">25m</th>
              <th style="background:#fdf2f8;">50m</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($pruebas as $prueba): ?>
            <tr>
              <td style="font-weight:600;font-size:13px;"><?= e(ucfirst($prueba)) ?></td>
              <?php foreach (['M', 'F'] as $sexo): ?>
                <?php foreach (['25m', '50m'] as $pisc): ?>
                  <?php
                  $noExiste = ($prueba === '100 estilos' && $pisc === '50m');
                  $val = cfg_fina($finaData, $prueba, $sexo, $pisc);
                  $bg  = $sexo === 'M' ? 'background:#f8faff;' : 'background:#fdf7fb;';
                  ?>
                  <td style="<?= $bg ?>">
                    <?php if ($noExiste): ?>
                      <span class="text-muted" style="font-size:12px;padding:0 8px;">—</span>
                    <?php else: ?>
                      <input type="text"
                             name="fina[<?= e($prueba) ?>][<?= $sexo ?>][<?= $pisc ?>]"
                             value="<?= e($val) ?>"
                             class="config-input"
                             placeholder="ss.cc">
                    <?php endif; ?>
                  </td>
                <?php endforeach; ?>
              <?php endforeach; ?>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
    <?php endforeach; ?>
  </div>

  <!-- ========== Mínimas RFEN ========== -->
  <div class="card mb-6">
    <div class="card-header">
      <div>
        <h2 class="card-title"><i class="bi bi-trophy-fill"></i> Mínimas RFEN</h2>
        <p class="text-muted text-sm" style="margin-top:4px;">
          Tiempos mínimos requeridos por categoría para competiciones nacionales.<br>
          Formato: <code>ss.cc</code> o <code>m:ss.cc</code> &nbsp;·&nbsp; Dejar vacío si no existe mínima para esa combinación.
        </p>
      </div>
    </div>

    <!-- Selectores: categoría + piscina -->
    <div style="display:flex;gap:20px;align-items:flex-end;flex-wrap:wrap;margin-bottom:28px;">
      <div class="form-group" style="margin:0;">
        <label class="form-label">Categoría</label>
        <select id="min-cat-select" class="form-control" style="min-width:150px;" onchange="updateMinView()">
          <?php foreach ($MIN_CATS as $cat => $label): ?>
            <option value="<?= $cat ?>"><?= $label ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div style="display:flex;gap:8px;">
        <button type="button" class="pisc-btn active" id="mintab-25m" onclick="showMinPisc('25m')">
          <i class="bi bi-water"></i> 25 metros
        </button>
        <button type="button" class="pisc-btn" id="mintab-50m" onclick="showMinPisc('50m')">
          <i class="bi bi-water"></i> 50 metros
        </button>
      </div>
    </div>

    <!-- Paneles: uno por cada combinación categoría × piscina -->
    <?php foreach (array_keys($MIN_CATS) as $cat): ?>
      <?php
        $isAgeCat = isset($edadesData[$cat]);
        $ages = $isAgeCat ? range($edadesData[$cat]['min'], $edadesData[$cat]['max']) : [];
      ?>
      <?php foreach (['25m', '50m'] as $pisc): ?>
        <?php $isFirst = ($cat === array_key_first($MIN_CATS) && $pisc === '25m'); ?>
        <div id="min-<?= $cat ?>-<?= $pisc ?>" data-min-panel <?= !$isFirst ? 'style="display:none"' : '' ?>>
          <?php foreach ($MIN_PRUEBAS_BY_GROUP as $grupo => $pruebas): ?>
          <div class="marks-section">
            <div class="marks-section-title"><?= $grupo ?></div>
            <div class="table-wrapper">
              <table class="config-table" style="width:auto;">
                <thead>
                  <tr>
                    <th rowspan="2" style="min-width:130px;vertical-align:middle;">Prueba</th>
                    <?php if ($isAgeCat): ?>
                      <?php foreach ($ages as $age): ?>
                        <th colspan="2" style="text-align:center;background:#f0f4ff;border-bottom:1px solid #dde4ff;"><?= $age ?> años</th>
                      <?php endforeach; ?>
                    <?php else: ?>
                      <th style="background:#eef2ff;color:var(--blue);width:110px;">Masculino</th>
                      <th style="background:#fdf2f8;color:#9d174d;width:110px;">Femenino</th>
                    <?php endif; ?>
                  </tr>
                  <?php if ($isAgeCat): ?>
                  <tr>
                    <?php foreach ($ages as $age): $last = ($age === end($ages)); ?>
                      <th style="background:#eef2ff;color:var(--blue);width:85px;font-weight:800;">Masculino</th>
                      <th style="background:#fdf2f8;color:#9d174d;width:85px;font-weight:800;<?= !$last ? 'border-right:1px solid #ccc;' : '' ?>">Femenino</th>
                    <?php endforeach; ?>
                  </tr>
                  <?php endif; ?>
                </thead>
                <tbody>
                  <?php foreach ($pruebas as $prueba): ?>
                  <tr>
                    <td style="font-weight:600;font-size:13px;"><?= e(format_prueba($prueba)) ?></td>
                    <?php if ($isAgeCat): ?>
                      <?php foreach ($ages as $age): $lastAge = ($age === end($ages)); ?>
                        <?php foreach (['M' => '#f8faff', 'F' => '#fdf7fb'] as $sexo => $bg): ?>
                        <td style="background:<?= $bg ?>;<?= ($sexo === 'F' && !$lastAge) ? 'border-right:1px solid #ccc;' : '' ?>">
                          <input type="text"
                                 name="min[<?= e($prueba) ?>][<?= $pisc ?>][<?= $sexo ?>][<?= $cat ?>][<?= $age ?>]"
                                 value="<?= e(cfg_min_age($minData, $prueba, $pisc, $sexo, $cat, (string)$age)) ?>"
                                 class="config-input" placeholder="—">
                        </td>
                        <?php endforeach; ?>
                      <?php endforeach; ?>
                    <?php else: ?>
                      <?php foreach (['M' => '#f8faff', 'F' => '#fdf7fb'] as $sexo => $bg): ?>
                      <td style="background:<?= $bg ?>;">
                        <input type="text"
                               name="min[<?= e($prueba) ?>][<?= $pisc ?>][<?= $sexo ?>][<?= $cat ?>]"
                               value="<?= e(cfg_min($minData, $prueba, $pisc, $sexo, $cat)) ?>"
                               class="config-input" placeholder="—">
                      </td>
                      <?php endforeach; ?>
                    <?php endif; ?>
                  </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      <?php endforeach; ?>
    <?php endforeach; ?>
  </div>

  <!-- Botones -->
  <div class="d-flex gap-3" style="margin-bottom:40px;">
    <button type="submit" class="btn btn-primary">
      <i class="bi bi-check-lg"></i> Guardar cambios
    </button>
    <button type="button" class="btn btn-gray" onclick="history.back()">Cancelar</button>
  </div>

</form>

<!-- ========== Parciales calculadora ========== -->
<form method="POST" id="parciales" class="card mb-6">
  <?= csrf_field() ?>
  <input type="hidden" name="accion" value="parciales">
  <div class="card-header" style="flex-wrap:wrap;gap:12px;">
    <div>
      <h2 class="card-title"><i class="bi bi-stopwatch"></i> Parciales de la calculadora</h2>
      <div class="form-hint" style="margin-top:4px;">
        Parte del tiempo final que va a cada parcial (iguales para masculino y femenino).
        50m: 2 parciales de 25m · 100m: 4 de 25m · 200m: 4 de 50m.
      </div>
    </div>
  </div>

  <div style="background:#f8fafc;border:1px solid #e5e7eb;border-radius:8px;padding:14px 16px;margin-bottom:16px;">
    <div style="font-weight:600;font-size:14px;margin-bottom:8px;"><i class="bi bi-cloud-download"></i> Importar de World Aquatics</div>
    <div class="form-hint" style="margin-bottom:10px;">
      Calcula la media de finales y semifinales de los campeonatos elegidos y rellena la tabla
      (no se guarda hasta pulsar «Guardar parciales»). Para 50m y 100m hacen falta campeonatos de
      <strong>piscina corta</strong>: en piscina larga solo hay parciales cada 50m.
    </div>
    <div id="wa-comps" class="text-sm text-muted">
      <button type="button" class="btn btn-secondary btn-sm" onclick="waCargarCompeticiones()">Ver campeonatos</button>
    </div>
    <div id="wa-acciones" style="display:none;margin-top:12px;align-items:center;gap:14px;flex-wrap:wrap;">
      <span class="text-sm">Rellenar:</span>
      <label class="text-sm"><input type="checkbox" id="wa-d50" style="width:auto;"> 50m</label>
      <label class="text-sm"><input type="checkbox" id="wa-d100" checked style="width:auto;"> 100m</label>
      <label class="text-sm"><input type="checkbox" id="wa-d200" checked style="width:auto;"> 200m</label>
      <button type="button" class="btn btn-primary btn-sm" id="wa-btn" onclick="waImportar()">Importar</button>
    </div>
    <div id="wa-estado" class="text-sm" style="margin-top:10px;"></div>
  </div>

  <div class="table-wrapper">
    <table class="config-table">
      <thead>
        <tr><th style="text-align:left;">Prueba</th><th>P1</th><th>P2</th><th>P3</th><th>P4</th><th>Suma</th><th>Datos</th></tr>
      </thead>
      <tbody>
        <?php foreach (PARCIALES_PRUEBAS as $p): $vals = $parcialesCoef[$p]; ?>
        <tr data-par-row="<?= e($p) ?>">
          <td style="font-weight:600;"><?= e(format_prueba($p)) ?></td>
          <?php for ($i = 0; $i < 4; $i++): ?>
            <td>
              <?php if (isset($vals[$i])): ?>
                <input type="text" inputmode="decimal" class="config-input par-input" name="par[<?= e($p) ?>][<?= $i ?>]"
                       value="<?= number_format($vals[$i], 3, '.', '') ?>" oninput="parSuma('<?= e($p) ?>')">
              <?php endif; ?>
            </td>
          <?php endfor; ?>
          <td class="par-suma text-sm" style="font-family:monospace;"></td>
          <td class="par-n text-sm text-muted"></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <div class="d-flex gap-3" style="margin-top:16px;flex-wrap:wrap;">
    <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg"></i> Guardar parciales</button>
    <button type="button" class="btn btn-gray" onclick="parAbrirModal()">Restaurar valores por defecto</button>
  </div>

  <div id="modal-par-restaurar" class="modal-overlay" style="display:none;" onclick="if (event.target === this) parCerrarModal()">
    <div class="modal-box" style="max-width:440px;" role="dialog" aria-modal="true" aria-labelledby="modal-par-titulo">
      <div class="modal-header">
        <h3 id="modal-par-titulo"><i class="bi bi-arrow-counterclockwise"></i> Restaurar parciales</h3>
        <button type="button" class="modal-close" onclick="parCerrarModal()" aria-label="Cerrar">&times;</button>
      </div>
      <div class="modal-body">
        <p style="margin:0 0 8px;">Se borrarán los parciales guardados y la calculadora volverá a los valores por defecto.</p>
        <p class="text-sm text-muted" style="margin:0;">50m: coeficientes del club · 100m y 200m: Mundial de piscina corta 2024.</p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-gray" onclick="parCerrarModal()">Cancelar</button>
        <button type="submit" name="restaurar" value="1" class="btn btn-danger"><i class="bi bi-arrow-counterclockwise"></i> Restaurar</button>
      </div>
    </div>
  </div>
</form>

<style>
.config-input {
  width: 78px;
  padding: 4px 6px;
  font-size: 12px;
  font-family: monospace;
  text-align: center;
  border: 1.5px solid #e0e0e0;
  border-radius: 6px;
  background: white;
  color: var(--text);
  transition: border-color 0.15s;
}
.config-input:focus { outline: none; border-color: var(--blue); }
.config-input::placeholder { color: #ccc; }
.config-table td { padding: 7px 10px; }
.config-table th { padding: 8px 10px; }

.pisc-btn {
  padding: 7px 18px;
  font-size: 13px;
  font-weight: 600;
  border: 2px solid #ddd;
  border-radius: 8px;
  background: white;
  color: #555;
  cursor: pointer;
  transition: all 0.15s;
}
.pisc-btn:hover { border-color: var(--blue); color: var(--blue); }
.pisc-btn.active { border-color: var(--blue); background: var(--blue); color: white; }
</style>

<script>
var _minActivePisc = '25m';

function updateMinView() {
  var cat = document.getElementById('min-cat-select').value;
  document.querySelectorAll('[data-min-panel]').forEach(function(el) {
    el.style.display = 'none';
  });
  var target = document.getElementById('min-' + cat + '-' + _minActivePisc);
  if (target) target.style.display = '';
}

// ── Parciales ────────────────────────────────────────────────
function parAbrirModal()  { document.getElementById('modal-par-restaurar').style.display = 'flex'; }
function parCerrarModal() { document.getElementById('modal-par-restaurar').style.display = 'none'; }
document.addEventListener('keydown', function(e) { if (e.key === 'Escape') parCerrarModal(); });
function parSuma(p) {
  var row = document.querySelector('[data-par-row="' + p + '"]');
  var total = 0;
  row.querySelectorAll('.par-input').forEach(function(i) { total += parseFloat(i.value.replace(',', '.')) || 0; });
  var cell = row.querySelector('.par-suma');
  cell.textContent = total.toFixed(3);
  cell.style.color = Math.abs(total - 1) > 0.02 ? 'var(--red)' : 'var(--green)';
}
document.querySelectorAll('[data-par-row]').forEach(function(r) { parSuma(r.dataset.parRow); });

function waEstado(html, color) {
  var el = document.getElementById('wa-estado');
  el.innerHTML = html;
  el.style.color = color || '';
}

async function waJson(qs) {
  var r = await fetch('/admin/parciales_wa?' + qs, { credentials: 'same-origin' });
  var data = await r.json().catch(function() { return { error: 'Respuesta no válida del servidor.' }; });
  if (!r.ok || data.error) throw new Error(data.error || ('Error ' + r.status));
  return data;
}

function escHtml(s) {
  var d = document.createElement('div'); d.textContent = s; return d.innerHTML;
}

async function waCargarCompeticiones() {
  var box = document.getElementById('wa-comps');
  box.innerHTML = 'Cargando campeonatos…';
  try {
    var data = await waJson('accion=competiciones');
    var marcado = false;
    box.innerHTML = data.competiciones.map(function(c) {
      // Por defecto: el campeonato de piscina corta más reciente
      var chk = c.corta && !marcado; if (chk) marcado = true;
      return '<label style="display:block;margin:3px 0;"><input type="checkbox" class="wa-comp" style="width:auto;" value="' + c.id + '"' + (chk ? ' checked' : '') + '> '
        + escHtml(c.fecha) + ' · ' + escHtml(c.nombre)
        + (c.corta ? ' <span class="badge badge-success">25m</span>' : '') + '</label>';
    }).join('');
    box.style.maxHeight = '220px'; box.style.overflowY = 'auto';
    document.getElementById('wa-acciones').style.display = 'flex';
  } catch (e) {
    box.innerHTML = '<span style="color:var(--red)">' + escHtml(e.message) + '</span> '
      + '<button type="button" class="btn btn-secondary btn-sm" onclick="waCargarCompeticiones()">Reintentar</button>';
  }
}

async function waImportar() {
  var comps = Array.from(document.querySelectorAll('.wa-comp:checked')).map(function(c) { return c.value; });
  var dists = ['50', '100', '200'].filter(function(d) { return document.getElementById('wa-d' + d).checked; });
  if (!comps.length) { waEstado('Elige al menos un campeonato.', 'var(--red)'); return; }
  if (!dists.length) { waEstado('Elige qué distancias rellenar.', 'var(--red)'); return; }

  var btn = document.getElementById('wa-btn');
  btn.disabled = true;
  var sumas = {}, fallos = [];
  try {
    var pruebas = [];
    for (var i = 0; i < comps.length; i++) {
      waEstado('Leyendo pruebas del campeonato ' + (i + 1) + ' de ' + comps.length + '…');
      try {
        var d = await waJson('accion=pruebas&comp=' + encodeURIComponent(comps[i]));
        pruebas = pruebas.concat(d.pruebas.filter(function(p) { return dists.indexOf(String(parseInt(p.prueba))) !== -1; }));
      } catch (e) { fallos.push('campeonato ' + comps[i]); }
    }
    for (var j = 0; j < pruebas.length; j++) {
      var p = pruebas[j];
      waEstado('Descargando ' + (j + 1) + ' de ' + pruebas.length + ': ' + escHtml(p.nombre) + '…');
      try {
        var m = await waJson('accion=muestras&id=' + encodeURIComponent(p.id) + '&prueba=' + encodeURIComponent(p.prueba));
        m.muestras.forEach(function(arr) {
          var s = sumas[p.prueba] || (sumas[p.prueba] = { n: 0, tot: arr.map(function() { return 0; }) });
          if (arr.length !== s.tot.length) return;
          s.n++;
          arr.forEach(function(v, k) { s.tot[k] += v; });
        });
      } catch (e) { fallos.push(p.nombre); }
    }

    var rellenas = 0;
    document.querySelectorAll('[data-par-row]').forEach(function(row) {
      var key = row.dataset.parRow;
      if (dists.indexOf(String(parseInt(key))) === -1) return;
      var nCell = row.querySelector('.par-n');
      var s = sumas[key];
      if (!s || !s.n) { nCell.textContent = 'sin datos'; nCell.style.color = 'var(--red)'; return; }
      var inputs = row.querySelectorAll('.par-input');
      if (inputs.length !== s.tot.length) return;
      inputs.forEach(function(inp, k) { inp.value = (s.tot[k] / s.n).toFixed(3); inp.style.background = '#fffbe6'; });
      nCell.textContent = s.n + ' nadadores'; nCell.style.color = '';
      parSuma(key);
      rellenas++;
    });

    var msg = rellenas + ' pruebas rellenadas (en amarillo). Revisa y pulsa «Guardar parciales».';
    if (fallos.length) msg += '<br><span style="color:var(--red)">Sin respuesta de World Aquatics en: ' + escHtml(fallos.join(', ')) + '. Puedes volver a importar.</span>';
    waEstado(msg, rellenas ? 'var(--green)' : 'var(--red)');
  } finally {
    btn.disabled = false;
  }
}

function showMinPisc(pisc) {
  _minActivePisc = pisc;
  ['25m','50m'].forEach(function(p) {
    document.getElementById('mintab-' + p).classList.toggle('active', p === pisc);
  });
  updateMinView();
}
</script>

<?php
});
render_footer();
