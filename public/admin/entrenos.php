<?php
require_once dirname(__DIR__, 2) . '/config/db.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/layout.php';
require_once dirname(__DIR__, 2) . '/includes/grupos.php';
require_once dirname(__DIR__, 2) . '/includes/entrenos.php';

require_admin_area(['director_tecnico', 'entrenador']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Si el POST supera post_max_size PHP vacía $_POST y $_FILES (y el token CSRF con ellos)
    if (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        flash('Los archivos superan el tamaño máximo permitido. Sube menos archivos a la vez.', 'danger');
        header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? '/admin/entrenos'));
        exit;
    }
    csrf_verify();
    $accion = $_POST['accion'] ?? '';
    $uid = (int)current_user()['id'];

    if ($accion === 'guardar_objetivo') {
        $texto = (string)($_POST['texto'] ?? '');
        try {
            guardar_objetivo_entreno($pdo, $uid, $_POST['tipo'] ?? '', $_POST['fecha'] ?? '', $texto);
            flash(trim($texto) === '' ? 'Objetivo borrado.' : 'Objetivo guardado.', 'success');
        } catch (Throwable $ex) {
            flash('Error: ' . $ex->getMessage(), 'danger');
        }
        $mes = is_string($_POST['mes'] ?? null) ? $_POST['mes'] : '';
        if (!preg_match('/^\d{4}-\d{2}$/', $mes)) {
            $mes = date('Y-m');
        }
        header('Location: /admin/entrenos?mes=' . $mes);
        exit;
    }

    if ($accion === 'crear') {
        try {
            $id = crear_entreno($pdo, $_POST['titulo'] ?? '', $_POST['fecha'] ?? '', $_POST['descripcion'] ?? null,
                (array)($_POST['grupos'] ?? []), (array)($_POST['nadadores'] ?? []), $uid);
        } catch (Throwable $ex) {
            flash('Error: ' . $ex->getMessage(), 'danger');
            header('Location: /admin/entrenos?accion=nuevo');
            exit;
        }
        $errores = subir_archivos_entreno($pdo, $id, $_FILES['archivos'] ?? []);
        $borrador = entreno_es_borrador($pdo, $id);
        if ($errores) {
            flash(($borrador ? 'Entreno guardado como borrador (solo lo ves tú), pero algunos archivos no se subieron: ' : 'Entreno publicado, pero algunos archivos no se subieron: ') . implode(' · ', $errores), 'warning');
        } elseif ($borrador) {
            flash('Entreno guardado como borrador (solo lo ves tú).', 'success');
        } else {
            flash('Entreno publicado.', 'success');
        }
        header('Location: /admin/entrenos?ver=' . $id);
        exit;
    }

    if ($accion === 'editar') {
        $id = (int)$_POST['id'];
        $entreno = obtener_entreno($pdo, $id);
        if (!$entreno || (entreno_es_borrador($pdo, $id) && (int)$entreno['creado_por'] !== $uid)) {
            flash('Entreno no encontrado.', 'danger');
            header('Location: /admin/entrenos');
            exit;
        }
        try {
            actualizar_entreno($pdo, $id, $_POST['titulo'] ?? '', $_POST['fecha'] ?? '', $_POST['descripcion'] ?? null,
                (array)($_POST['grupos'] ?? []), (array)($_POST['nadadores'] ?? []));
            $errores = subir_archivos_entreno($pdo, $id, $_FILES['archivos'] ?? []);
            $borrador = entreno_es_borrador($pdo, $id);
            if ($errores) {
                flash(($borrador ? 'Entreno guardado como borrador (solo lo ves tú), pero algunos archivos no se subieron: ' : 'Cambios guardados, pero algunos archivos no se subieron: ') . implode(' · ', $errores), 'warning');
            } elseif ($borrador) {
                flash('Entreno guardado como borrador (solo lo ves tú).', 'success');
            } else {
                flash('Entreno actualizado.', 'success');
            }
        } catch (Throwable $ex) {
            flash('Error: ' . $ex->getMessage(), 'danger');
        }
        header('Location: /admin/entrenos?ver=' . $id);
        exit;
    }

    if ($accion === 'eliminar_archivo') {
        $id = (int)$_POST['id'];
        $entreno = obtener_entreno($pdo, $id);
        if (!$entreno || (entreno_es_borrador($pdo, $id) && (int)$entreno['creado_por'] !== $uid)) {
            flash('Entreno no encontrado.', 'danger');
            header('Location: /admin/entrenos');
            exit;
        }
        $a = obtener_archivo_entreno($pdo, (int)$_POST['archivo_id']);
        if ($a && (int)$a['entreno_id'] === $id) {
            eliminar_archivo_entreno($pdo, (int)$a['id']);
            flash('Archivo eliminado.', 'success');
        }
        header('Location: /admin/entrenos?ver=' . $id);
        exit;
    }

    if ($accion === 'eliminar') {
        $id = (int)$_POST['id'];
        $entreno = obtener_entreno($pdo, $id);
        if (!$entreno || (entreno_es_borrador($pdo, $id) && (int)$entreno['creado_por'] !== $uid)) {
            flash('Entreno no encontrado.', 'danger');
            header('Location: /admin/entrenos');
            exit;
        }
        eliminar_entreno($pdo, $id);
        flash('Entreno eliminado.', 'success');
        header('Location: /admin/entrenos');
        exit;
    }
}

