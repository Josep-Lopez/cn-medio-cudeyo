<?php
// Helpers de dominio para entrenos (entrenamientos publicados por el entrenador para grupos o nadadores concretos).
// Requiere $pdo (config/db.php).

const ENTRENO_UPLOAD_DIR = __DIR__ . '/../public/uploads/entrenos/';
const ENTRENO_MAX_TAMANO = 10 * 1024 * 1024;
const ENTRENO_MAX_ARCHIVOS = 10;
const ENTRENO_MIMES_PERMITIDOS = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

function es_staff_entrenos(): bool
{
    return is_admin() || user_tiene_cargo('director_tecnico') || user_tiene_cargo('entrenador');
}

function listar_entrenos(PDO $pdo, int $grupo_id = 0, int $user_id = 0): array
{
    $sql = '
        SELECT e.*,
               GROUP_CONCAT(DISTINCT g.nombre ORDER BY g.nombre SEPARATOR \', \') AS grupos,
               (SELECT GROUP_CONCAT(u.nombre ORDER BY u.nombre SEPARATOR \', \')
                FROM entreno_nadadores en JOIN users u ON u.id = en.user_id
                WHERE en.entreno_id = e.id) AS nadadores,
               (SELECT COUNT(*) FROM entreno_archivos a WHERE a.entreno_id = e.id) AS num_archivos,
               (NOT EXISTS (SELECT 1 FROM entreno_grupos x WHERE x.entreno_id = e.id)
                AND NOT EXISTS (SELECT 1 FROM entreno_nadadores y WHERE y.entreno_id = e.id)) AS es_borrador
        FROM entrenos e
        LEFT JOIN entreno_grupos eg ON eg.entreno_id = e.id
        LEFT JOIN grupos_entrenamiento g ON g.id = eg.grupo_id';
    $params = [];
    $where = [];
    if ($grupo_id > 0) {
        $where[] = 'e.id IN (SELECT entreno_id FROM entreno_grupos WHERE grupo_id = ?)';
        $params[] = $grupo_id;
    }
    // Los borradores de otros entrenadores no se ven.
    $where[] = '(e.creado_por = ? OR EXISTS (SELECT 1 FROM entreno_grupos x2 WHERE x2.entreno_id = e.id) OR EXISTS (SELECT 1 FROM entreno_nadadores y2 WHERE y2.entreno_id = e.id))';
    $params[] = $user_id;
    $sql .= ' WHERE ' . implode(' AND ', $where);
    $sql .= ' GROUP BY e.id ORDER BY e.fecha DESC, e.id DESC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function obtener_entreno(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM entrenos WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function grupos_de_entreno(PDO $pdo, int $entreno_id): array
{
    $stmt = $pdo->prepare('SELECT grupo_id FROM entreno_grupos WHERE entreno_id = ?');
    $stmt->execute([$entreno_id]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function nadadores_de_entreno(PDO $pdo, int $entreno_id): array
{
    $stmt = $pdo->prepare('SELECT user_id FROM entreno_nadadores WHERE entreno_id = ?');
    $stmt->execute([$entreno_id]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

// Nadadores a los que se puede enviar un entreno (más los ya elegidos, aunque hayan dejado de estar activos).
function listar_nadadores_para_entreno(PDO $pdo, array $ya_elegidos = []): array
{
    $ids = $ya_elegidos ?: [0];
    $stmt = $pdo->prepare("
        SELECT id, nombre, liga FROM users
        WHERE (rol = 'socio' AND estado = 'activo' AND nadador_activo = 1)
           OR id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")
        ORDER BY nombre
    ");
    $stmt->execute(array_values($ids));
    return $stmt->fetchAll();
}

function archivos_de_entrenos(PDO $pdo, array $entreno_ids): array
{
    if (!$entreno_ids) return [];
    $in = implode(',', array_fill(0, count($entreno_ids), '?'));
    $stmt = $pdo->prepare("SELECT * FROM entreno_archivos WHERE entreno_id IN ($in) ORDER BY id");
    $stmt->execute(array_values($entreno_ids));
    $por_entreno = [];
    foreach ($stmt->fetchAll() as $a) {
        $por_entreno[(int)$a['entreno_id']][] = $a;
    }
    return $por_entreno;
}

function validar_datos_entreno(string $titulo, string $fecha): array
{
    $titulo = trim($titulo);
    if ($titulo === '' || mb_strlen($titulo) > 150) {
        throw new InvalidArgumentException('Título obligatorio (máx. 150 caracteres)');
    }
    $d = DateTime::createFromFormat('Y-m-d', $fecha);
    if (!$d || $d->format('Y-m-d') !== $fecha) {
        throw new InvalidArgumentException('Fecha no válida');
    }
    return [$titulo, $fecha];
}

// Sustituye los destinatarios (grupos y/o nadadores). Llamar dentro de una transacción.
// Devuelve el número de destinatarios; si es 0 el entreno queda como borrador (compartido_at NULL).
function guardar_destinatarios_entreno(PDO $pdo, int $entreno_id, array $grupo_ids, array $nadador_ids): int
{
    $limpiar = fn(array $ids) => array_unique(array_filter(array_map('intval', $ids)));
    $permitidos = array_map('intval', array_column(listar_nadadores_para_entreno($pdo, nadadores_de_entreno($pdo, $entreno_id)), 'id'));
    $n = 0;
    $pdo->prepare('DELETE FROM entreno_grupos WHERE entreno_id = ?')->execute([$entreno_id]);
    $stmt = $pdo->prepare('INSERT IGNORE INTO entreno_grupos (entreno_id, grupo_id)
                           SELECT ?, id FROM grupos_entrenamiento WHERE id = ?');
    foreach ($limpiar($grupo_ids) as $gid) {
        $stmt->execute([$entreno_id, $gid]);
        $n += $stmt->rowCount();
    }
    $pdo->prepare('DELETE FROM entreno_nadadores WHERE entreno_id = ?')->execute([$entreno_id]);
    $stmt = $pdo->prepare('INSERT INTO entreno_nadadores (entreno_id, user_id) VALUES (?, ?)');
    foreach (array_intersect($limpiar($nadador_ids), $permitidos) as $uid) {
        $stmt->execute([$entreno_id, $uid]);
        $n++;
    }
    if ($n > 0) {
        $pdo->prepare('UPDATE entrenos SET compartido_at = COALESCE(compartido_at, NOW()) WHERE id = ?')->execute([$entreno_id]);
    } else {
        $pdo->prepare('UPDATE entrenos SET compartido_at = NULL WHERE id = ?')->execute([$entreno_id]);
    }
    return $n;
}

function entreno_es_borrador(PDO $pdo, int $entreno_id): bool
{
    $stmt = $pdo->prepare('
        SELECT NOT EXISTS (SELECT 1 FROM entreno_grupos WHERE entreno_id = ?)
           AND NOT EXISTS (SELECT 1 FROM entreno_nadadores WHERE entreno_id = ?)
    ');
    $stmt->execute([$entreno_id, $entreno_id]);
    return (bool)$stmt->fetchColumn();
}

function crear_entreno(PDO $pdo, string $titulo, string $fecha, ?string $descripcion, array $grupo_ids, array $nadador_ids, int $creado_por): int
{
    [$titulo, $fecha] = validar_datos_entreno($titulo, $fecha);
    $desc = $descripcion !== null && trim($descripcion) !== '' ? trim($descripcion) : null;
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO entrenos (titulo, fecha, descripcion, creado_por) VALUES (?, ?, ?, ?)')
            ->execute([$titulo, $fecha, $desc, $creado_por]);
        $id = (int)$pdo->lastInsertId();
        guardar_destinatarios_entreno($pdo, $id, $grupo_ids, $nadador_ids);
        $pdo->commit();
        return $id;
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

function actualizar_entreno(PDO $pdo, int $id, string $titulo, string $fecha, ?string $descripcion, array $grupo_ids, array $nadador_ids): void
{
    [$titulo, $fecha] = validar_datos_entreno($titulo, $fecha);
    $desc = $descripcion !== null && trim($descripcion) !== '' ? trim($descripcion) : null;
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE entrenos SET titulo = ?, fecha = ?, descripcion = ? WHERE id = ?')
            ->execute([$titulo, $fecha, $desc, $id]);
        guardar_destinatarios_entreno($pdo, $id, $grupo_ids, $nadador_ids);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

function eliminar_entreno(PDO $pdo, int $id): void
{
    $stmt = $pdo->prepare('SELECT archivo FROM entreno_archivos WHERE entreno_id = ?');
    $stmt->execute([$id]);
    $archivos = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $pdo->prepare('DELETE FROM entrenos WHERE id = ?')->execute([$id]);
    foreach ($archivos as $a) {
        $path = ENTRENO_UPLOAD_DIR . $a;
        if (is_file($path)) @unlink($path);
    }
}

// Convierte $_FILES['campo'] (multiple) en lista de ficheros; ignora los huecos vacíos.
function normalizar_ficheros(array $files): array
{
    $lista = [];
    if (!is_array($files['name'] ?? null)) {
        $files = array_map(fn($v) => [$v], $files);
    }
    foreach ($files['name'] as $i => $name) {
        if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
        $lista[] = [
            'name' => $name,
            'tmp_name' => $files['tmp_name'][$i],
            'error' => $files['error'][$i],
            'size' => $files['size'][$i],
        ];
    }
    return $lista;
}

function subir_archivo_entreno(PDO $pdo, int $entreno_id, array $file): int
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Error al subir «' . ($file['name'] ?? '?') . '» (código ' . ($file['error'] ?? '?') . ')');
    }
    if ($file['size'] > ENTRENO_MAX_TAMANO) {
        throw new RuntimeException('«' . $file['name'] . '» es demasiado grande (máx. 10 MB)');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    if (!in_array($mime, ENTRENO_MIMES_PERMITIDOS, true)) {
        throw new RuntimeException('Tipo de fichero no permitido: ' . $file['name']);
    }
    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM entreno_archivos WHERE entreno_id = ?');
    $countStmt->execute([$entreno_id]);
    if ((int)$countStmt->fetchColumn() >= ENTRENO_MAX_ARCHIVOS) {
        throw new RuntimeException('Máximo ' . ENTRENO_MAX_ARCHIVOS . ' archivos por entreno');
    }

    $ext = match ($mime) {
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    };
    $nombre = 'ent_' . $entreno_id . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
    $destino = ENTRENO_UPLOAD_DIR . $nombre;

    if (!is_dir(ENTRENO_UPLOAD_DIR)) {
        mkdir(ENTRENO_UPLOAD_DIR, 0775, true);
    }
    if (!move_uploaded_file($file['tmp_name'], $destino)) {
        throw new RuntimeException('No se pudo guardar el fichero');
    }

    try {
        $pdo->prepare('
            INSERT INTO entreno_archivos (entreno_id, archivo, nombre_original, mime, tamano)
            VALUES (?, ?, ?, ?, ?)
        ')->execute([$entreno_id, $nombre, mb_substr($file['name'], 0, 255), $mime, (int)$file['size']]);
        return (int)$pdo->lastInsertId();
    } catch (Throwable $ex) {
        if (is_file($destino)) @unlink($destino);
        throw $ex;
    }
}

// Sube todos los ficheros; devuelve los mensajes de error de los que fallen (los demás se guardan).
function subir_archivos_entreno(PDO $pdo, int $entreno_id, array $files): array
{
    $errores = [];
    foreach (normalizar_ficheros($files) as $f) {
        try {
            subir_archivo_entreno($pdo, $entreno_id, $f);
        } catch (Throwable $ex) {
            $errores[] = $ex->getMessage();
        }
    }
    return $errores;
}

function obtener_archivo_entreno(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM entreno_archivos WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function eliminar_archivo_entreno(PDO $pdo, int $id): void
{
    $a = obtener_archivo_entreno($pdo, $id);
    if (!$a) return;
    $pdo->prepare('DELETE FROM entreno_archivos WHERE id = ?')->execute([$id]);
    $path = ENTRENO_UPLOAD_DIR . $a['archivo'];
    if (is_file($path)) @unlink($path);
}

// Condición SQL de visibilidad: se le envió a él en concreto, o está en alguno de los grupos del entreno
// y el entreno se publicó después de que entrara en ese grupo. Alias de entrenos: e. Un parámetro: user_id.
const ENTRENO_VISIBLE_SQL = 'EXISTS (
    SELECT 1 FROM users vu
    WHERE vu.id = ? AND (
        EXISTS (SELECT 1 FROM entreno_nadadores en WHERE en.entreno_id = e.id AND en.user_id = vu.id)
        OR EXISTS (
            SELECT 1 FROM entreno_grupos eg
            JOIN grupo_nadadores gn ON gn.grupo_id = eg.grupo_id
            WHERE eg.entreno_id = e.id AND gn.user_id = vu.id AND e.compartido_at >= gn.added_at
        )
    )
)';

// Entrenos entre dos fechas para el calendario: todos los compartidos + los borradores propios (como la lista).
function listar_entrenos_calendario(PDO $pdo, int $user_id, string $desde, string $hasta): array
{
    $stmt = $pdo->prepare('
        SELECT e.id, e.fecha, e.titulo,
               (NOT EXISTS (SELECT 1 FROM entreno_grupos x WHERE x.entreno_id = e.id)
                AND NOT EXISTS (SELECT 1 FROM entreno_nadadores y WHERE y.entreno_id = e.id)) AS es_borrador
        FROM entrenos e
        WHERE e.fecha BETWEEN ? AND ?
          AND (e.creado_por = ?
               OR EXISTS (SELECT 1 FROM entreno_grupos x2 WHERE x2.entreno_id = e.id)
               OR EXISTS (SELECT 1 FROM entreno_nadadores y2 WHERE y2.entreno_id = e.id))
        ORDER BY e.fecha, e.id
    ');
    $stmt->execute([$desde, $hasta, $user_id]);
    $por_fecha = [];
    foreach ($stmt->fetchAll() as $row) {
        $por_fecha[$row['fecha']][] = [
            'id' => (int)$row['id'],
            'titulo' => $row['titulo'],
            'es_borrador' => (int)$row['es_borrador'],
        ];
    }
    return $por_fecha;
}

// Objetivos privados del entrenador: ['dia' => ['Y-m-d' => texto], 'semana' => ['Y-m-d(lunes)' => texto]]
function objetivos_entreno_rango(PDO $pdo, int $user_id, string $desde, string $hasta): array
{
    $stmt = $pdo->prepare('
        SELECT tipo, fecha, texto
        FROM entreno_objetivos
        WHERE user_id = ? AND fecha BETWEEN ? AND ?
    ');
    $stmt->execute([$user_id, $desde, $hasta]);
    $res = ['dia' => [], 'semana' => []];
    foreach ($stmt->fetchAll() as $row) {
        if ($row['tipo'] === 'dia' || $row['tipo'] === 'semana') {
            $res[$row['tipo']][$row['fecha']] = $row['texto'];
        }
    }
    return $res;
}

function lunes_de(string $fecha): string
{
    $d = new DateTimeImmutable($fecha);
    $dow = (int)$d->format('N');
    return $d->modify('-' . ($dow - 1) . ' days')->format('Y-m-d');
}

// Guarda (o borra si el texto queda vacío) un objetivo. Para 'semana' normaliza la fecha al lunes.
function guardar_objetivo_entreno(PDO $pdo, int $user_id, string $tipo, string $fecha, string $texto): void
{
    if (!in_array($tipo, ['dia', 'semana'], true)) {
        throw new InvalidArgumentException('Tipo de objetivo no válido');
    }
    $d = DateTime::createFromFormat('Y-m-d', $fecha);
    if (!$d || $d->format('Y-m-d') !== $fecha) {
        throw new InvalidArgumentException('Fecha no válida');
    }
    if ($tipo === 'semana') {
        $fecha = lunes_de($fecha);
    }
    $texto = trim($texto);
    if (mb_strlen($texto) > 2000) {
        throw new InvalidArgumentException('El texto no puede superar los 2000 caracteres');
    }
    if ($texto === '') {
        $pdo->prepare('DELETE FROM entreno_objetivos WHERE user_id = ? AND tipo = ? AND fecha = ?')
            ->execute([$user_id, $tipo, $fecha]);
        return;
    }
    $pdo->prepare('
        INSERT INTO entreno_objetivos (user_id, tipo, fecha, texto)
        VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE texto = VALUES(texto)
    ')->execute([$user_id, $tipo, $fecha, $texto]);
}

function listar_entrenos_nadador(PDO $pdo, int $user_id, int $limite = 0): array
{
    $sql = '
        SELECT e.*,
               (SELECT GROUP_CONCAT(g.nombre ORDER BY g.nombre SEPARATOR \', \')
                FROM entreno_grupos eg2
                JOIN grupo_nadadores gn2 ON gn2.grupo_id = eg2.grupo_id AND gn2.user_id = ?
                JOIN grupos_entrenamiento g ON g.id = eg2.grupo_id
                WHERE eg2.entreno_id = e.id) AS grupos,
               EXISTS (SELECT 1 FROM entreno_nadadores en3 WHERE en3.entreno_id = e.id AND en3.user_id = ?) AS individual,
               (ev.user_id IS NULL) AS nuevo
        FROM entrenos e
        LEFT JOIN entreno_vistos ev ON ev.entreno_id = e.id AND ev.user_id = ?
        WHERE ' . ENTRENO_VISIBLE_SQL . '
        ORDER BY e.fecha DESC, e.id DESC';
    if ($limite > 0) $sql .= ' LIMIT ' . $limite;
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$user_id, $user_id, $user_id, $user_id]);
    return $stmt->fetchAll();
}

function puede_ver_entreno(PDO $pdo, int $entreno_id, int $user_id): bool
{
    $stmt = $pdo->prepare('SELECT 1 FROM entrenos e WHERE e.id = ? AND ' . ENTRENO_VISIBLE_SQL);
    $stmt->execute([$entreno_id, $user_id]);
    return (bool)$stmt->fetchColumn();
}

function contar_entrenos_nuevos(PDO $pdo, int $user_id): int
{
    $stmt = $pdo->prepare('
        SELECT COUNT(*) FROM entrenos e
        WHERE ' . ENTRENO_VISIBLE_SQL . '
          AND NOT EXISTS (SELECT 1 FROM entreno_vistos ev WHERE ev.entreno_id = e.id AND ev.user_id = ?)
    ');
    $stmt->execute([$user_id, $user_id]);
    return (int)$stmt->fetchColumn();
}

function marcar_entrenos_vistos(PDO $pdo, int $user_id): void
{
    $pdo->prepare('
        INSERT IGNORE INTO entreno_vistos (entreno_id, user_id)
        SELECT e.id, ? FROM entrenos e WHERE ' . ENTRENO_VISIBLE_SQL
    )->execute([$user_id, $user_id]);
}

function render_archivos_entreno(array $archivos, bool $con_borrar = false, int $entreno_id = 0): void
{
    if (!$archivos) return;
    $fotos = array_filter($archivos, fn($a) => str_starts_with($a['mime'], 'image/'));
    $docs  = array_filter($archivos, fn($a) => !str_starts_with($a['mime'], 'image/'));
?>
  <?php if ($fotos): ?>
    <div class="entreno-fotos">
      <?php foreach ($fotos as $a): $url = '/entreno_archivo?id=' . (int)$a['id']; ?>
        <div class="entreno-foto">
          <a href="<?= $url ?>" onclick="return abrirFotoEntreno(this.href)">
            <img src="<?= $url ?>" alt="<?= e($a['nombre_original']) ?>" loading="lazy">
          </a>
          <?php if ($con_borrar): ?>
            <button type="button" class="entreno-foto-borrar" title="Eliminar foto"
                    onclick="confirmarBorrarArchivo(<?= (int)$a['id'] ?>, '<?= e(addslashes($a['nombre_original'])) ?>')"><i class="bi bi-x-lg"></i></button>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
  <?php if ($docs): ?>
    <div class="d-flex gap-2 flex-wrap" style="margin-top:10px;">
      <?php foreach ($docs as $a): ?>
        <span class="d-flex gap-2 align-center">
          <a href="/entreno_archivo?id=<?= (int)$a['id'] ?>" target="_blank" class="btn btn-gray btn-sm">
            <i class="bi bi-file-earmark-pdf"></i> <?= e($a['nombre_original']) ?>
          </a>
          <?php if ($con_borrar): ?>
            <button type="button" class="btn btn-gray btn-sm" title="Eliminar PDF"
                    onclick="confirmarBorrarArchivo(<?= (int)$a['id'] ?>, '<?= e(addslashes($a['nombre_original'])) ?>')"><i class="bi bi-trash"></i></button>
          <?php endif; ?>
        </span>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
<?php
}

// Visor de fotos a pantalla completa (incluir una vez por página que use render_archivos_entreno).
function render_visor_fotos_entreno(): void
{
?>
<div id="visor-entreno" class="visor-entreno" style="display:none;" onclick="cerrarFotoEntreno()">
  <button type="button" class="visor-entreno-cerrar" aria-label="Cerrar"><i class="bi bi-x-lg"></i></button>
  <img id="visor-entreno-img" alt="">
</div>
<script>
function abrirFotoEntreno(src) {
  document.getElementById('visor-entreno-img').src = src;
  document.getElementById('visor-entreno').style.display = 'flex';
  return false;
}
function cerrarFotoEntreno() {
  document.getElementById('visor-entreno').style.display = 'none';
  document.getElementById('visor-entreno-img').src = '';
}
document.addEventListener('keydown', function (e) { if (e.key === 'Escape') cerrarFotoEntreno(); });
</script>
<?php
}
