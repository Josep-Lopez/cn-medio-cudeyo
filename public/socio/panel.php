<?php
require_once dirname(__DIR__, 2) . '/config/db.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/layout.php';
require_once dirname(__DIR__, 2) . '/includes/minimas.php';
require_once dirname(__DIR__, 2) . '/includes/records_relevos.php';

require_login();
$user = current_user();

// Avatar (no está en la sesión)
$db_avatar = $pdo->prepare('SELECT avatar_url, fecha_nacimiento FROM users WHERE id=?');
$db_avatar->execute([$user['id']]);
$user_extra = $db_avatar->fetch() ?: [];
$avatar_url = $user_extra['avatar_url'] ?? null;
$minimas_datos = minimas_cargar($pdo);

// Marcas del usuario agrupadas por estilo
$nadador_activo = is_nadador_activo();
$temporada_activa = $pdo->query("SELECT valor FROM config WHERE clave='temporada_activa' LIMIT 1")->fetchColumn() ?: '2025-26';

// Temporadas disponibles para este usuario
$stmt = $pdo->prepare('SELECT DISTINCT temporada FROM marcas WHERE user_id=? ORDER BY temporada DESC');
$stmt->execute([$user['id']]);
$temporadas_usuario = $stmt->fetchAll(PDO::FETCH_COLUMN);
if (!in_array($temporada_activa, $temporadas_usuario)) {
    array_unshift($temporadas_usuario, $temporada_activa);
}

// Temporada seleccionada (GET param o activa por defecto)
$temporada = $_GET['temporada'] ?? ($nadador_activo ? $temporada_activa : ($temporadas_usuario[0] ?? $temporada_activa));
$show_all = $temporada === 'todas';

if ($show_all) {
    $stmt = $pdo->prepare('SELECT * FROM marcas WHERE user_id=? AND es_parcial=0 ORDER BY prueba, piscina');
    $stmt->execute([$user['id']]);
} else {
    $stmt = $pdo->prepare('SELECT * FROM marcas WHERE user_id=? AND temporada=? AND es_parcial=0 ORDER BY prueba, piscina');
    $stmt->execute([$user['id'], $temporada]);
}
$all_marks = $stmt->fetchAll();

// Agrupar por estilo
$grupos = [
    'Libre'    => ['50L','100L','200L','400L','800L','1500L'],
    'Espalda'  => ['50E','100E','200E'],
    'Braza'    => ['50B','100B','200B'],
    'Mariposa' => ['50M','100M','200M'],
    'Estilos'  => ['100X','200X','400X'],
];

// Indexar la mejor marca por prueba+piscina para evitar mostrar una peor al haber historial
$marcas = [];
foreach ($all_marks as $m) {
    $marcas[$m['prueba']] = $marcas[$m['prueba']] ?? [];
    if (
        !isset($marcas[$m['prueba']][$m['piscina']]) ||
        (float)$m['tiempo_seg'] < (float)$marcas[$m['prueba']][$m['piscina']]['tiempo_seg']
    ) {
        $marcas[$m['prueba']][$m['piscina']] = $m;
    }
}