$accion = $_GET['accion'] ?? '';
$verId = isset($_GET['ver']) ? (int)$_GET['ver'] : 0;
$filtroGrupo = (int)($_GET['grupo'] ?? 0);
$grupos = listar_grupos($pdo);
$uid = (int)current_user()['id'];
$vista = ($_GET['vista'] ?? '') === 'lista' ? 'lista' : 'calendario';

render_header('Entrenos', 'admin-entrenos');
render_admin_layout('entrenos', function() use ($accion, $verId, $filtroGrupo, $grupos, $pdo, $uid, $vista) {

    // Formulario común a nuevo/editar
    $form = function(?array $entreno, array $seleccionados, array $nadSel) use ($grupos, $pdo) {
        $nadadores = listar_nadadores_para_entreno($pdo, $entreno ? $nadSel : []);
        // Los elegidos primero
        usort($nadadores, fn($a, $b) => in_array((int)$b['id'], $nadSel, true) <=> in_array((int)$a['id'], $nadSel, true));
        $fechaDefault = date('Y-m-d');
        $fechaGet = is_string($_GET['fecha'] ?? null) ? $_GET['fecha'] : '';
        if (!$entreno && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $fechaGet, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            $fechaDefault = $fechaGet;
        }
?>
  <?= csrf_field() ?>
  <div class="form-group">
    <label class="form-label">Título *</label>
    <input type="text" name="titulo" class="form-control" required maxlength="150"
           value="<?= e($entreno['titulo'] ?? '') ?>" placeholder="Ej.: Series aeróbicas 4x400">
  </div>
  <div class="form-group">
    <label class="form-label">Fecha del entreno *</label>
    <input type="date" name="fecha" class="form-control" required style="max-width:200px;"
           value="<?= e($entreno['fecha'] ?? $fechaDefault) ?>">
  </div>
  <h3 style="margin:8px 0 4px;">Compartir con</h3>
  <div class="form-group">
    <label class="form-label">Grupos</label>
    <?php if (!$grupos): ?>
      <p class="text-muted">No hay grupos de entrenamiento. <a href="/admin/grupos?accion=nuevo">Crea uno primero</a>.</p>
    <?php else: ?>
      <div class="entreno-grupos">
        <?php foreach ($grupos as $g): ?>
          <label class="entreno-grupo">
            <input type="checkbox" name="grupos[]" value="<?= (int)$g['id'] ?>" <?= in_array((int)$g['id'], $seleccionados, true) ? 'checked' : '' ?>>
            <span><?= e($g['nombre']) ?></span>
            <span class="entreno-grupo-num"><?= (int)$g['num_nadadores'] ?></span>
          </label>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
  <div class="form-group">
    <label class="form-label" for="entreno-buscar">Nadadores concretos</label>
    <input type="search" id="entreno-buscar" class="form-control" placeholder="Buscar deportista…" autocomplete="off">
    <div class="entreno-grupos entreno-nadadores" id="entreno-nadadores">
      <?php foreach ($nadadores as $n): ?>
        <label class="entreno-grupo">
          <input type="checkbox" name="nadadores[]" value="<?= (int)$n['id'] ?>" <?= in_array((int)$n['id'], $nadSel, true) ? 'checked' : '' ?>>
          <span><?= e($n['nombre']) ?></span>
        </label>
      <?php endforeach; ?>
    </div>
    <p class="text-muted text-sm" style="margin-top:6px;"><strong id="entreno-nad-num">0</strong> elegidos. Si no eliges ningún grupo ni nadador, el entreno queda como <strong>borrador</strong> y solo lo ves tú. Puedes compartirlo más tarde.</p>
  </div>
  <script>
  (function () {
    var caja = document.getElementById('entreno-nadadores'), buscar = document.getElementById('entreno-buscar');
    function norm(s) { return s.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); }
    function contar() { document.getElementById('entreno-nad-num').textContent = caja.querySelectorAll('input:checked').length; }
    buscar.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') ev.preventDefault(); });
    buscar.addEventListener('input', function () {
      var palabras = norm(buscar.value).split(/\s+/);
      caja.querySelectorAll('label').forEach(function (l) {
        var t = norm(l.textContent);
        l.style.display = palabras.every(function (p) { return t.indexOf(p) !== -1; }) ? '' : 'none';
      });
    });
    caja.addEventListener('change', contar);
    contar();
  })();
  </script>
  <div class="form-group">
    <label class="form-label">Descripción</label>
    <textarea name="descripcion" class="form-control" rows="6" placeholder="Calentamiento, series, vuelta a la calma…"><?= e($entreno['descripcion'] ?? '') ?></textarea>
  </div>
  <div class="form-group">
    <label class="form-label">Añadir fotos o PDF</label>
    <input type="file" name="archivos[]" id="entreno-archivos" class="form-control" multiple
           accept="image/jpeg,image/png,image/webp,application/pdf">
    <p class="text-muted text-sm" style="margin-top:6px;">
      JPG, PNG, WEBP o PDF · máx. <?= ENTRENO_MAX_ARCHIVOS ?> archivos por entreno · las fotos se reducen automáticamente antes de subir.
    </p>
    <p id="entreno-archivos-estado" class="text-sm" style="display:none;"></p>
  </div>
<?php
    };

    if ($accion === 'nuevo') {
?>
<h1>Nuevo entreno</h1>
<?php render_flash(); ?>
<form method="POST" action="/admin/entrenos" enctype="multipart/form-data" class="card entreno-form" style="padding:24px;max-width:720px;">
  <input type="hidden" name="accion" value="crear">
  <?php $form(null, $filtroGrupo ? [$filtroGrupo] : [], isset($_GET['nadador']) ? [(int)$_GET['nadador']] : []); ?>
  <div style="display:flex;gap:12px;">
    <button type="submit" class="btn btn-primary">Guardar</button>
    <a href="/admin/entrenos" class="btn btn-gray">Cancelar</a>
  </div>
</form>
<?php render_script_reducir_fotos(); ?>
<?php
        return;
    }

    if ($verId > 0) {
        $entreno = obtener_entreno($pdo, $verId);
        if (!$entreno || (entreno_es_borrador($pdo, $verId) && (int)$entreno['creado_por'] !== $uid)) {
            echo '<div class="card" style="padding:24px;">Entreno no encontrado. <a href="/admin/entrenos">Volver</a></div>';
            return;
        }
        $archivos = archivos_de_entrenos($pdo, [$verId])[$verId] ?? [];
?>
<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;gap:12px;flex-wrap:wrap;">
  <div>
    <h1 style="margin:0;"><?= e($entreno['titulo']) ?></h1>
    <?php if (entreno_es_borrador($pdo, $verId)): ?>
      <span class="badge badge-gray" style="margin-top:4px;">Borrador · solo tú</span>
    <?php else: ?>
      <span class="badge badge-blue" style="margin-top:4px;">Compartido</span>
    <?php endif; ?>
  </div>
  <a href="/admin/entrenos?mes=<?= e(substr($entreno['fecha'], 0, 7)) ?>" class="btn btn-gray btn-sm">← Volver</a>
</div>
<?php render_flash(); ?>

<?php if ($archivos): ?>
<div class="card mb-6" style="padding:24px;">
  <h3>Archivos (<?= count($archivos) ?>)</h3>
  <?php render_archivos_entreno($archivos, true, $verId); ?>
</div>
<?php endif; ?>

<form method="POST" action="/admin/entrenos" enctype="multipart/form-data" class="card mb-6 entreno-form" style="padding:24px;">
  <input type="hidden" name="accion" value="editar">
  <input type="hidden" name="id" value="<?= (int)$entreno['id'] ?>">
  <?php $form($entreno, grupos_de_entreno($pdo, $verId), nadadores_de_entreno($pdo, $verId)); ?>
  <button type="submit" class="btn btn-primary btn-sm">Guardar cambios</button>
</form>

<div style="text-align:right;">
  <button type="button" class="btn btn-sm" onclick="document.getElementById('modal-eliminar-entreno').style.display='flex'" style="background:#dc2626;color:white;">
    <i class="bi bi-trash"></i> Eliminar entreno
  </button>
</div>

<div id="modal-eliminar-entreno" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:9999;align-items:center;justify-content:center;">
  <div style="background:white;padding:24px;border-radius:8px;max-width:420px;width:90%;">
    <h3 style="margin:0 0 12px;">¿Eliminar entreno?</h3>
    <p>Se borrarán también sus fotos y PDF. Esta acción no se puede deshacer.</p>
    <form method="POST" action="/admin/entrenos">
      <?= csrf_field() ?>
      <input type="hidden" name="accion" value="eliminar">
      <input type="hidden" name="id" value="<?= (int)$entreno['id'] ?>">
      <div style="display:flex;gap:8px;justify-content:flex-end;margin-top:16px;">
        <button type="button" class="btn btn-gray" onclick="document.getElementById('modal-eliminar-entreno').style.display='none'">Cancelar</button>
        <button type="submit" class="btn" style="background:#dc2626;color:white;">Eliminar</button>
      </div>
    </form>
  </div>
</div>

<div id="modal-eliminar-archivo" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:9999;align-items:center;justify-content:center;">
  <div style="background:white;padding:24px;border-radius:8px;max-width:420px;width:90%;">
    <h3 style="margin:0 0 12px;">¿Eliminar archivo?</h3>
    <p id="modal-eliminar-archivo-nombre" style="word-break:break-all;"></p>
    <form method="POST" action="/admin/entrenos">
      <?= csrf_field() ?>
      <input type="hidden" name="accion" value="eliminar_archivo">
      <input type="hidden" name="id" value="<?= (int)$entreno['id'] ?>">
      <input type="hidden" name="archivo_id" id="modal-eliminar-archivo-id">
      <div style="display:flex;gap:8px;justify-content:flex-end;margin-top:16px;">
        <button type="button" class="btn btn-gray" onclick="document.getElementById('modal-eliminar-archivo').style.display='none'">Cancelar</button>
        <button type="submit" class="btn" style="background:#dc2626;color:white;">Eliminar</button>
      </div>
    </form>
  </div>
</div>
<script>
function confirmarBorrarArchivo(id, nombre) {
  document.getElementById('modal-eliminar-archivo-id').value = id;
  document.getElementById('modal-eliminar-archivo-nombre').textContent = nombre;
  document.getElementById('modal-eliminar-archivo').style.display = 'flex';
}
</script>
<?php render_visor_fotos_entreno(); ?>
<?php render_script_reducir_fotos(); ?>
<?php
        return;
    }

    $esLista = $vista === 'lista';
    $entrenos = $esLista ? listar_entrenos($pdo, $filtroGrupo, $uid) : [];
?>

<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;gap:12px;flex-wrap:wrap;">
  <h1 style="margin:0;">Entrenos</h1>
  <a href="/admin/entrenos?accion=nuevo<?= $filtroGrupo ? '&grupo=' . $filtroGrupo : '' ?>" class="btn btn-primary"><i class="bi bi-plus-lg"></i> Nuevo entreno</a>
</div>
<?php render_flash(); ?>
<div style="display:flex;gap:8px;margin-bottom:16px;">
  <a href="/admin/entrenos" class="btn btn-sm <?= $vista === 'calendario' ? 'btn-primary' : 'btn-gray' ?>">Calendario</a>
  <a href="/admin/entrenos?vista=lista" class="btn btn-sm <?= $vista === 'lista' ? 'btn-primary' : 'btn-gray' ?>">Lista</a>
</div>

<?php if ($esLista): ?>
<?php if ($grupos): ?>
<form method="GET" class="mb-4">
  <input type="hidden" name="vista" value="lista">
  <select name="grupo" class="form-control" style="width:auto;" onchange="this.form.submit()">
    <option value="0">Todos los grupos</option>
    <?php foreach ($grupos as $g): ?>
      <option value="<?= (int)$g['id'] ?>" <?= $filtroGrupo === (int)$g['id'] ? 'selected' : '' ?>><?= e($g['nombre']) ?></option>
    <?php endforeach; ?>
  </select>
</form>
<?php endif; ?>

<?php if (!$entrenos): ?>
  <div class="card text-center" style="padding:32px;">
    <p class="text-muted">No hay entrenos publicados todavía.</p>
  </div>
<?php else: ?>
  <div class="card">
    <div class="table-wrapper">
      <table>
        <thead><tr><th>Fecha</th><th>Título</th><th>Destinatarios</th><th>Archivos</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($entrenos as $en): ?>
            <tr>
              <td><?= date('d/m/Y', strtotime($en['fecha'])) ?></td>
              <td style="font-weight:600;"><?= e($en['titulo']) ?></td>
              <td class="text-muted">
                <?php if ((int)$en['es_borrador']): ?>
                  <span class="badge badge-gray">Borrador</span>
                <?php else: ?>
                  <?= e(implode(' · ', array_filter([$en['grupos'], $en['nadadores']])) ?: '— sin destinatarios —') ?>
                <?php endif; ?>
              </td>
              <td><?= (int)$en['num_archivos'] ?: '—' ?></td>
              <td><a href="/admin/entrenos?ver=<?= (int)$en['id'] ?>" class="btn btn-gray btn-sm">Ver →</a></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php endif; ?>
<?php else: ?>
<?php
    $mesInput = is_string($_GET['mes'] ?? null) ? $_GET['mes'] : '';
    $mes = date('Y-m');
    if (preg_match('/^(\d{4})-(\d{2})$/', $mesInput, $mm) && (int)$mm[2] >= 1 && (int)$mm[2] <= 12) {
        $mes = $mesInput;
    }
    $inicioMes = new DateTimeImmutable($mes . '-01');
    $finMes = $inicioMes->modify('last day of this month');
    $inicioCal = $inicioMes->modify('-' . ((int)$inicioMes->format('N') - 1) . ' days');
    $finCal = $finMes->modify('+' . (7 - (int)$finMes->format('N')) . ' days');
    $desde = $inicioCal->format('Y-m-d');
    $hasta = $finCal->format('Y-m-d');
    $entrenosCal = listar_entrenos_calendario($pdo, $uid, $desde, $hasta);
    $objetivos = objetivos_entreno_rango($pdo, $uid, $desde, $hasta);

    $meses = ['', 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
    $tituloMes = $meses[(int)$inicioMes->format('n')] . ' ' . $inicioMes->format('Y');
    $mesPrev = $inicioMes->modify('-1 month')->format('Y-m');
    $mesNext = $inicioMes->modify('+1 month')->format('Y-m');
    $diasSemana = ['', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado', 'domingo'];
    $diasSemanaCorto = ['', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];
    $hoyYmd = date('Y-m-d');
?>
<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;gap:8px;flex-wrap:wrap;">
  <div style="display:flex;align-items:center;gap:8px;">
    <a href="/admin/entrenos?mes=<?= e($mesPrev) ?>" class="btn btn-gray btn-sm" aria-label="Mes anterior">‹</a>
    <h2 style="margin:0;font-size:18px;"><?= e($tituloMes) ?></h2>
    <a href="/admin/entrenos?mes=<?= e($mesNext) ?>" class="btn btn-gray btn-sm" aria-label="Mes siguiente">›</a>
  </div>
  <a href="/admin/entrenos" class="btn btn-gray btn-sm">Hoy</a>
</div>

<div class="ce-cal">
  <div class="cal-dow ce-cab">Semana</div>
  <?php for ($i = 1; $i <= 7; $i++): ?>
    <div class="cal-dow ce-cab"><?= e($diasSemanaCorto[$i]) ?></div>
  <?php endfor; ?>
  <?php for ($semana = $inicioCal; $semana->format('Y-m-d') <= $hasta; $semana = $semana->modify('+7 days')): ?>
    <?php
      $semanaYmd = $semana->format('Y-m-d');
      $objSemana = $objetivos['semana'][$semanaYmd] ?? '';
    ?>
    <div class="ce-semana" role="button" tabindex="0"
         data-tipo="semana" data-fecha="<?= e($semanaYmd) ?>"
         data-texto="<?= e($objSemana) ?>"
         data-titulo="Objetivo de la semana del <?= e($semana->format('d/m')) ?>">
      <div style="font-weight:600;color:var(--gray);">Semana</div>
      <?php if ($objSemana !== ''): ?>
        <div class="ce-cal-obj"><?= nl2br(e($objSemana)) ?></div>
      <?php else: ?>
        <span class="text-muted">+ Objetivo semanal</span>
      <?php endif; ?>
    </div>
    <?php for ($d = 0; $d < 7; $d++): ?>
      <?php
        $dia = $semana->modify("+$d days");
        $ymd = $dia->format('Y-m-d');
        $enMes = $dia->format('Y-m') === $mes;
        $objDia = $objetivos['dia'][$ymd] ?? '';
        $entDia = $entrenosCal[$ymd] ?? [];
        $claseDia = 'ce-dia' . ($enMes ? '' : ' ce-fuera') . ($ymd === $hoyYmd ? ' ce-hoy' : '');
        $tituloDia = 'Objetivo del ' . $diasSemana[(int)$dia->format('N')] . ' ' . $dia->format('d/m');
      ?>
      <div class="<?= $claseDia ?>" role="button" tabindex="0"
           data-tipo="dia" data-fecha="<?= e($ymd) ?>"
           data-texto="<?= e($objDia) ?>"
           data-titulo="<?= e($tituloDia) ?>">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:4px;">
          <span style="font-weight:700;"><?= $dia->format('j') ?></span>
          <span class="ce-dow-movil" style="color:var(--gray);"><?= e($diasSemanaCorto[(int)$dia->format('N')]) ?></span>
        </div>
        <?php if ($objDia !== ''): ?>
          <div class="ce-cal-obj"><i class="bi bi-bullseye"></i> <?= nl2br(e($objDia)) ?></div>
        <?php endif; ?>
        <?php foreach ($entDia as $en): ?>
          <a href="/admin/entrenos?ver=<?= (int)$en['id'] ?>" class="ce-entreno<?= $en['es_borrador'] ? ' ce-borrador' : '' ?>">
            <i class="bi <?= $en['es_borrador'] ? 'bi-pencil-square' : 'bi-send-check' ?>"></i> <?= e($en['titulo']) ?>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endfor; ?>
  <?php endfor; ?>
</div>

<p class="text-muted text-sm" style="margin-top:12px;">
  <span class="badge badge-blue">Compartido</span> lo ven los grupos y nadadores elegidos ·
  <span class="badge badge-gray">Borrador</span> solo lo ves tú.
  Los objetivos son privados: solo los ves tú.
</p>

<div id="modal-objetivo" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:9999;align-items:center;justify-content:center;">
  <div style="background:white;padding:24px;border-radius:8px;max-width:520px;width:90%;">
    <h3 id="objetivo-titulo" style="margin:0 0 12px;"></h3>
    <form method="POST" action="/admin/entrenos">
      <?= csrf_field() ?>
      <input type="hidden" name="accion" value="guardar_objetivo">
      <input type="hidden" name="tipo" id="objetivo-tipo">
      <input type="hidden" name="fecha" id="objetivo-fecha">
      <input type="hidden" name="mes" value="<?= e($mes) ?>">
      <textarea name="texto" id="objetivo-texto" class="form-control" rows="5" maxlength="2000"></textarea>
      <p class="text-muted text-sm" style="margin-top:6px;">Déjalo vacío para borrarlo. Solo lo ves tú.</p>
      <div style="display:flex;gap:8px;justify-content:space-between;align-items:center;margin-top:16px;flex-wrap:wrap;">
        <a id="objetivo-nuevo" href="/admin/entrenos?accion=nuevo" class="btn btn-gray btn-sm" style="display:none;"><i class="bi bi-plus-lg"></i> Nuevo entreno este día</a>
        <div style="display:flex;gap:8px;margin-left:auto;">
          <button type="button" class="btn btn-gray" onclick="document.getElementById('modal-objetivo').style.display='none'">Cancelar</button>
          <button type="submit" class="btn btn-primary">Guardar</button>
        </div>
      </div>
    </form>
  </div>
</div>

<script>
(function () {
  var cal = document.querySelector('.ce-cal');
  var modal = document.getElementById('modal-objetivo');
  if (!cal || !modal) return;
  var titulo = document.getElementById('objetivo-titulo');
  var textarea = document.getElementById('objetivo-texto');
  var nuevo = document.getElementById('objetivo-nuevo');
  function abrir(celda) {
    var tipo = celda.dataset.tipo;
    document.getElementById('objetivo-tipo').value = tipo;
    document.getElementById('objetivo-fecha').value = celda.dataset.fecha || '';
    titulo.textContent = celda.dataset.titulo || '';
    textarea.value = celda.dataset.texto || '';
    if (tipo === 'dia') {
      nuevo.href = '/admin/entrenos?accion=nuevo&fecha=' + encodeURIComponent(celda.dataset.fecha || '');
      nuevo.style.display = '';
    } else {
      nuevo.style.display = 'none';
    }
    modal.style.display = 'flex';
    textarea.focus();
  }
  cal.addEventListener('click', function (ev) {
    if (ev.target.closest('a')) return;
    var celda = ev.target.closest('.ce-semana, .ce-dia');
    if (celda) abrir(celda);
  });
  cal.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Enter') return;
    if (ev.target.closest('a')) return;
    var celda = ev.target.closest('.ce-semana, .ce-dia');
    if (celda && celda === ev.target) {
      ev.preventDefault();
      abrir(celda);
    }
  });
  modal.addEventListener('click', function (ev) { if (ev.target === modal) modal.style.display = 'none'; });
  document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') modal.style.display = 'none'; });
})();
</script>
<?php endif; ?>
<?php
});
render_footer();