// Récords del club: misma lógica que el ranking
// Actual = marca que sigue siendo la mejor del club (prueba+piscina+sexo)
// Batido = marca que fue récord en su momento pero ya fue superada
$records_stmt = $pdo->prepare("
    SELECT m.id, m.prueba, m.piscina, m.tiempo, m.tiempo_seg, m.fecha_marca, u.sexo
    FROM marcas m
    JOIN users u ON u.id = m.user_id
    WHERE m.user_id = ? AND u.estado = 'activo' AND m.es_parcial = 0
      AND NOT EXISTS (
        SELECT 1 FROM marcas m2
        JOIN users u2 ON u2.id = m2.user_id
        WHERE m2.prueba = m.prueba
          AND m2.piscina = m.piscina
          AND u2.sexo = u.sexo
          AND u2.estado = 'activo'
          AND m2.es_parcial = 0
          AND m2.id != m.id
          AND m2.fecha_marca <= m.fecha_marca
          AND m2.tiempo_seg < m.tiempo_seg
      )
");
$records_stmt->execute([$user['id']]);
$user_records = $records_stmt->fetchAll();

$club_best_stmt = $pdo->query("
    SELECT m.prueba, m.piscina, u.sexo, MIN(m.tiempo_seg) AS best_seg
    FROM marcas m
    JOIN users u ON u.id = m.user_id
    WHERE u.estado = 'activo' AND m.es_parcial = 0
    GROUP BY m.prueba, m.piscina, u.sexo
");
$club_bests = [];
foreach ($club_best_stmt->fetchAll() as $cb) {
    $club_bests[$cb['prueba'] . '_' . $cb['piscina'] . '_' . $cb['sexo']] = (float)$cb['best_seg'];
}

$records_actuales_set  = ['25m' => [], '50m' => []];
$records_historicos_set = ['25m' => [], '50m' => []];
$actuales_modal  = []; // [pisc][prueba] = row del récord vigente
$historicos_modal = []; // [pisc][prueba] = row con mejor tiempo histórico
foreach ($user_records as $r) {
    $key = $r['prueba'] . '_' . $r['piscina'] . '_' . $r['sexo'];
    $pisc = $r['piscina'];
    if (!isset($records_actuales_set[$pisc])) continue;
    if (isset($club_bests[$key]) && (float)$r['tiempo_seg'] <= $club_bests[$key]) {
        $records_actuales_set[$pisc][$r['prueba']] = true;
        // Guardar mejor marca actual por prueba
        if (!isset($actuales_modal[$pisc][$r['prueba']]) || (float)$r['tiempo_seg'] < (float)$actuales_modal[$pisc][$r['prueba']]['tiempo_seg']) {
            $actuales_modal[$pisc][$r['prueba']] = $r;
        }
    } else {
        // Guardar solo la mejor marca histórica por prueba (menor tiempo_seg)
        if (!isset($records_historicos_set[$pisc][$r['prueba']])) {
            $records_historicos_set[$pisc][$r['prueba']] = true;
            $historicos_modal[$pisc][$r['prueba']] = $r + ['club_best_seg' => $club_bests[$key] ?? null];
        } elseif (isset($historicos_modal[$pisc][$r['prueba']]) && (float)$r['tiempo_seg'] < (float)$historicos_modal[$pisc][$r['prueba']]['tiempo_seg']) {
            $historicos_modal[$pisc][$r['prueba']] = $r + ['club_best_seg' => $club_bests[$key] ?? null];
        }
    }
}
$records_actuales_p = [
    '25m' => count($records_actuales_set['25m']),
    '50m' => count($records_actuales_set['50m']),
];
$records_batidos_p = [
    '25m' => count($records_historicos_set['25m']),
    '50m' => count($records_historicos_set['50m']),
];
$records_actuales = $records_actuales_p['25m'] + $records_actuales_p['50m'];
$records_relevos_user = records_relevos_de_usuario($pdo, (int)$user['id']);
$records_relevos_vigentes = count(array_filter($records_relevos_user, fn($r) => $r['vigente']));
$records_batidos = $records_batidos_p['25m'] + $records_batidos_p['50m'];

// Top 10 absoluto: en cuántas prueba+piscina está este usuario en el top 10
// Primero obtener las mejores marcas del usuario, luego contar posición por cada una
$user_best_stmt = $pdo->prepare("
    SELECT prueba, piscina, MIN(tiempo_seg) AS best_seg
    FROM marcas
    WHERE user_id = ? AND es_parcial = 0
    GROUP BY prueba, piscina
");
$user_best_stmt->execute([$user['id']]);
$user_bests = $user_best_stmt->fetchAll();

$user_top3 = ['25m' => 0, '50m' => 0];
$user_top10 = ['25m' => 0, '50m' => 0];
if ($user_bests) {
    $rank_stmt = $pdo->prepare("
        SELECT COUNT(DISTINCT m.user_id) AS ahead
        FROM marcas m
        JOIN users u ON u.id = m.user_id
        WHERE u.estado = 'activo' AND u.sexo = ?
          AND m.prueba = ? AND m.piscina = ?
          AND m.tiempo_seg < ? AND m.es_parcial = 0
    ");
    foreach ($user_bests as $ub) {
        $rank_stmt->execute([$user['sexo'], $ub['prueba'], $ub['piscina'], $ub['best_seg']]);
        $ahead = (int)$rank_stmt->fetchColumn();
        $pisc = $ub['piscina'];
        if (!isset($user_top3[$pisc])) continue;
        if ($ahead < 3) $user_top3[$pisc]++;
        if ($ahead < 10) $user_top10[$pisc]++;
    }
}
$user_top3_total = $user_top3['25m'] + $user_top3['50m'];
$user_top10_total = $user_top10['25m'] + $user_top10['50m'];

$entrenos_nuevos = contar_entrenos_nuevos($pdo, (int)$user['id']);

$avisos_coment = array_values(array_filter(avisos_comentarios($pdo, (int)$user['id']), fn($a) => (int)$a['dueno'] === (int)$user['id']));

// Próximas competiciones a las que el entrenador le ha convocado
$stmt = $pdo->prepare('
    SELECT c.id, c.nombre, c.fecha
    FROM competicion_entrenador_convocados v
    JOIN competicion_entrenador c ON c.id = v.competicion_id
    WHERE v.user_id = ? AND c.fecha >= CURDATE() AND c.convocatoria_publicada_at IS NOT NULL
    ORDER BY c.fecha, c.id
');
$stmt->execute([(int)$user['id']]);
$proximas_convocatorias = $stmt->fetchAll();

render_header('Mi panel', 'socio-panel');
?>

<div class="container page-content">
  <div class="panel-header mb-6">
    <div style="display:flex;align-items:center;gap:16px;">
      <?php if ($avatar_url): ?>
        <img src="<?= e($avatar_url) ?>" alt="<?= e($user['nombre']) ?>"
             style="width:56px;height:56px;border-radius:50%;object-fit:cover;border:3px solid var(--blue);flex-shrink:0;">
      <?php else: ?>
        <div class="navbar-user-avatar" style="width:56px;height:56px;font-size:22px;flex-shrink:0;">
          <?= strtoupper(mb_substr($user['nombre'], 0, 1)) ?>
        </div>
      <?php endif; ?>
      <div>
        <h1 style="margin-bottom:2px;">Hola, <?= e($user['nombre']) ?></h1>
        <span class="text-muted">
          <?= e(format_liga($user['liga'] ?? '')) ?> · Temporada <?= $show_all ? 'Todas' : e($temporada) ?>
          · <?= $user['sexo'] === 'M' ? 'Masculino' : 'Femenino' ?>
        </span>
      </div>
    </div>
  </div>

  <?php render_flash(); ?>

  <?php if ($entrenos_nuevos > 0): ?>
    <a href="/socio/entrenos" class="alert alert-info" style="display:flex;align-items:center;gap:10px;text-decoration:none;">
      <i class="bi bi-clipboard2-pulse-fill" style="font-size:20px;flex-shrink:0;"></i>
      <span>Tu entrenador ha publicado <strong><?= $entrenos_nuevos ?> entreno<?= $entrenos_nuevos > 1 ? 's' : '' ?> nuevo<?= $entrenos_nuevos > 1 ? 's' : '' ?></strong>. Pulsa para verlo<?= $entrenos_nuevos > 1 ? 's' : '' ?>.</span>
    </a>
  <?php endif; ?>

  <?php if ($avisos_coment): 
      // Una prueba puede tener dos hilos: el de la inscripción y el del tiempo
      $nAv = count(array_unique(array_map(fn($a) => $a['competicion_id'] . '|' . $a['prueba'], $avisos_coment))); ?>
    <a href="<?= e(count($avisos_coment) === 1 ? aviso_url($avisos_coment[0], (int)$user['id']) : '/socio/competiciones') ?>" class="alert alert-info" style="display:flex;align-items:center;gap:10px;text-decoration:none;">
      <i class="bi bi-chat-dots-fill" style="font-size:20px;flex-shrink:0;"></i>
      <span>Tienes comentarios nuevos en <strong><?= $nAv === 1 ? e(format_prueba($avisos_coment[0]['prueba']) . ' · ' . $avisos_coment[0]['competicion']) : $nAv . ' pruebas' ?></strong>. Pulsa para verlos.</span>
    </a>
  <?php endif; ?>

  <?php if ($proximas_convocatorias): ?>
    <a href="/socio/competiciones" class="alert alert-info" style="display:flex;align-items:center;gap:10px;text-decoration:none;">
      <i class="bi bi-trophy-fill" style="font-size:20px;flex-shrink:0;"></i>
      <span>Estás convocado/a a
        <?php foreach ($proximas_convocatorias as $i => $pc): ?><?= $i ? ', ' : '' ?><strong><?= e($pc['nombre']) ?></strong> (<?= date('d/m', strtotime($pc['fecha'])) ?>)<?php endforeach; ?>.
        Pulsa para ver tus pruebas.</span>
    </a>
  <?php endif; ?>

  <?php if (!$nadador_activo): ?>
    <div class="alert alert-info" style="display:flex;align-items:center;gap:10px;">
      <i class="bi bi-info-circle-fill" style="font-size:20px;flex-shrink:0;"></i>
      <span>Tu cuenta está marcada como <strong>nadador no activo</strong>. Aquí puedes consultar tus últimas marcas registradas.</span>
    </div>
  <?php endif; ?>

  <?php if ($nadador_activo): ?>
  <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:24px;">
    <a href="/socio/ranking" class="card" style="text-decoration:none;display:flex;align-items:center;gap:14px;padding:16px 20px;transition:box-shadow 0.2s;" onmouseover="this.style.boxShadow='0 4px 20px rgba(0,0,0,0.12)'" onmouseout="this.style.boxShadow=''">
      <div style="font-size:24px;color:var(--blue);"><i class="bi bi-trophy-fill"></i></div>
      <div>
        <div style="font-weight:700;font-size:14px;">Ranking de mi liga</div>
        <div class="text-muted text-sm"><?= e(format_liga($user['liga'] ?? '')) ?></div>
      </div>
    </a>
    <a href="/calculadoras" class="card" style="text-decoration:none;display:flex;align-items:center;gap:14px;padding:16px 20px;transition:box-shadow 0.2s;" onmouseover="this.style.boxShadow='0 4px 20px rgba(0,0,0,0.12)'" onmouseout="this.style.boxShadow=''">
      <div style="font-size:24px;color:var(--blue);"><i class="bi bi-calculator-fill"></i></div>
      <div>
        <div style="font-weight:700;font-size:14px;">Calculadoras</div>
        <div class="text-muted text-sm">AQUA, mínimas y parciales</div>
      </div>
    </a>
    <div class="card" style="padding:16px 20px;position:relative;display:flex;flex-direction:column;justify-content:center;">
      <span class="badge badge-blue" id="recordsPistBadge" style="cursor:pointer;font-size:11px;display:inline-flex;align-items:center;gap:4px;position:absolute;top:16px;right:20px;" onclick="toggleRecordsPiscina()" title="Cambiar piscina"><i class="bi bi-water"></i> 25m <i class="bi bi-arrow-left-right" style="font-size:10px;opacity:.8;"></i></span>
      <div style="display:flex;align-items:center;gap:14px;">
        <div style="font-size:24px;color:#15803d;flex-shrink:0;"><i class="bi bi-trophy-fill"></i></div>
        <div>
          <div style="font-weight:700;font-size:14px;">Récords del club</div>
          <div style="display:flex;gap:12px;margin-top:2px;">
            <?php if ($records_actuales > 0): ?>
            <span style="font-size:13px;font-weight:700;color:#15803d;cursor:pointer;text-decoration:underline dotted;" title="Ver récords vigentes" id="recActualNum" data-p25="<?= $records_actuales_p['25m'] ?>" data-p50="<?= $records_actuales_p['50m'] ?>" onclick="openActualesModal()"><?= $records_actuales_p['25m'] ?> actual<?= $records_actuales_p['25m'] !== 1 ? 'es' : '' ?></span>
            <?php else: ?>
            <span style="font-size:13px;font-weight:700;color:#15803d;" id="recActualNum" data-p25="0" data-p50="0">0 actuales</span>
            <?php endif; ?>
            <?php if ($records_batidos > 0): ?>
            <span style="font-size:13px;font-weight:700;color:#a16207;cursor:pointer;text-decoration:underline dotted;" title="Ver récords históricos" id="recBatidoNum" data-p25="<?= $records_batidos_p['25m'] ?>" data-p50="<?= $records_batidos_p['50m'] ?>" onclick="openHistoricosModal()"><?= $records_batidos_p['25m'] ?> histórico<?= $records_batidos_p['25m'] !== 1 ? 's' : '' ?></span>
            <?php else: ?>
            <span style="font-size:13px;font-weight:700;color:#a16207;" id="recBatidoNum" data-p25="0" data-p50="0">0 históricos</span>
            <?php endif; ?>
          </div>
          <?php if ($records_relevos_user): ?>
          <div style="margin-top:4px;">
            <span style="font-size:13px;font-weight:700;color:var(--blue);cursor:pointer;text-decoration:underline dotted;" title="Ver récords de relevo" onclick="openRelevosModal()"><i class="bi bi-people-fill"></i> <?= count($records_relevos_user) ?> en relevo<?= count($records_relevos_user) !== 1 ? 's' : '' ?><?= $records_relevos_vigentes ? ' (' . $records_relevos_vigentes . ' vigente' . ($records_relevos_vigentes !== 1 ? 's' : '') . ')' : '' ?></span>
          </div>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <div class="card" style="padding:16px 20px;">
      <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:10px;gap:8px;">
        <div style="font-weight:700;font-size:14px;"><i class="bi bi-star-fill" style="color:#d97706;"></i> Ranking del club</div>
        <span class="badge badge-blue" id="rankingPistBadge" style="cursor:pointer;font-size:11px;display:inline-flex;align-items:center;gap:4px;" onclick="toggleRankingPiscina()" title="Cambiar piscina"><i class="bi bi-water"></i> 25m <i class="bi bi-arrow-left-right" style="font-size:10px;opacity:.8;"></i></span>
      </div>
      <div style="display:flex;gap:16px;">
        <div style="text-align:center;flex:1;">
          <div style="font-size:26px;font-weight:800;" data-p25="<?= $user_top3['25m'] ?>" data-p50="<?= $user_top3['50m'] ?>" id="rankTop3Num"><?= $user_top3['25m'] ?></div>
          <span style="display:inline-block;background:#fef3c7;color:#92400e;font-size:13px;font-weight:700;padding:3px 10px;border-radius:6px;border:1px solid #fde68a;margin-top:4px;">TOP 3</span>
        </div>
        <div style="width:1px;background:#e5e7eb;"></div>
        <div style="text-align:center;flex:1;">
          <div style="font-size:26px;font-weight:800;" data-p25="<?= $user_top10['25m'] ?>" data-p50="<?= $user_top10['50m'] ?>" id="rankTop10Num"><?= $user_top10['25m'] ?></div>
          <span style="display:inline-block;background:#fff7ed;color:#a16207;font-size:13px;font-weight:700;padding:3px 10px;border-radius:6px;border:1px solid #fed7aa;margin-top:4px;">TOP 10</span>
        </div>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <!-- Mis marcas -->
  <div class="card mb-6">
    <div class="card-header">
      <h2 class="card-title"><i class="bi bi-stopwatch-fill"></i> Mis marcas — Temporada <?= $show_all ? 'Todas' : e($temporada) ?></h2>
      <div class="d-flex gap-2 align-center flex-wrap">
        <select class="form-control" style="width:auto;min-width:130px;font-size:13px;padding:5px 10px;" onchange="window.location.href='/socio/panel?temporada='+this.value">
          <?php foreach ($temporadas_usuario as $t): ?>
            <option value="<?= e($t) ?>" <?= $temporada === $t ? 'selected' : '' ?>><?= e($t) ?></option>
          <?php endforeach; ?>
          <option value="todas" <?= $show_all ? 'selected' : '' ?>>Todas</option>
        </select>
        <span class="badge badge-blue" id="pistBadge" style="cursor:pointer;display:inline-flex;align-items:center;gap:4px;" onclick="togglePiscina()" title="Cambiar piscina"><i class="bi bi-water"></i> 25m <i class="bi bi-arrow-left-right" style="font-size:10px;opacity:.8;"></i></span>
      </div>
    </div>

    <?php if (!$all_marks): ?>
      <div class="text-center text-muted" style="padding:32px;">
        <div style="font-size:32px;margin-bottom:12px;color:var(--blue);"><i class="bi bi-person-arms-up"></i></div>
        <p>Aún no tienes marcas registradas para esta temporada.</p>
        <p class="text-sm">El administrador puede añadirlas desde el panel de gestión.</p>
      </div>
    <?php else: ?>

    <!-- Tabs piscina -->
    <div id="piscina-25" class="piscina-panel">
      <?php foreach ($grupos as $grupo => $pruebas): ?>
        <?php
        $hasMarcas = false;
        foreach ($pruebas as $p) if (isset($marcas[$p]['25m'])) { $hasMarcas = true; break; }
        if (!$hasMarcas) continue;
        ?>
        <div class="marks-section">
          <div class="marks-section-title"><?= $grupo ?></div>
          <div class="table-wrapper">
            <table>
              <thead>
                <tr><th>Prueba</th><th>Tiempo</th><th>Lugar</th><th>Fecha</th></tr>
              </thead>
              <tbody>
                <?php foreach ($pruebas as $prueba): ?>
                  <?php if (!isset($marcas[$prueba]['25m'])) continue; ?>
                  <?php $m = $marcas[$prueba]['25m']; ?>
                  <tr>
                    <td><?= e(format_prueba($prueba)) ?></td>
                    <td><span class="mark-time"><?= e($m['tiempo']) ?></span><?= render_minima_badge($minimas_datos, $m, $user['sexo'] ?? null, $user_extra['fecha_nacimiento'] ?? null, $user['liga'] ?? null) ?></td>
                    <td class="text-sm text-muted"><?= e($m['lugar'] ?? '') ?></td>
                    <td class="text-sm text-muted"><?= date('d/m/Y', strtotime($m['fecha_marca'])) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      <?php endforeach; ?>
    </div>

    <div id="piscina-50" class="piscina-panel" style="display:none;">
      <?php foreach ($grupos as $grupo => $pruebas): ?>
        <?php
        $hasMarcas = false;
        foreach ($pruebas as $p) if (isset($marcas[$p]['50m'])) { $hasMarcas = true; break; }
        if (!$hasMarcas) continue;
        ?>
        <div class="marks-section">
          <div class="marks-section-title"><?= $grupo ?></div>
          <div class="table-wrapper">
            <table>
              <thead>
                <tr><th>Prueba</th><th>Tiempo</th><th>Lugar</th><th>Fecha</th></tr>
              </thead>
              <tbody>
                <?php foreach ($pruebas as $prueba): ?>
                  <?php if (!isset($marcas[$prueba]['50m'])) continue; ?>
                  <?php $m = $marcas[$prueba]['50m']; ?>
                  <tr>
                    <td><?= e(format_prueba($prueba)) ?></td>
                    <td><span class="mark-time"><?= e($m['tiempo']) ?></span><?= render_minima_badge($minimas_datos, $m, $user['sexo'] ?? null, $user_extra['fecha_nacimiento'] ?? null, $user['liga'] ?? null) ?></td>
                    <td class="text-sm text-muted"><?= e($m['lugar'] ?? '') ?></td>
                    <td class="text-sm text-muted"><?= date('d/m/Y', strtotime($m['fecha_marca'])) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      <?php endforeach; ?>
    </div>

    <?php endif; ?>
  </div>

  <?php if ($nadador_activo): ?>
  <!-- Calendario -->
  <div class="card">
    <div class="card-header">
      <h2 class="card-title"><i class="bi bi-calendar-event-fill"></i> Calendario</h2>
    </div>
    <div class="calendar-embed">
      <iframe
        src="https://calendar.google.com/calendar/embed?src=e5aa12a1773d829adc2af7b43f0c3420350b6d0418e1159d2adcd23c69929f81%40group.calendar.google.com&ctz=Europe%2FMadrid&hl=es"
        style="border:0;width:100%;height:500px;"
        frameborder="0"
        scrolling="no">
      </iframe>
    </div>
  </div>
  <?php endif; ?>
</div>

<script>
let pisc = '25';
function togglePiscina() {
  pisc = pisc === '25' ? '50' : '25';
  document.getElementById('piscina-25').style.display = pisc === '25' ? '' : 'none';
  document.getElementById('piscina-50').style.display = pisc === '50' ? '' : 'none';
  const badge = document.getElementById('pistBadge');
  badge.textContent = '';
  const icon = document.createElement('i');
  icon.className = 'bi bi-water';
  badge.appendChild(icon);
  badge.appendChild(document.createTextNode(' ' + pisc + 'm '));
  const arrow = document.createElement('i');
  arrow.className = 'bi bi-arrow-left-right';
  arrow.style.fontSize = '10px';
  arrow.style.opacity = '.8';
  badge.appendChild(arrow);
}

let rankPisc = '25';
function paintRankNum(el, val) {
  el.textContent = val;
  const isTop3 = el.id === 'rankTop3Num';
  const activeColor = isTop3 ? '#b45309' : '#d97706';
  el.style.color = val > 0 ? activeColor : 'var(--gray)';
}
function toggleRankingPiscina() {
  rankPisc = rankPisc === '25' ? '50' : '25';
  const key = rankPisc === '25' ? 'p25' : 'p50';
  const t3 = document.getElementById('rankTop3Num');
  const t10 = document.getElementById('rankTop10Num');
  paintRankNum(t3, parseInt(t3.dataset[key], 10));
  paintRankNum(t10, parseInt(t10.dataset[key], 10));
  const badge = document.getElementById('rankingPistBadge');
  badge.textContent = '';
  const icon = document.createElement('i');
  icon.className = 'bi bi-water';
  badge.appendChild(icon);
  badge.appendChild(document.createTextNode(' ' + rankPisc + 'm '));
  const arrow = document.createElement('i');
  arrow.className = 'bi bi-arrow-left-right';
  arrow.style.fontSize = '10px';
  arrow.style.opacity = '.8';
  badge.appendChild(arrow);
}
document.addEventListener('DOMContentLoaded', function() {
  const t3 = document.getElementById('rankTop3Num');
  const t10 = document.getElementById('rankTop10Num');
  if (t3) paintRankNum(t3, parseInt(t3.dataset.p25, 10));
  if (t10) paintRankNum(t10, parseInt(t10.dataset.p25, 10));
});

let recPisc = '25';
function paintRecord(el, val, singular, plural) {
  el.textContent = val + ' ' + (val === 1 ? singular : plural);
}
function toggleRecordsPiscina() {
  recPisc = recPisc === '25' ? '50' : '25';
  const key = recPisc === '25' ? 'p25' : 'p50';
  const actual = document.getElementById('recActualNum');
  const batido = document.getElementById('recBatidoNum');
  if (actual) paintRecord(actual, parseInt(actual.dataset[key], 10), 'actual', 'actuales');
  if (batido) paintRecord(batido, parseInt(batido.dataset[key], 10), 'histórico', 'históricos');
  const badge = document.getElementById('recordsPistBadge');
  badge.textContent = '';
  const icon = document.createElement('i');
  icon.className = 'bi bi-water';
  badge.appendChild(icon);
  badge.appendChild(document.createTextNode(' ' + recPisc + 'm '));
  const arrow = document.createElement('i');
  arrow.className = 'bi bi-arrow-left-right';
  arrow.style.fontSize = '10px';
  arrow.style.opacity = '.8';
  badge.appendChild(arrow);
}
function openActualesModal() {
  document.getElementById('actualesModal').style.display = 'flex';
}
function closeActualesModal() {
  document.getElementById('actualesModal').style.display = 'none';
}
function openRelevosModal() {
  document.getElementById('relevosModal').style.display = 'flex';
}
function closeRelevosModal() {
  var m = document.getElementById('relevosModal');
  if (m) m.style.display = 'none';
}
function openHistoricosModal() {
  document.getElementById('historicosModal').style.display = 'flex';
}
function closeHistoricosModal() {
  document.getElementById('historicosModal').style.display = 'none';
}
document.addEventListener('keydown', function(e) {
  if (e.key === 'Escape') { closeActualesModal(); closeHistoricosModal(); closeRelevosModal(); }
});
</script>

<!-- Modal Récords Actuales -->
<div id="actualesModal" class="modal-overlay" style="display:none;" onclick="if(event.target===this)closeActualesModal()">
  <div class="modal-box" style="max-width:480px;width:95%;">
    <div class="modal-header">
      <h3><i class="bi bi-trophy-fill" style="color:#15803d;margin-right:8px;"></i>Récords vigentes del club</h3>
      <button class="modal-close" onclick="closeActualesModal()"><i class="bi bi-x-lg"></i></button>
    </div>
    <div class="modal-body" style="padding:16px 24px;">
      <p class="text-sm text-muted" style="margin:0 0 14px;">Pruebas donde actualmente tienes el mejor tiempo del club.</p>
      <?php
      $pisc_labels = ['25m' => '25m (piscina corta)', '50m' => '50m (piscina larga)'];
      $any_a = false;
      foreach (['25m', '50m'] as $pisc):
        if (empty($actuales_modal[$pisc])) continue;
        $any_a = true;
      ?>
      <div style="margin-bottom:18px;">
        <div style="font-weight:700;font-size:13px;color:var(--gray);margin-bottom:8px;text-transform:uppercase;letter-spacing:.5px;"><?= $pisc_labels[$pisc] ?></div>
        <table style="width:100%;border-collapse:collapse;font-size:13px;">
          <thead>
            <tr style="border-bottom:2px solid #e5e7eb;">
              <th style="text-align:left;padding:4px 6px;font-weight:600;">Prueba</th>
              <th style="text-align:center;padding:4px 6px;font-weight:600;">Tu marca</th>
              <th style="text-align:center;padding:4px 6px;font-weight:600;">Fecha</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($actuales_modal[$pisc] as $prueba => $a): ?>
            <tr style="border-bottom:1px solid #f0f0f0;">
              <td style="padding:6px 6px;font-weight:600;"><?= e(format_prueba($prueba)) ?></td>
              <td style="padding:6px 6px;text-align:center;color:#15803d;font-weight:700;"><?= e($a['tiempo']) ?></td>
              <td style="padding:6px 6px;text-align:center;color:var(--gray);"><?= date('d/m/Y', strtotime($a['fecha_marca'])) ?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endforeach; ?>
      <?php if (!$any_a): ?>
        <p class="text-muted text-sm" style="text-align:center;padding:16px 0;">Sin datos.</p>
      <?php endif; ?>
    </div>
    <div class="modal-footer" style="justify-content:flex-end;">
      <a href="/socio/records" class="btn btn-secondary js-loading-link" style="font-size:13px;">Ver tabla de récords</a>
      <button class="btn btn-primary" onclick="closeActualesModal()">Cerrar</button>
    </div>
  </div>
</div>

<!-- Modal Récords Históricos -->
<div id="historicosModal" class="modal-overlay" style="display:none;" onclick="if(event.target===this)closeHistoricosModal()">
  <div class="modal-box" style="max-width:560px;width:95%;">
    <div class="modal-header">
      <h3><i class="bi bi-trophy" style="color:#a16207;margin-right:8px;"></i>Récords históricos del club</h3>
      <button class="modal-close" onclick="closeHistoricosModal()"><i class="bi bi-x-lg"></i></button>
    </div>
    <div class="modal-body" style="padding:16px 24px;">
      <p class="text-sm text-muted" style="margin:0 0 14px;">Marcas tuyas que fueron récord del club en su momento pero han sido superadas.</p>
      <?php
      $pisc_labels = ['25m' => '25m (piscina corta)', '50m' => '50m (piscina larga)'];
      $any_h = false;
      foreach (['25m', '50m'] as $pisc):
        if (empty($historicos_modal[$pisc])) continue;
        $any_h = true;
      ?>
      <div style="margin-bottom:18px;">
        <div style="font-weight:700;font-size:13px;color:var(--gray);margin-bottom:8px;text-transform:uppercase;letter-spacing:.5px;"><?= $pisc_labels[$pisc] ?></div>
        <table style="width:100%;border-collapse:collapse;font-size:13px;">
          <thead>
            <tr style="border-bottom:2px solid #e5e7eb;">
              <th style="text-align:left;padding:4px 6px;font-weight:600;">Prueba</th>
              <th style="text-align:center;padding:4px 6px;font-weight:600;">Tu marca</th>
              <th style="text-align:center;padding:4px 6px;font-weight:600;">Fecha</th>
              <th style="text-align:center;padding:4px 6px;font-weight:600;">Récord actual</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($historicos_modal[$pisc] as $prueba => $h): ?>
            <tr style="border-bottom:1px solid #f0f0f0;">
              <td style="padding:6px 6px;font-weight:600;"><?= e(format_prueba($prueba)) ?></td>
              <td style="padding:6px 6px;text-align:center;color:#a16207;font-weight:700;"><?= e($h['tiempo']) ?></td>
              <td style="padding:6px 6px;text-align:center;color:var(--gray);"><?= date('d/m/Y', strtotime($h['fecha_marca'])) ?></td>
              <td style="padding:6px 6px;text-align:center;color:#15803d;font-weight:700;"><?= $h['club_best_seg'] ? e(segundos_a_tiempo((float)$h['club_best_seg'])) : '—' ?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endforeach; ?>
      <?php if (!$any_h): ?>
        <p class="text-muted text-sm" style="text-align:center;padding:16px 0;">Sin datos.</p>
      <?php endif; ?>
    </div>
    <div class="modal-footer" style="justify-content:flex-end;">
      <a href="/socio/records" class="btn btn-secondary js-loading-link" style="font-size:13px;">Ver récords vigentes</a>
      <button class="btn btn-primary" onclick="closeHistoricosModal()">Cerrar</button>
    </div>
  </div>
</div>

<?php if ($records_relevos_user): ?>
<!-- Modal Récords de relevo -->
<div id="relevosModal" class="modal-overlay" style="display:none;" onclick="if(event.target===this)closeRelevosModal()">
  <div class="modal-box" style="max-width:760px;width:95%;">
    <div class="modal-header">
      <h3><i class="bi bi-people-fill" style="color:var(--blue);margin-right:8px;"></i>Mis récords de relevo</h3>
      <button class="modal-close" onclick="closeRelevosModal()"><i class="bi bi-x-lg"></i></button>
    </div>
    <div class="modal-body" style="padding:16px 24px;">
      <p class="text-sm text-muted" style="margin:0 0 14px;">Relevos del club que han sido récord y en los que has nadado.</p>
      <?php render_records_relevos_usuario($records_relevos_user); ?>
    </div>
    <div class="modal-footer" style="justify-content:flex-end;">
      <a href="/socio/records" class="btn btn-secondary js-loading-link" style="font-size:13px;">Ver tabla de récords</a>
      <button class="btn btn-primary" onclick="closeRelevosModal()">Cerrar</button>
    </div>
  </div>
</div>
<?php endif; ?>

<?php render_footer(); ?>