// Reduce las fotos en el navegador (máx. 1920 px, JPEG) antes de enviarlas: las del móvil pesan mucho.
function render_script_reducir_fotos(): void
{
?>
<script>
(function () {
  var input = document.getElementById('entreno-archivos');
  if (!input || typeof DataTransfer === 'undefined') return;
  var form = input.form;
  var estado = document.getElementById('entreno-archivos-estado');
  var procesando = null;
  var MAX = 1920;

  function reducir(file) {
    if (!/^image\/(jpeg|png|webp)$/.test(file.type) || file.size < 400 * 1024) return Promise.resolve(file);
    return new Promise(function (resolve) {
      var img = new Image();
      var url = URL.createObjectURL(file);
      img.onload = function () {
        URL.revokeObjectURL(url);
        var esc = Math.min(1, MAX / Math.max(img.width, img.height));
        var c = document.createElement('canvas');
        c.width = Math.round(img.width * esc);
        c.height = Math.round(img.height * esc);
        c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
        c.toBlob(function (blob) {
          if (!blob || blob.size >= file.size) return resolve(file);
          resolve(new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }));
        }, 'image/jpeg', 0.85);
      };
      img.onerror = function () { URL.revokeObjectURL(url); resolve(file); };
      img.src = url;
    });
  }

  input.addEventListener('change', function () {
    var files = Array.prototype.slice.call(input.files);
    if (!files.length) { estado.style.display = 'none'; return; }
    estado.style.display = '';
    estado.textContent = 'Preparando ' + files.length + ' archivo(s)…';
    procesando = Promise.all(files.map(reducir)).then(function (res) {
      var dt = new DataTransfer();
      var total = 0;
      res.forEach(function (f) { dt.items.add(f); total += f.size; });
      input.files = dt.files;
      estado.textContent = res.length + ' archivo(s) listos · ' + (total / 1048576).toFixed(1) + ' MB';
      procesando = null;
    });
  });

  form.addEventListener('submit', function (e) {
    if (!procesando) return;
    e.preventDefault();
    procesando.then(function () { form.submit(); });
  });
})();
</script>
<?php
}
