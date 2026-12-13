<?php
// Helpers de dominio para competiciones registradas por el entrenador
// (independiente del ranking oficial en la tabla marcas).
// Requiere $pdo (config/db.php) y tiempo_a_segundos() de includes/auth.php.

require_once __DIR__ . '/minimas.php';

const CE_PRUEBAS = ['50L','100L','200L','400L','800L','1500L','50E','100E','200E','50B','100B','200B','50M','100M','200M','100X','200X','400X'];
const CE_PISCINAS = ['25m','50m'];
const CE_LIGAS = ['benjamin', 'alevin', 'infantil', 'junior', 'absoluto', 'master'];
const CE_MINIMAS_FUENTES = ['ninguna' => 'Sin mínimas', 'rfen' => 'Mínimas RFEN (configuración)', 'propias' => 'Mínimas propias de la competición'];
// Relevos: código (postas x distancia + estilo) => [distancia por posta, estilo]. Estilos: E, B, M, L por orden de posta.
const CE_RELEVOS = ['4x50L' => [50, 'L'], '4x100L' => [100, 'L'], '4x200L' => [200, 'L'], '4x50X' => [50, 'X'], '4x100X' => [100, 'X'], '8x50L' => [50, 'L']];
const CE_RELEVO_MAX_POSTAS = 8;
const CE_RELEVO_SEXOS = ['M' => 'Masculino', 'F' => 'Femenino', 'X' => 'Mixto'];

function listar_competiciones_entrenador(PDO $pdo): array
{
    $stmt = $pdo->query('
        SELECT c.*,
               (SELECT COUNT(*) FROM competicion_entrenador_tiempos t WHERE t.competicion_id = c.id) AS num_tiempos,
               (SELECT COUNT(*) FROM competicion_entrenador_convocados v WHERE v.competicion_id = c.id) AS num_convocados,
               (SELECT COUNT(*) FROM competicion_entrenador_relevos r WHERE r.competicion_id = c.id) AS num_relevos
        FROM competicion_entrenador c
        ORDER BY c.fecha DESC, c.id DESC
    ');
    return $stmt->fetchAll();
}

function obtener_competicion_entrenador(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM competicion_entrenador WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

// Valida y normaliza los datos editables de una competición.
function ce_validar_datos(array $d): array
{
    $nombre = trim($d['nombre'] ?? '');
    if ($nombre === '' || mb_strlen($nombre) > 150) {
        throw new InvalidArgumentException('Nombre de competición inválido');
    }
    $fecha = $d['fecha'] ?? '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
        throw new InvalidArgumentException('Fecha inválida');
    }
    $piscina = $d['piscina'] ?? '25m';
    if (!in_array($piscina, CE_PISCINAS, true)) {
        throw new InvalidArgumentException('Piscina no válida');
    }
    $fuente = $d['minimas_fuente'] ?? 'ninguna';
    if (!array_key_exists($fuente, CE_MINIMAS_FUENTES)) {
        throw new InvalidArgumentException('Fuente de mínimas no válida');
    }
    $fechaOpc = function ($v) {
        $v = trim((string)$v);
        if ($v === '') return null;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) throw new InvalidArgumentException('Fecha de marcas inválida');
        return $v;
    };
    $desde = $fechaOpc($d['marcas_desde'] ?? '');
    $hasta = $fechaOpc($d['marcas_hasta'] ?? '');
    if ($desde && $hasta && $desde > $hasta) {
        throw new InvalidArgumentException('La fecha "marcas desde" es posterior a "marcas hasta"');
    }
    $lugar = trim($d['lugar'] ?? '');
    $cats = $d['categorias'] ?? [];
    if (!is_array($cats)) $cats = [trim((string)$cats)];
    $catsValidas = [];
    foreach ($cats as $cat) {
        $cat = trim((string)$cat);
        if ($cat !== '' && in_array($cat, CE_LIGAS, true) && !in_array($cat, $catsValidas, true)) {
            $catsValidas[] = $cat;
        }
    }
    if (in_array('master', $catsValidas, true) && count($catsValidas) > 1) {
        throw new InvalidArgumentException('La categoría Máster no se puede combinar con otras');
    }
    $catsOrden = [];
    foreach (CE_LIGAS as $l) if (in_array($l, $catsValidas, true)) $catsOrden[] = $l;
    return [
        'nombre' => $nombre,
        'lugar' => $lugar !== '' ? $lugar : null,
        'fecha' => $fecha,
        'piscina' => $piscina,
        'marcas_desde' => $desde,
        'marcas_hasta' => $hasta,
        'minimas_fuente' => $fuente,
        'oficial' => !empty($d['oficial']) ? 1 : 0,
        'categorias' => $catsOrden ? implode(',', $catsOrden) : null,
    ];
}

// Categorías de una competición como array (orden de CE_LIGAS).
function ce_categorias(array $comp): array
{
    $raw = explode(',', (string)($comp['categorias'] ?? ''));
    $res = [];
    foreach (CE_LIGAS as $l) if (in_array($l, $raw, true)) $res[] = $l;
    return $res;
}

function ce_es_master(array $comp): bool
{
    return ce_categorias($comp) === ['master'];
}

// Año de referencia de la temporada activa: '2026-27' → 2027. Fallback: año actual + (mes >= 9 ? 1 : 0).
function ce_anio_temporada(PDO $pdo): int
{
    $stmt = $pdo->prepare("SELECT valor FROM config WHERE clave = 'temporada_activa'");
    $stmt->execute();
    $valor = (string)$stmt->fetchColumn();
    if (preg_match('/^(\d{4})/', $valor, $m)) return (int)$m[1] + 1;
    return (int)date('Y') + ((int)date('n') >= 9 ? 1 : 0);
}

// Edad máster en la temporada: año de referencia − año de nacimiento; null si no hay fecha.
function ce_edad_temporada(?string $fecha_nacimiento, int $anio_ref): ?int
{
    if (!$fecha_nacimiento || !preg_match('/^(\d{4})/', $fecha_nacimiento, $m)) return null;
    return $anio_ref - (int)$m[1];
}

function crear_competicion_entrenador(PDO $pdo, array $datos, int $creado_por): int
{
    $v = ce_validar_datos($datos);
    $stmt = $pdo->prepare('
        INSERT INTO competicion_entrenador (nombre, lugar, fecha, piscina, marcas_desde, marcas_hasta, minimas_fuente, oficial, categorias, creado_por)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ');
    $stmt->execute([$v['nombre'], $v['lugar'], $v['fecha'], $v['piscina'], $v['marcas_desde'], $v['marcas_hasta'], $v['minimas_fuente'], $v['oficial'], $v['categorias'], $creado_por]);
    return (int)$pdo->lastInsertId();
}

function actualizar_competicion_entrenador(PDO $pdo, int $id, array $datos): void
{
    $v = ce_validar_datos($datos);
    $pdo->prepare('
        UPDATE competicion_entrenador
        SET nombre = ?, lugar = ?, fecha = ?, piscina = ?, marcas_desde = ?, marcas_hasta = ?, minimas_fuente = ?, oficial = ?, categorias = ?
        WHERE id = ?
    ')->execute([$v['nombre'], $v['lugar'], $v['fecha'], $v['piscina'], $v['marcas_desde'], $v['marcas_hasta'], $v['minimas_fuente'], $v['oficial'], $v['categorias'], $id]);
}

function eliminar_competicion_entrenador(PDO $pdo, int $id): void
{
    $pdo->prepare('DELETE FROM competicion_entrenador WHERE id = ?')->execute([$id]);
}

function listar_tiempos_competicion(PDO $pdo, int $competicion_id): array
{
    $stmt = $pdo->prepare('
        SELECT t.*, u.nombre AS nadador_nombre, u.sexo AS nadador_sexo
        FROM competicion_entrenador_tiempos t
        JOIN users u ON u.id = t.user_id
        WHERE t.competicion_id = ?
        ORDER BY u.nombre, t.prueba
    ');
    $stmt->execute([$competicion_id]);
    return $stmt->fetchAll();
}

function obtener_tiempo_entrenador(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('
        SELECT t.*, u.nombre AS nadador_nombre, c.nombre AS competicion_nombre, c.fecha AS competicion_fecha
        FROM competicion_entrenador_tiempos t
        JOIN users u ON u.id = t.user_id
        JOIN competicion_entrenador c ON c.id = t.competicion_id
        WHERE t.id = ?
    ');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

// Crea (o mejora) la marca de un tiempo de competición. Devuelve el id si la marca es nuestra
// (recién creada); null si ya existía una con esa clave (no se enlaza).
function ce_crear_marca_tiempo(PDO $pdo, array $comp, int $userId, string $prueba, string $piscina, string $tiempoStr, float $secs): ?int
{
    $lugar = trim((string)($comp['lugar'] ?? '')) ?: $comp['nombre'];
    $stmt = $pdo->prepare('SELECT id, tiempo_seg FROM marcas WHERE user_id = ? AND prueba = ? AND piscina = ? AND fecha_marca = ? AND lugar = ?');
    $stmt->execute([$userId, $prueba, $piscina, $comp['fecha'], $lugar]);
    $prev = $stmt->fetch();
    if (!$prev) {
        $pdo->prepare('INSERT INTO marcas (user_id, prueba, piscina, tiempo, tiempo_seg, fecha_marca, lugar) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$userId, $prueba, $piscina, $tiempoStr, $secs, $comp['fecha'], $lugar]);
        return (int)$pdo->lastInsertId();
    }
    if ($secs < (float)$prev['tiempo_seg']) {
        $pdo->prepare('UPDATE marcas SET tiempo = ?, tiempo_seg = ?, updated_at = NOW() WHERE id = ?')
            ->execute([$tiempoStr, $secs, $prev['id']]);
    }
    return null;
}

// Guarda el tiempo en la competición y, si la competición es oficial, también como marca
// (para ranking, perfil y récords). Las competiciones no oficiales no crean marca.
// La marca usa fecha y lugar de la competición. Si ya hay una con esa clave se queda la mejor
// y no se enlaza (no es nuestra, no se borra con el tiempo).
function agregar_tiempo_entrenador(PDO $pdo, array $data): int
{
    $comp = !empty($data['competicion_id']) ? obtener_competicion_entrenador($pdo, (int)$data['competicion_id']) : null;
    if (!$comp) {
        throw new InvalidArgumentException('Competición no válida');
    }
    if (empty($data['user_id'])) {
        throw new InvalidArgumentException('Nadador no válido');
    }
    if (!in_array($data['prueba'] ?? '', CE_PRUEBAS, true)) {
        throw new InvalidArgumentException('Prueba no válida');
    }
    if (!in_array($data['piscina'] ?? '', CE_PISCINAS, true)) {
        throw new InvalidArgumentException('Piscina no válida');
    }
    $tiempoStr = trim($data['tiempo'] ?? '');
    $secs = tiempo_a_segundos($tiempoStr);
    if ($secs <= 0) {
        throw new InvalidArgumentException('Formato de tiempo incorrecto. Usa mm:ss.cc o ss.cc');
    }
    $parciales = trim($data['parciales'] ?? '');
    $userId = (int)$data['user_id'];

    $pdo->beginTransaction();
    try {
        $marcaId = !empty($comp['oficial']) ? ce_crear_marca_tiempo($pdo, $comp, $userId, $data['prueba'], $data['piscina'], $tiempoStr, $secs) : null;

        $stmt = $pdo->prepare('
            INSERT INTO competicion_entrenador_tiempos
                (competicion_id, user_id, prueba, piscina, tiempo, tiempo_seg, parciales, marca_id, registrado_por)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $stmt->execute([
            (int)$comp['id'],
            $userId,
            $data['prueba'],
            $data['piscina'],
            $tiempoStr,
            $secs,
            $parciales !== '' ? $parciales : null,
            $marcaId,
            (int)$data['registrado_por'],
        ]);
        $id = (int)$pdo->lastInsertId();
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    return $id;
}

// Borra un tiempo de la competición (sus comentarios caen por ON DELETE CASCADE).
// Si venía de RFEN se anota como descarte para que la importación no lo vuelva a meter.
function eliminar_tiempo_entrenador(PDO $pdo, int $competicion_id, int $tiempo_id): void
{
    $stmt = $pdo->prepare('SELECT * FROM competicion_entrenador_tiempos WHERE id = ? AND competicion_id = ?');
    $stmt->execute([$tiempo_id, $competicion_id]);
    $t = $stmt->fetch();
    if (!$t) return;
    if ($t['origen'] === 'rfen') {
        $pdo->prepare('INSERT IGNORE INTO competicion_entrenador_rfen_descartes (competicion_id, user_id, prueba, piscina) VALUES (?, ?, ?, ?)')
            ->execute([$competicion_id, $t['user_id'], $t['prueba'], $t['piscina']]);
    }
    $pdo->prepare('DELETE FROM competicion_entrenador_tiempos WHERE id = ?')->execute([$tiempo_id]);
    // La marca que se creó con este tiempo se va con él
    if (!empty($t['marca_id'])) {
        $pdo->prepare('DELETE FROM marcas WHERE id = ?')->execute([$t['marca_id']]);
    }
}

// ─── Resultados desde RFEN ───────────────────────────────────────────────────

// Días tras `fecha` que cuentan como la misma competición (competiciones de varios días)
const CE_RFEN_DIAS_COMPETICION = 2;
// El cron revisa las competiciones celebradas en los últimos N días
const CE_RFEN_DIAS_SINCRONIZAR = 30;

// Copia a la competición las marcas (ya importadas de RFEN) que los convocados hicieron en sus fechas.
// Por nadador×prueba×piscina se queda la mejor; no toca lo que ya tenga tiempo ni lo descartado.
function ce_importar_tiempos_rfen(PDO $pdo, array $comp, ?int $registrado_por = null): int
{
    $stmt = $pdo->prepare('
        SELECT m.user_id, m.prueba, m.piscina, m.tiempo, m.tiempo_seg
        FROM marcas m
        JOIN competicion_entrenador_convocados v ON v.user_id = m.user_id AND v.competicion_id = ?
        WHERE m.es_parcial = 0 AND m.tiempo_seg > 0
          AND m.fecha_marca BETWEEN ? AND DATE_ADD(?, INTERVAL ? DAY)
          AND NOT EXISTS (SELECT 1 FROM competicion_entrenador_tiempos x WHERE x.marca_id = m.id)
          AND NOT EXISTS (SELECT 1 FROM competicion_entrenador_tiempos t
                          WHERE t.competicion_id = v.competicion_id AND t.user_id = m.user_id
                            AND t.prueba = m.prueba AND t.piscina = m.piscina)
          AND NOT EXISTS (SELECT 1 FROM competicion_entrenador_rfen_descartes d
                          WHERE d.competicion_id = v.competicion_id AND d.user_id = m.user_id
                            AND d.prueba = m.prueba AND d.piscina = m.piscina)
        ORDER BY m.tiempo_seg
    ');
    $stmt->execute([$comp['id'], $comp['fecha'], $comp['fecha'], CE_RFEN_DIAS_COMPETICION]);

    $mejores = [];
    foreach ($stmt->fetchAll() as $m) {
        $mejores[$m['user_id'] . '|' . $m['prueba'] . '|' . $m['piscina']] ??= $m;
    }

    $ins = $pdo->prepare("
        INSERT INTO competicion_entrenador_tiempos
            (competicion_id, user_id, prueba, piscina, tiempo, tiempo_seg, origen, registrado_por)
        VALUES (?, ?, ?, ?, ?, ?, 'rfen', ?)
    ");
    foreach ($mejores as $m) {
        $ins->execute([$comp['id'], $m['user_id'], $m['prueba'], $m['piscina'], $m['tiempo'], $m['tiempo_seg'],
            $registrado_por ?? (int)$comp['creado_por']]);
    }
    return count($mejores);
}

// Para el cron: importa en todas las competiciones recientes. Devuelve [nombre competición => tiempos añadidos].
function ce_importar_tiempos_rfen_recientes(PDO $pdo): array
{
    $stmt = $pdo->prepare('SELECT * FROM competicion_entrenador WHERE fecha BETWEEN DATE_SUB(CURDATE(), INTERVAL ? DAY) AND CURDATE()');
    $stmt->execute([CE_RFEN_DIAS_SINCRONIZAR]);
    $res = [];
    foreach ($stmt->fetchAll() as $comp) {
        $res[$comp['nombre']] = ce_importar_tiempos_rfen($pdo, $comp);
    }
    return $res;
}

function listar_tiempos_socio(PDO $pdo, int $user_id): array
{
    $stmt = $pdo->prepare('
        SELECT t.*, c.nombre AS competicion_nombre, c.fecha AS competicion_fecha, c.oficial AS competicion_oficial
        FROM competicion_entrenador_tiempos t
        JOIN competicion_entrenador c ON c.id = t.competicion_id
        WHERE t.user_id = ?
        ORDER BY c.fecha DESC, t.id DESC
    ');
    $stmt->execute([$user_id]);
    return $stmt->fetchAll();
}

function puede_ver_tiempo_socio(array $tiempo, array $user): bool
{
    if (($user['rol'] ?? '') === 'admin') return true;
    return (int)$tiempo['user_id'] === (int)$user['id'];
}

function listar_comentarios_tiempo(PDO $pdo, int $tiempo_id): array
{
    $stmt = $pdo->prepare('
        SELECT c.*, u.nombre AS autor_nombre, u.rol AS autor_rol
        FROM competicion_entrenador_comentarios c
        JOIN users u ON u.id = c.user_id
        WHERE c.tiempo_id = ?
        ORDER BY c.created_at ASC
    ');
    $stmt->execute([$tiempo_id]);
    return $stmt->fetchAll();
}

function agregar_comentario_tiempo(PDO $pdo, int $tiempo_id, int $user_id, string $contenido): void
{
    $contenido = trim($contenido);
    if ($contenido === '') throw new InvalidArgumentException('Comentario vacío');
    $pdo->prepare('INSERT INTO competicion_entrenador_comentarios (tiempo_id, user_id, contenido) VALUES (?, ?, ?)')
        ->execute([$tiempo_id, $user_id, $contenido]);
}

// ─── Convocatoria ────────────────────────────────────────────────────────────

function listar_convocados(PDO $pdo, int $competicion_id): array
{
    $stmt = $pdo->prepare('
        SELECT u.id, u.nombre, u.sexo, u.liga, u.fecha_nacimiento
        FROM competicion_entrenador_convocados v
        JOIN users u ON u.id = v.user_id
        WHERE v.competicion_id = ?
        ORDER BY u.nombre
    ');
    $stmt->execute([$competicion_id]);
    return $stmt->fetchAll();
}

function listar_no_convocados(PDO $pdo, int $competicion_id): array
{
    $stmt = $pdo->prepare("
        SELECT id, nombre, sexo, liga
        FROM users
        WHERE rol = 'socio' AND estado = 'activo' AND nadador_activo = 1
          AND id NOT IN (SELECT user_id FROM competicion_entrenador_convocados WHERE competicion_id = ?)
        ORDER BY nombre
    ");
    $stmt->execute([$competicion_id]);
    return $stmt->fetchAll();
}

function convocar_nadador(PDO $pdo, int $competicion_id, int $user_id): void
{
    $stmt = $pdo->prepare("SELECT 1 FROM users WHERE id = ? AND rol = 'socio' AND estado = 'activo'");
    $stmt->execute([$user_id]);
    if (!$stmt->fetchColumn()) throw new InvalidArgumentException('Nadador no válido');
    $pdo->prepare('INSERT IGNORE INTO competicion_entrenador_convocados (competicion_id, user_id) VALUES (?, ?)')
        ->execute([$competicion_id, $user_id]);
}

// Convoca a todos los nadadores activos de un grupo de entrenamiento. Devuelve cuántos nuevos.
function convocar_grupo(PDO $pdo, int $competicion_id, int $grupo_id): int
{
    $stmt = $pdo->prepare("
        INSERT IGNORE INTO competicion_entrenador_convocados (competicion_id, user_id)
        SELECT ?, u.id
        FROM grupo_nadadores gn
        JOIN users u ON u.id = gn.user_id
        WHERE gn.grupo_id = ? AND u.rol = 'socio' AND u.estado = 'activo' AND u.nadador_activo = 1
    ");
    $stmt->execute([$competicion_id, $grupo_id]);
    return $stmt->rowCount();
}

// Convoca a todos los nadadores activos de una liga (categoría). Devuelve cuántos se han añadido.
function convocar_liga(PDO $pdo, int $competicion_id, string $liga): int
{
    if (!in_array($liga, CE_LIGAS, true)) throw new InvalidArgumentException('Categoría no válida');
    $stmt = $pdo->prepare("
        INSERT IGNORE INTO competicion_entrenador_convocados (competicion_id, user_id)
        SELECT ?, u.id FROM users u
        WHERE u.liga = ? AND u.rol = 'socio' AND u.estado = 'activo' AND u.nadador_activo = 1
    ");
    $stmt->execute([$competicion_id, $liga]);
    return $stmt->rowCount();
}

// Nadadores activos por liga, para el desplegable de convocar por categoría
function contar_nadadores_por_liga(PDO $pdo): array
{
    $rows = $pdo->query("
        SELECT liga, COUNT(*) AS n FROM users
        WHERE rol = 'socio' AND estado = 'activo' AND nadador_activo = 1 AND liga IS NOT NULL AND liga <> ''
        GROUP BY liga
    ")->fetchAll(PDO::FETCH_KEY_PAIR);
    $res = [];
    foreach (CE_LIGAS as $l) if (!empty($rows[$l])) $res[$l] = (int)$rows[$l];
    return $res;
}

// Publica la convocatoria (los nadadores ya la ven) y envía un mensaje a los convocados. Devuelve el id de la comunicación.
function publicar_convocatoria(PDO $pdo, array $comp, int $admin_id): int
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM competicion_entrenador_convocados WHERE competicion_id = ?');
    $stmt->execute([$comp['id']]);
    if (!$stmt->fetchColumn()) throw new InvalidArgumentException('No hay nadadores convocados');

    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE competicion_entrenador SET convocatoria_publicada_at = NOW() WHERE id = ?')
            ->execute([$comp['id']]);
        $titulo = mb_substr('Convocatoria: ' . $comp['nombre'], 0, 255);
        $fecha = date('d/m/Y', strtotime($comp['fecha']));
        $lugar = trim((string)($comp['lugar'] ?? ''));
        $contenido = 'Has sido convocado/a a ' . $comp['nombre'] . ' (' . $fecha . ($lugar !== '' ? ', ' . $lugar : '') . '). Consulta tus pruebas en Mis competiciones.';
        $pdo->prepare("INSERT INTO comunicaciones (tipo, titulo, contenido, destinatario_tipo, destinatario_valor, admin_id) VALUES ('mensaje', ?, ?, 'convocados', ?, ?)")
            ->execute([$titulo, $contenido, (string)$comp['id'], $admin_id]);
        $id = (int)$pdo->lastInsertId();
        $pdo->commit();
        return $id;
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

// Vuelve a dejarla en borrador (los nadadores dejan de verla). No borra mensajes ya enviados.
function despublicar_convocatoria(PDO $pdo, int $competicion_id): void
{
    $pdo->prepare('UPDATE competicion_entrenador SET convocatoria_publicada_at = NULL WHERE id = ?')
        ->execute([$competicion_id]);
}

// Si cambian fecha o lugar de la competición, las marcas creadas desde sus tiempos manuales también
function sincronizar_marcas_competicion(PDO $pdo, array $comp): void
{
    $lugar = trim((string)($comp['lugar'] ?? '')) ?: $comp['nombre'];
    $pdo->prepare('
        UPDATE IGNORE marcas m JOIN competicion_entrenador_tiempos t ON t.marca_id = m.id
        SET m.fecha_marca = ?, m.lugar = ?
        WHERE t.competicion_id = ?
    ')->execute([$comp['fecha'], $lugar, $comp['id']]);
}

// Oficial ↔ no oficial: las no oficiales no tienen marcas (no cuentan en ranking, récords ni perfil).
// Idempotente: se llama siempre que se guardan los datos de la competición.
function sincronizar_oficial_competicion(PDO $pdo, array $comp): void
{
    $pdo->beginTransaction();
    try {
        if (empty($comp['oficial'])) {
            $stmt = $pdo->prepare('SELECT marca_id FROM competicion_entrenador_tiempos WHERE competicion_id = ? AND marca_id IS NOT NULL');
            $stmt->execute([$comp['id']]);
            $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

            $pdo->prepare('UPDATE competicion_entrenador_tiempos SET marca_id = NULL WHERE competicion_id = ?')
                ->execute([$comp['id']]);

            if ($ids) {
                $placeholders = implode(', ', array_fill(0, count($ids), '?'));
                $pdo->prepare('DELETE FROM marcas WHERE id IN (' . $placeholders . ')')->execute($ids);
            }

            // Marcas sin enlazar que son copia exacta de un tiempo manual de esta competición
            // (mismo nadador, prueba, piscina, fecha, lugar y tiempo): también fuera
            $lugar = trim((string)($comp['lugar'] ?? '')) ?: $comp['nombre'];
            $pdo->prepare("
                DELETE m FROM marcas m
                JOIN competicion_entrenador_tiempos t
                  ON t.user_id = m.user_id AND t.prueba = m.prueba AND t.piscina = m.piscina
                WHERE t.competicion_id = ? AND t.origen = 'manual'
                  AND m.fecha_marca = ? AND m.lugar = ? AND ABS(m.tiempo_seg - t.tiempo_seg) < 0.005
            ")->execute([$comp['id'], $comp['fecha'], $lugar]);
        } else {
            $stmt = $pdo->prepare("SELECT id, user_id, prueba, piscina, tiempo, tiempo_seg FROM competicion_entrenador_tiempos WHERE competicion_id = ? AND marca_id IS NULL AND (origen IS NULL OR origen <> 'rfen')");
            $stmt->execute([$comp['id']]);
            $upd = $pdo->prepare('UPDATE competicion_entrenador_tiempos SET marca_id = ? WHERE id = ?');
            foreach ($stmt->fetchAll() as $row) {
                $mid = ce_crear_marca_tiempo($pdo, $comp, (int)$row['user_id'], $row['prueba'], $row['piscina'], $row['tiempo'], (float)$row['tiempo_seg']);
                if ($mid) {
                    $upd->execute([$mid, $row['id']]);
                }
            }
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

// Quita al nadador de la convocatoria: sus pruebas caen por FK; las postas de relevo se borran aquí.
function desconvocar_nadador(PDO $pdo, int $competicion_id, int $user_id): void
{
    $pdo->beginTransaction();
    try {
        $pdo->prepare('
            DELETE rn FROM competicion_entrenador_relevo_nadadores rn
            JOIN competicion_entrenador_relevos r ON r.id = rn.relevo_id
            WHERE r.competicion_id = ? AND rn.user_id = ?
        ')->execute([$competicion_id, $user_id]);
        $pdo->prepare('DELETE FROM competicion_entrenador_convocados WHERE competicion_id = ? AND user_id = ?')
            ->execute([$competicion_id, $user_id]);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

// Pruebas inscritas agrupadas por nadador: [user_id => [prueba => fila]]
function listar_pruebas_convocatoria(PDO $pdo, int $competicion_id): array
{
    $stmt = $pdo->prepare('SELECT * FROM competicion_entrenador_pruebas WHERE competicion_id = ? ORDER BY id');
    $stmt->execute([$competicion_id]);
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $out[(int)$r['user_id']][$r['prueba']] = $r;
    }
    foreach ($out as &$pruebas) {
        uksort($pruebas, fn($a, $b) => array_search($a, CE_PRUEBAS, true) <=> array_search($b, CE_PRUEBAS, true));
    }
    return $out;
}

// $objetivo: salida de ce_datos_objetivo(). Si la prueba ya estaba inscrita no se toca su objetivo.
function inscribir_prueba(PDO $pdo, array $comp, array $nadador, string $prueba, ?array $objetivo = null): void
{
    if (!in_array($prueba, CE_PRUEBAS, true)) throw new InvalidArgumentException('Prueba no válida');
    $marca = ce_marca_inscripcion($pdo, $comp, $nadador, $prueba);
    $pdo->prepare('
        INSERT INTO competicion_entrenador_pruebas
            (competicion_id, user_id, prueba, marca_tiempo, marca_seg, marca_piscina, marca_fecha, objetivo, objetivo_tiempo, objetivo_seg)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE prueba = prueba
    ')->execute([
        (int)$comp['id'], (int)$nadador['id'], $prueba,
        $marca['tiempo'] ?? null, $marca['seg'] ?? null, $marca['piscina'] ?? null, $marca['fecha'] ?? null,
        $objetivo['objetivo'] ?? null, $objetivo['tiempo'] ?? null, $objetivo['seg'] ?? null,
    ]);
}

function desinscribir_prueba(PDO $pdo, int $competicion_id, int $user_id, string $prueba): void
{
    $pdo->prepare('DELETE FROM competicion_entrenador_pruebas WHERE competicion_id = ? AND user_id = ? AND prueba = ?')
        ->execute([$competicion_id, $user_id, $prueba]);
}

// Vuelve a calcular la marca de inscripción de todas las pruebas (tras cambiar ventana, piscina o mínimas).
function recalcular_marcas_convocatoria(PDO $pdo, array $comp): int
{
    $nadadores = [];
    foreach (listar_convocados($pdo, (int)$comp['id']) as $n) $nadadores[(int)$n['id']] = $n;
    $upd = $pdo->prepare('
        UPDATE competicion_entrenador_pruebas
        SET marca_tiempo = ?, marca_seg = ?, marca_piscina = ?, marca_fecha = ?
        WHERE id = ?
    ');
    $n = 0;
    foreach (listar_pruebas_convocatoria($pdo, (int)$comp['id']) as $uid => $pruebas) {
        if (!isset($nadadores[$uid])) continue;
        foreach ($pruebas as $prueba => $fila) {
            $m = ce_marca_inscripcion($pdo, $comp, $nadadores[$uid], $prueba);
            $upd->execute([$m['tiempo'] ?? null, $m['seg'] ?? null, $m['piscina'] ?? null, $m['fecha'] ?? null, (int)$fila['id']]);
            $n++;
        }
    }
    return $n;
}

// ─── Mejores marcas ──────────────────────────────────────────────────────────

// Mejores marcas del nadador dentro de la ventana de la competición, de marcas (RFEN/admin)
// y de tiempos registrados por el entrenador. Sin "hasta", solo cuentan marcas anteriores a la
// competición; los tiempos de la propia competición nunca cuentan.
// Devuelve [prueba][piscina] => [seg, tiempo, fecha].
function ce_mejores_marcas(PDO $pdo, int $user_id, array $comp): array
{
    static $cache = [];
    $key = $user_id . '|' . $comp['id'] . '|' . ($comp['fecha'] ?? '') . '|' . ($comp['marcas_desde'] ?? '') . '|' . ($comp['marcas_hasta'] ?? '');
    if (isset($cache[$key])) return $cache[$key];

    $condM = ''; $condT = ' AND t.competicion_id <> ?'; $pM = [$user_id]; $pT = [$user_id, (int)$comp['id']];
    if (!empty($comp['marcas_desde'])) {
        $condM .= ' AND fecha_marca >= ?'; $pM[] = $comp['marcas_desde'];
        $condT .= ' AND c.fecha >= ?';     $pT[] = $comp['marcas_desde'];
    }
    if (!empty($comp['marcas_hasta'])) {
        $condM .= ' AND fecha_marca <= ?'; $pM[] = $comp['marcas_hasta'];
        $condT .= ' AND c.fecha <= ?';     $pT[] = $comp['marcas_hasta'];
    } else {
        $condM .= ' AND fecha_marca < ?'; $pM[] = $comp['fecha'];
        $condT .= ' AND c.fecha < ?';     $pT[] = $comp['fecha'];
    }
    $stmt = $pdo->prepare("
        SELECT prueba, piscina, tiempo_seg, tiempo, fecha_marca AS fecha
        FROM marcas WHERE user_id = ? AND es_parcial = 0 AND tiempo_seg > 0 $condM
        UNION ALL
        SELECT t.prueba, t.piscina, t.tiempo_seg, t.tiempo, c.fecha
        FROM competicion_entrenador_tiempos t
        JOIN competicion_entrenador c ON c.id = t.competicion_id
        WHERE t.user_id = ? AND t.tiempo_seg > 0 $condT
    ");
    $stmt->execute(array_merge($pM, $pT));
    $best = [];
    foreach ($stmt->fetchAll() as $r) {
        $seg = (float)$r['tiempo_seg'];
        $cur = $best[$r['prueba']][$r['piscina']] ?? null;
        if (!$cur || $seg < $cur['seg']) {
            $best[$r['prueba']][$r['piscina']] = ['seg' => $seg, 'tiempo' => segundos_a_tiempo($seg), 'fecha' => $r['fecha']];
        }
    }
    return $cache[$key] = $best;
}

// Elige la marca con la que se inscribe: si hay mínimas, la que mejor % da respecto a la
// mínima de su piscina; si no, la de la piscina de la competición y, en su defecto, la otra.
function ce_marca_inscripcion(PDO $pdo, array $comp, array $nadador, string $prueba): ?array
{
    $porPiscina = ce_mejores_marcas($pdo, (int)$nadador['id'], $comp)[$prueba] ?? [];
    if (!$porPiscina) return null;

    $minimas = ce_minimas_nadador($pdo, $comp, $nadador, $prueba);
    $mejor = null; $mejorPct = -1;
    foreach ($porPiscina as $piscina => $m) {
        if (isset($minimas[$piscina])) {
            $pct = $minimas[$piscina] / $m['seg'];
            if ($pct > $mejorPct) { $mejorPct = $pct; $mejor = $m + ['piscina' => $piscina]; }
        }
    }
    if ($mejor) return $mejor;

    $piscina = isset($porPiscina[$comp['piscina']]) ? $comp['piscina'] : array_key_first($porPiscina);
    return $porPiscina[$piscina] + ['piscina' => $piscina];
}

// ─── Mínimas ─────────────────────────────────────────────────────────────────

// Mínimas aplicables al nadador para la prueba: [piscina => segundos].
function ce_minimas_nadador(PDO $pdo, array $comp, array $nadador, string $prueba): array
{
    $fuente = $comp['minimas_fuente'] ?? 'ninguna';
    $sexo = $nadador['sexo'] ?? null;
    if ($fuente === 'ninguna' || !$sexo) return [];

    if ($fuente === 'rfen') {
        static $rfen = null;
        $rfen ??= minimas_cargar($pdo);
        $edad = edad_deportiva($comp['fecha'], $nadador['fecha_nacimiento'] ?? null);
        $out = [];
        foreach (CE_PISCINAS as $piscina) {
            $m = minima_para($rfen, $prueba, $piscina, $sexo, $edad);
            if ($m) $out[$piscina] = $m['seg'];
        }
        return $out;
    }

    // Propias: coincide sexo y año de nacimiento dentro del rango (rango vacío = cualquiera).
    // Si varias encajan, gana la de rango más estrecho.
    $anio = !empty($nadador['fecha_nacimiento']) ? (int)substr($nadador['fecha_nacimiento'], 0, 4) : null;
    $out = []; $ancho = [];
    foreach (listar_minimas_competicion($pdo, (int)$comp['id']) as $m) {
        if ($m['prueba'] !== $prueba || $m['sexo'] !== $sexo) continue;
        $desde = $m['anio_desde'] !== null ? (int)$m['anio_desde'] : null;
        $hasta = $m['anio_hasta'] !== null ? (int)$m['anio_hasta'] : null;
        if (($desde !== null || $hasta !== null) && $anio === null) continue;
        if ($desde !== null && $anio < $desde) continue;
        if ($hasta !== null && $anio > $hasta) continue;
        $w = ($hasta ?? 9999) - ($desde ?? 0);
        if (!isset($ancho[$m['piscina']]) || $w < $ancho[$m['piscina']]) {
            $ancho[$m['piscina']] = $w;
            $out[$m['piscina']] = (float)$m['tiempo_seg'];
        }
    }
    return $out;
}

// Estado de la marca de inscripción frente a la mínima de su piscina, o null si no hay mínima.
function ce_estado_minima(PDO $pdo, array $comp, array $nadador, array $fila): ?array
{
    if (($nadador['liga'] ?? '') === 'master') return null;
    $minimas = ce_minimas_nadador($pdo, $comp, $nadador, $fila['prueba']);
    if (!$minimas) return null;
    if (empty($fila['marca_seg']) || !isset($minimas[$fila['marca_piscina']])) {
        $piscina = isset($minimas[$comp['piscina']]) ? $comp['piscina'] : array_key_first($minimas);
        return ['ok' => false, 'pct' => null, 'min_seg' => $minimas[$piscina], 'piscina' => $piscina];
    }
    $min = $minimas[$fila['marca_piscina']];
    $pct = $min / (float)$fila['marca_seg'] * 100;
    return ['ok' => $pct >= 100, 'pct' => $pct, 'min_seg' => $min, 'piscina' => $fila['marca_piscina']];
}

function render_ce_minima_badge(?array $estado): string
{
    if (!$estado) return '';
    $title = 'Mínima ' . $estado['piscina'] . ': ' . segundos_a_tiempo($estado['min_seg']);
    if ($estado['pct'] === null) {
        return '<span class="ce-badge ce-badge--none" title="' . e($title) . '">Sin marca · mín. ' . e(segundos_a_tiempo($estado['min_seg'])) . '</span>';
    }
    $cls = $estado['ok'] ? 'ok' : ($estado['pct'] >= 95 ? 'cerca' : 'lejos');
    $txt = $estado['ok'] ? '✓ Mínima' : number_format($estado['pct'], 1, ',', '') . '%';
    return '<span class="ce-badge ce-badge--' . $cls . '" title="' . e($title) . '">' . $txt . '</span>';
}

function listar_minimas_competicion(PDO $pdo, int $competicion_id, bool $refrescar = false): array
{
    static $cache = [];
    if (!$refrescar && isset($cache[$competicion_id])) return $cache[$competicion_id];
    $stmt = $pdo->prepare('
        SELECT * FROM competicion_entrenador_minimas
        WHERE competicion_id = ?
        ORDER BY etiqueta, anio_desde, anio_hasta, piscina, FIELD(prueba, ' . implode(',', array_fill(0, count(CE_PRUEBAS), '?')) . '), sexo
    ');
    $stmt->execute(array_merge([$competicion_id], CE_PRUEBAS));
    return $cache[$competicion_id] = $stmt->fetchAll();
}

// Guarda un bloque de mínimas (misma etiqueta, rango de años y piscina) desde una rejilla prueba×sexo.
// $tiempos = [prueba => ['M' => '1:05.43', 'F' => '...']]. Sustituye las existentes del mismo bloque.
function guardar_bloque_minimas(PDO $pdo, int $competicion_id, ?string $etiqueta, ?int $anio_desde, ?int $anio_hasta, string $piscina, array $tiempos): int
{
    if (!in_array($piscina, CE_PISCINAS, true)) throw new InvalidArgumentException('Piscina no válida');
    if ($anio_desde !== null && $anio_hasta !== null && $anio_desde > $anio_hasta) {
        throw new InvalidArgumentException('El año "desde" es posterior al año "hasta"');
    }
    $etiqueta = $etiqueta !== null && trim($etiqueta) !== '' ? mb_substr(trim($etiqueta), 0, 60) : null;

    $filas = [];
    foreach (CE_PRUEBAS as $prueba) {
        foreach (['M', 'F'] as $sexo) {
            $txt = trim($tiempos[$prueba][$sexo] ?? '');
            if ($txt === '') continue;
            $seg = tiempo_a_segundos($txt);
            if ($seg <= 0) throw new InvalidArgumentException('Tiempo incorrecto en ' . format_prueba($prueba) . " ($sexo): $txt");
            $filas[] = [$prueba, $sexo, $seg];
        }
    }
    if (!$filas) throw new InvalidArgumentException('No has introducido ninguna mínima');

    $pdo->beginTransaction();
    try {
        $pdo->prepare('
            DELETE FROM competicion_entrenador_minimas
            WHERE competicion_id = ? AND piscina = ? AND etiqueta <=> ? AND anio_desde <=> ? AND anio_hasta <=> ?
        ')->execute([$competicion_id, $piscina, $etiqueta, $anio_desde, $anio_hasta]);
        $ins = $pdo->prepare('
            INSERT INTO competicion_entrenador_minimas (competicion_id, etiqueta, prueba, piscina, sexo, anio_desde, anio_hasta, tiempo_seg)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ');
        foreach ($filas as [$prueba, $sexo, $seg]) {
            $ins->execute([$competicion_id, $etiqueta, $prueba, $piscina, $sexo, $anio_desde, $anio_hasta, $seg]);
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    listar_minimas_competicion($pdo, $competicion_id, true);
    return count($filas);
}

function eliminar_bloque_minimas(PDO $pdo, int $competicion_id, ?string $etiqueta, ?int $anio_desde, ?int $anio_hasta, string $piscina): void
{
    $pdo->prepare('
        DELETE FROM competicion_entrenador_minimas
        WHERE competicion_id = ? AND piscina = ? AND etiqueta <=> ? AND anio_desde <=> ? AND anio_hasta <=> ?
    ')->execute([$competicion_id, $piscina, $etiqueta, $anio_desde, $anio_hasta]);
    listar_minimas_competicion($pdo, $competicion_id, true);
}

// Agrupa las mínimas por bloque para mostrarlas como rejilla.
function agrupar_minimas(array $minimas): array
{
    $bloques = [];
    foreach ($minimas as $m) {
        $k = json_encode([$m['etiqueta'], $m['anio_desde'], $m['anio_hasta'], $m['piscina']]);
        $bloques[$k] ??= [
            'etiqueta' => $m['etiqueta'], 'anio_desde' => $m['anio_desde'], 'anio_hasta' => $m['anio_hasta'],
            'piscina' => $m['piscina'], 'tiempos' => [],
        ];
        $bloques[$k]['tiempos'][$m['prueba']][$m['sexo']] = (float)$m['tiempo_seg'];
    }
    return array_values($bloques);
}

function ce_rango_anios(?int $desde, ?int $hasta): string
{
    if ($desde === null && $hasta === null) return 'Todos los años';
    if ($desde !== null && $hasta !== null) return $desde === $hasta ? "Nacidos en $desde" : "Nacidos $desde–$hasta";
    return $desde !== null ? "Nacidos en $desde o después" : "Nacidos en $hasta o antes";
}

// ─── Series de salida ────────────────────────────────────────────────────────

const CE_CALLES = 3;
// World Aquatics 3.2.5.1: calle de cada nadador de la serie, del más rápido al más lento
const CE_ORDEN_CALLES = [2, 3, 1];
const CE_PRUEBA_POPULAR = '50LP';
const CE_PROGRAMA_SEXOS = ['F' => 'Femenino', 'M' => 'Masculino', 'X' => 'Mixto'];

function ce_format_prueba_programa(string $prueba): string
{
    return $prueba === CE_PRUEBA_POPULAR ? '50 Libre Popular' : format_prueba($prueba);
}

function ce_validar_programa(string $prueba, string $sexo): void
{
    if ($prueba === CE_PRUEBA_POPULAR) {
        if (!in_array($sexo, ['M', 'F', 'X'], true)) throw new InvalidArgumentException('Sexo no válido');
        return;
    }
    if (!in_array($prueba, CE_PRUEBAS, true)) throw new InvalidArgumentException('Prueba no válida');
    if ($sexo === 'X') throw new InvalidArgumentException('Solo la prueba popular puede ser mixta');
    if (!in_array($sexo, ['M', 'F'], true)) throw new InvalidArgumentException('Sexo no válido');
}

function listar_programa(PDO $pdo, int $competicion_id): array
{
    $stmt = $pdo->prepare('SELECT * FROM competicion_entrenador_programa WHERE competicion_id = ? ORDER BY orden, id');
    $stmt->execute([$competicion_id]);
    return $stmt->fetchAll();
}

function agregar_programa(PDO $pdo, int $competicion_id, string $prueba, string $sexo): void
{
    ce_validar_programa($prueba, $sexo);
    $stmt = $pdo->prepare('SELECT id FROM competicion_entrenador_programa WHERE competicion_id = ? AND prueba = ? AND sexo = ?');
    $stmt->execute([$competicion_id, $prueba, $sexo]);
    if ($stmt->fetch()) throw new InvalidArgumentException('Esa prueba ya está en el programa');
    $pdo->prepare('
        INSERT INTO competicion_entrenador_programa (competicion_id, orden, prueba, sexo)
        SELECT ?, COALESCE(MAX(orden), 0) + 1, ?, ? FROM competicion_entrenador_programa WHERE competicion_id = ?
    ')->execute([$competicion_id, $prueba, $sexo, $competicion_id]);
}

function rellenar_programa_inscritas(PDO $pdo, int $competicion_id): int
{
    $stmt = $pdo->prepare('
        SELECT DISTINCT p.prueba, u.sexo
        FROM competicion_entrenador_pruebas p
        JOIN users u ON u.id = p.user_id
        WHERE p.competicion_id = ?
    ');
    $stmt->execute([$competicion_id]);
    $tienen = [];
    foreach ($stmt->fetchAll() as $r) $tienen[$r['prueba'] . '|' . $r['sexo']] = true;
    $existentes = [];
    foreach (listar_programa($pdo, $competicion_id) as $fila) $existentes[$fila['prueba'] . '|' . $fila['sexo']] = true;

    $n = 0;
    foreach (CE_PRUEBAS as $prueba) {
        foreach (['F', 'M'] as $sexo) {
            $k = $prueba . '|' . $sexo;
            if (isset($tienen[$k]) && !isset($existentes[$k])) {
                agregar_programa($pdo, $competicion_id, $prueba, $sexo);
                $existentes[$k] = true;
                $n++;
            }
        }
    }
    return $n;
}

function quitar_programa(PDO $pdo, int $competicion_id, int $programa_id): void
{
    $pdo->prepare('DELETE FROM competicion_entrenador_programa WHERE id = ? AND competicion_id = ?')
        ->execute([$programa_id, $competicion_id]);
}

function listar_populares(PDO $pdo, int $competicion_id): array
{
    $stmt = $pdo->prepare('
        SELECT pop.*
        FROM competicion_entrenador_populares pop
        JOIN competicion_entrenador_programa p ON p.id = pop.programa_id
        WHERE p.competicion_id = ?
        ORDER BY p.id, pop.id
    ');
    $stmt->execute([$competicion_id]);

    $porPrograma = [];
    foreach ($stmt->fetchAll() as $r) $porPrograma[(int)$r['programa_id']][] = $r;
    return $porPrograma;
}

function agregar_popular(PDO $pdo, int $competicion_id, int $programa_id, string $nombre, string $tiempo): void
{
    $stmt = $pdo->prepare('SELECT prueba FROM competicion_entrenador_programa WHERE id = ? AND competicion_id = ?');
    $stmt->execute([$programa_id, $competicion_id]);
    $fila = $stmt->fetch();
    if (!$fila || $fila['prueba'] !== CE_PRUEBA_POPULAR) throw new InvalidArgumentException('Prueba no válida');

    $nombre = trim($nombre);
    if ($nombre === '' || mb_strlen($nombre) > 100) throw new InvalidArgumentException('Escribe el nombre del participante');

    $tiempo = trim($tiempo);
    $tiempoSeg = null;
    if ($tiempo !== '') {
        $tiempoSeg = tiempo_a_segundos($tiempo);
        if (!($tiempoSeg > 0)) throw new InvalidArgumentException('Formato de tiempo incorrecto. Usa mm:ss.cc o ss.cc');
    }

    $pdo->prepare('
        INSERT INTO competicion_entrenador_populares (programa_id, nombre, tiempo, tiempo_seg)
        VALUES (?, ?, ?, ?)
    ')->execute([$programa_id, $nombre, $tiempo !== '' ? $tiempo : null, $tiempoSeg]);
}

function quitar_popular(PDO $pdo, int $competicion_id, int $popular_id): void
{
    $pdo->prepare('
        DELETE pop FROM competicion_entrenador_populares pop
        JOIN competicion_entrenador_programa p ON p.id = pop.programa_id
        WHERE pop.id = ? AND p.competicion_id = ?
    ')->execute([$popular_id, $competicion_id]);
}

function mover_programa(PDO $pdo, int $competicion_id, int $programa_id, int $direccion): void
{
    $stmt = $pdo->prepare('SELECT id, orden FROM competicion_entrenador_programa WHERE id = ? AND competicion_id = ?');
    $stmt->execute([$programa_id, $competicion_id]);
    $actual = $stmt->fetch();
    if (!$actual) return;

    $op = $direccion < 0 ? '<' : '>';
    $orden = $direccion < 0 ? 'DESC' : 'ASC';
    $stmt = $pdo->prepare("
        SELECT id, orden FROM competicion_entrenador_programa
        WHERE competicion_id = ? AND orden $op ?
        ORDER BY orden $orden LIMIT 1
    ");
    $stmt->execute([$competicion_id, $actual['orden']]);
    $vecino = $stmt->fetch();
    if (!$vecino) return;

    $pdo->beginTransaction();
    try {
        $upd = $pdo->prepare('UPDATE competicion_entrenador_programa SET orden = ? WHERE id = ?');
        $upd->execute([$vecino['orden'], $actual['id']]);
        $upd->execute([$actual['orden'], $vecino['id']]);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

function generar_series(PDO $pdo, int $competicion_id): int
{
    $programa = listar_programa($pdo, $competicion_id);
    $pdo->beginTransaction();
    try {
        $pdo->prepare('
            DELETE s FROM competicion_entrenador_series s
            JOIN competicion_entrenador_programa p ON p.id = s.programa_id
            WHERE p.competicion_id = ?
        ')->execute([$competicion_id]);

        $ins = $pdo->prepare('
            INSERT INTO competicion_entrenador_series (programa_id, serie, calle, user_id, popular_id, marca_tiempo, marca_seg)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ');
        $sel = $pdo->prepare('
            SELECT u.id, u.nombre, u.liga, p.marca_tiempo, p.marca_seg
            FROM competicion_entrenador_pruebas p
            JOIN competicion_entrenador_convocados c
              ON c.competicion_id = p.competicion_id AND c.user_id = p.user_id
            JOIN users u ON u.id = p.user_id
            WHERE p.competicion_id = ? AND p.prueba = ? AND u.sexo = ?
        ');
        $selPopular = $pdo->prepare('
            SELECT id AS popular_id, tiempo AS marca_tiempo, tiempo_seg AS marca_seg
            FROM competicion_entrenador_populares
            WHERE programa_id = ?
        ');

        $total = 0;
        foreach ($programa as $fila) {
            if ($fila['prueba'] === CE_PRUEBA_POPULAR) {
                $selPopular->execute([(int)$fila['id']]);
                $nadadores = $selPopular->fetchAll();
            } else {
                $sel->execute([$competicion_id, $fila['prueba'], $fila['sexo']]);
                $nadadores = $sel->fetchAll();
            }
            $n = count($nadadores);
            if ($n === 0) continue;

            // Empates y nadadores sin marca: por sorteo (usort es estable)
            shuffle($nadadores);
            usort($nadadores, function ($a, $b) {
                $sa = $a['marca_seg'] !== null ? (float)$a['marca_seg'] : null;
                $sb = $b['marca_seg'] !== null ? (float)$b['marca_seg'] : null;
                if ($sa === null && $sb === null) return 0;
                if ($sa === null) return -1;
                if ($sb === null) return 1;
                return $sb <=> $sa;
            });

            $numSeries = (int)ceil($n / CE_CALLES);
            $rapidosPrimero = array_reverse($nadadores);
            $grupos = array_chunk($rapidosPrimero, CE_CALLES);
            foreach ($grupos as $k => $g) {
                $serie = $numSeries - $k;
                foreach ($g as $i => $nad) {
                    $ins->execute([
                        (int)$fila['id'], $serie, CE_ORDEN_CALLES[$i],
                        isset($nad['popular_id']) ? null : (int)$nad['id'],
                        $nad['popular_id'] ?? null,
                        $nad['marca_tiempo'],
                        $nad['marca_seg'] !== null ? (float)$nad['marca_seg'] : null,
                    ]);
                    $total++;
                }
            }
        }

        $pdo->prepare('UPDATE competicion_entrenador SET series_generadas_at = NOW() WHERE id = ?')->execute([$competicion_id]);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    return $total;
}

function listar_series(PDO $pdo, int $competicion_id): array
{
    $programa = listar_programa($pdo, $competicion_id);
    if (!$programa) return [];

    $ids = array_column($programa, 'id');
    $in = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("
        SELECT s.*, COALESCE(u.nombre, pop.nombre) AS nombre, u.liga
        FROM competicion_entrenador_series s
        LEFT JOIN users u ON u.id = s.user_id
        LEFT JOIN competicion_entrenador_populares pop ON pop.id = s.popular_id
        WHERE s.programa_id IN ($in)
        ORDER BY s.serie, s.calle
    ");
    $stmt->execute($ids);

    $porPrograma = [];
    foreach ($stmt->fetchAll() as $r) {
        $porPrograma[(int)$r['programa_id']][(int)$r['serie']][] = [
            'calle' => (int)$r['calle'],
            'user_id' => $r['user_id'] !== null ? (int)$r['user_id'] : null,
            'nombre' => $r['nombre'],
            'liga' => $r['liga'],
            'marca_tiempo' => $r['marca_tiempo'],
        ];
    }

    foreach ($programa as &$fila) {
        $fila['series'] = $porPrograma[(int)$fila['id']] ?? [];
        ksort($fila['series']);
    }
    unset($fila);
    return $programa;
}

function pruebas_inscritas_fuera_programa(PDO $pdo, int $competicion_id): array
{
    $stmt = $pdo->prepare('
        SELECT p.prueba, u.sexo, COUNT(*) AS n
        FROM competicion_entrenador_pruebas p
        JOIN users u ON u.id = p.user_id
        WHERE p.competicion_id = ?
        GROUP BY p.prueba, u.sexo
    ');
    $stmt->execute([$competicion_id]);
    $inscritas = [];
    foreach ($stmt->fetchAll() as $r) $inscritas[$r['prueba'] . '|' . $r['sexo']] = (int)$r['n'];

    $programa = [];
    foreach (listar_programa($pdo, $competicion_id) as $fila) $programa[$fila['prueba'] . '|' . $fila['sexo']] = true;

    $fuera = [];
    foreach (CE_PRUEBAS as $prueba) {
        foreach (['F', 'M'] as $sexo) {
            $k = $prueba . '|' . $sexo;
            if (isset($inscritas[$k]) && !isset($programa[$k])) {
                $fuera[] = ['prueba' => $prueba, 'sexo' => $sexo, 'n' => $inscritas[$k]];
            }
        }
    }
    return $fuera;
}

// ─── Relevos ─────────────────────────────────────────────────────────────────

function format_relevo(string $codigo): string
{
    [$dist, $estilo] = CE_RELEVOS[$codigo] ?? [0, ''];
    if (!$dist) return $codigo;
    return relevo_num_postas($codigo) . '×' . $dist . ' ' . ($estilo === 'X' ? 'Estilos' : 'Libre');
}

// Número de postas del relevo (4 u 8), sacado del código
function relevo_num_postas(string $codigo): int
{
    return isset(CE_RELEVOS[$codigo]) ? (int)$codigo : 4;
}

// Prueba individual de cada posta (1..4). Estilos: espalda, braza, mariposa, libre.
function relevo_prueba_posta(string $codigo, int $posicion): ?string
{
    [$dist, $estilo] = CE_RELEVOS[$codigo] ?? [0, ''];
    if (!$dist) return null;
    if ($estilo === 'L') return $dist . 'L';
    return $dist . ['E', 'B', 'M', 'L'][$posicion - 1];
}

function relevo_nombre_posta(string $codigo, int $posicion): string
{
    [, $estilo] = CE_RELEVOS[$codigo] ?? [0, ''];
    if ($estilo === 'X') return ['Espalda', 'Braza', 'Mariposa', 'Libre'][$posicion - 1];
    return 'Posta ' . $posicion;
}

function listar_relevos(PDO $pdo, int $competicion_id): array
{
    $stmt = $pdo->prepare('
        SELECT * FROM competicion_entrenador_relevos
        WHERE competicion_id = ?
        ORDER BY FIELD(prueba, ' . implode(',', array_fill(0, count(CE_RELEVOS), '?')) . '), sexo, nombre, id
    ');
    $stmt->execute(array_merge([$competicion_id], array_keys(CE_RELEVOS)));
    $relevos = $stmt->fetchAll();
    if (!$relevos) return [];

    $ids = array_column($relevos, 'id');
    $stmt = $pdo->prepare('
        SELECT rn.relevo_id, rn.posicion, rn.parcial, u.id, u.nombre, u.sexo, u.fecha_nacimiento
        FROM competicion_entrenador_relevo_nadadores rn
        JOIN users u ON u.id = rn.user_id
        WHERE rn.relevo_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
    ');
    $stmt->execute($ids);
    $postas = [];
    foreach ($stmt->fetchAll() as $r) $postas[(int)$r['relevo_id']][(int)$r['posicion']] = $r;
    foreach ($relevos as &$r) $r['postas'] = $postas[(int)$r['id']] ?? [];
    return $relevos;
}

function obtener_relevo(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM competicion_entrenador_relevos WHERE id = ?');
    $stmt->execute([$id]);
    $r = $stmt->fetch();
    if (!$r) return null;
    $stmt = $pdo->prepare('SELECT posicion, user_id, parcial FROM competicion_entrenador_relevo_nadadores WHERE relevo_id = ?');
    $stmt->execute([$id]);
    $r['postas'] = []; $r['parciales'] = [];
    foreach ($stmt->fetchAll() as $p) {
        $r['postas'][(int)$p['posicion']] = (int)$p['user_id'];
        $r['parciales'][(int)$p['posicion']] = $p['parcial'];
    }
    return $r;
}

// Crea o actualiza un relevo. postas = [1 => user_id|0, ..., N => ...], parciales = [pos => tiempo de la posta].
// Los nadadores deben estar convocados.
function guardar_relevo(PDO $pdo, int $competicion_id, ?int $relevo_id, array $data): int
{
    $prueba = $data['prueba'] ?? '';
    if (!isset(CE_RELEVOS[$prueba])) throw new InvalidArgumentException('Relevo no válido');
    $sexo = $data['sexo'] ?? '';
    if (!isset(CE_RELEVO_SEXOS[$sexo])) throw new InvalidArgumentException('Categoría de relevo no válida');
    $nombre = trim($data['nombre'] ?? '');
    $nombre = $nombre !== '' ? mb_substr($nombre, 0, 60) : null;

    $tiempoTxt = trim($data['tiempo'] ?? '');
    $tiempoSeg = null;
    if ($tiempoTxt !== '') {
        $tiempoSeg = tiempo_a_segundos($tiempoTxt);
        if ($tiempoSeg <= 0) throw new InvalidArgumentException('Formato de tiempo incorrecto. Usa mm:ss.cc');
    }

    $convocados = [];
    foreach (listar_convocados($pdo, $competicion_id) as $n) $convocados[(int)$n['id']] = $n;
    $postas = []; $parciales = [];
    $cuenta = ['M' => 0, 'F' => 0];
    $numPostas = relevo_num_postas($prueba);
    for ($pos = 1; $pos <= $numPostas; $pos++) {
        $uid = (int)($data['postas'][$pos] ?? 0);
        if (!$uid) continue;
        if (!isset($convocados[$uid])) throw new InvalidArgumentException('Solo puedes poner nadadores convocados');
        if (in_array($uid, $postas, true)) throw new InvalidArgumentException('Un nadador no puede nadar dos postas');
        $sx = $convocados[$uid]['sexo'];
        if ($sexo !== 'X' && $sx !== $sexo) {
            throw new InvalidArgumentException($convocados[$uid]['nombre'] . ' no puede nadar un relevo ' . mb_strtolower(CE_RELEVO_SEXOS[$sexo]));
        }
        $cuenta[$sx] = ($cuenta[$sx] ?? 0) + 1;
        $postas[$pos] = $uid;
        $pTxt = trim($data['parciales'][$pos] ?? '');
        if ($pTxt !== '') {
            $pSeg = tiempo_a_segundos($pTxt);
            if ($pSeg <= 0) throw new InvalidArgumentException("Tiempo de la posta $pos incorrecto. Usa mm:ss.cc o ss.cc");
            $parciales[$pos] = segundos_a_tiempo($pSeg);
        }
    }
    $mitad = intdiv($numPostas, 2);
    if ($sexo === 'X' && ($cuenta['M'] > $mitad || $cuenta['F'] > $mitad)) {
        throw new InvalidArgumentException("Un relevo mixto lleva $mitad chicos y $mitad chicas");
    }

    $pdo->beginTransaction();
    try {
        if ($relevo_id) {
            $pdo->prepare('UPDATE competicion_entrenador_relevos SET prueba = ?, sexo = ?, nombre = ?, tiempo = ?, tiempo_seg = ? WHERE id = ? AND competicion_id = ?')
                ->execute([$prueba, $sexo, $nombre, $tiempoTxt !== '' ? $tiempoTxt : null, $tiempoSeg, $relevo_id, $competicion_id]);
            $pdo->prepare('DELETE FROM competicion_entrenador_relevo_nadadores WHERE relevo_id = ?')->execute([$relevo_id]);
        } else {
            $pdo->prepare('INSERT INTO competicion_entrenador_relevos (competicion_id, prueba, sexo, nombre, tiempo, tiempo_seg) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$competicion_id, $prueba, $sexo, $nombre, $tiempoTxt !== '' ? $tiempoTxt : null, $tiempoSeg]);
            $relevo_id = (int)$pdo->lastInsertId();
        }
        $ins = $pdo->prepare('INSERT INTO competicion_entrenador_relevo_nadadores (relevo_id, posicion, user_id, parcial) VALUES (?, ?, ?, ?)');
        foreach ($postas as $pos => $uid) $ins->execute([$relevo_id, $pos, $uid, $parciales[$pos] ?? null]);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    return $relevo_id;
}

// Guarda solo el resultado: tiempo final y tiempo de cada posta ($parciales: [user_id => texto]). Vacío = borrar.
function guardar_resultado_relevo(PDO $pdo, int $competicion_id, int $relevo_id, string $tiempo, array $parciales): void
{
    $relevo = obtener_relevo($pdo, $relevo_id);
    if (!$relevo || (int)$relevo['competicion_id'] !== $competicion_id) throw new InvalidArgumentException('Relevo no encontrado');
    $seg = ce_leer_tiempo($tiempo, 'Tiempo final');
    $segs = [];
    foreach ($parciales as $uid => $txt) $segs[(int)$uid] = ce_leer_tiempo((string)$txt, 'Tiempo de posta');

    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE competicion_entrenador_relevos SET tiempo = ?, tiempo_seg = ? WHERE id = ?')
            ->execute([$seg !== null ? segundos_a_tiempo($seg) : null, $seg, $relevo_id]);
        $upd = $pdo->prepare('UPDATE competicion_entrenador_relevo_nadadores SET parcial = ? WHERE relevo_id = ? AND user_id = ?');
        foreach ($segs as $uid => $s) $upd->execute([$s !== null ? segundos_a_tiempo($s) : null, $relevo_id, $uid]);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

function eliminar_relevo(PDO $pdo, int $competicion_id, int $relevo_id): void
{
    $pdo->prepare('DELETE FROM competicion_entrenador_relevos WHERE id = ? AND competicion_id = ?')
        ->execute([$relevo_id, $competicion_id]);
}

// Tiempo estimado del relevo sumando la mejor marca de cada posta en la piscina de la competición.
// Devuelve ['total' => float|null, 'postas' => [pos => seg|null]]. total = null si falta alguna.
function estimar_relevo(PDO $pdo, array $comp, array $relevo): array
{
    $out = ['total' => 0.0, 'postas' => []];
    for ($pos = 1, $n = relevo_num_postas($relevo['prueba']); $pos <= $n; $pos++) {
        $p = $relevo['postas'][$pos] ?? null;
        $seg = null;
        if ($p) {
            $prueba = relevo_prueba_posta($relevo['prueba'], $pos);
            $seg = ce_mejores_marcas($pdo, (int)$p['id'], $comp)[$prueba][$comp['piscina']]['seg'] ?? null;
        }
        $out['postas'][$pos] = $seg;
        if ($seg === null) $out['total'] = null;
        elseif ($out['total'] !== null) $out['total'] += $seg;
    }
    return $out;
}

// ─── Objetivos y comentarios por prueba ──────────────────────────────────────

const CE_OBJETIVO_ESTADOS = ['' => 'Automático', 'conseguido' => 'Conseguido', 'no_conseguido' => 'No conseguido'];

// Segundos de un tiempo escrito a mano (null si está vacío); formato estricto mm:ss.cc o ss.cc.
function ce_leer_tiempo(string $txt, string $campo): ?float
{
    $txt = str_replace(',', '.', trim($txt));
    if ($txt === '') return null;
    $seg = preg_match('/^(\d{1,2}:[0-5]?\d|\d{1,3})(\.\d{1,2})?$/', $txt) ? round(tiempo_a_segundos($txt), 2) : 0;
    if ($seg <= 0) throw new InvalidArgumentException("$campo incorrecto. Usa mm:ss.cc o ss.cc");
    return $seg;
}

// Valida el objetivo de un formulario: ['objetivo', 'tiempo', 'seg', 'estado'] (null lo que quede vacío).
function ce_datos_objetivo(array $d): array
{
    $texto = trim((string)($d['objetivo'] ?? ''));
    $tiempo = (string)($d['objetivo_tiempo'] ?? '');
    $estado = (string)($d['objetivo_estado'] ?? '');
    if (mb_strlen($texto) > 255) throw new InvalidArgumentException('El objetivo no puede pasar de 255 caracteres');
    $seg = ce_leer_tiempo($tiempo, 'Tiempo objetivo');
    if (!isset(CE_OBJETIVO_ESTADOS[$estado])) throw new InvalidArgumentException('Estado de objetivo no válido');
    $vacio = $texto === '' && $seg === null;
    return [
        'objetivo' => $texto !== '' ? $texto : null,
        'tiempo' => $seg !== null ? segundos_a_tiempo($seg) : null,
        'seg' => $seg,
        'estado' => $vacio || $estado === '' ? null : $estado,
    ];
}

function obtener_inscripcion(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM competicion_entrenador_pruebas WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

function guardar_objetivo_prueba(PDO $pdo, int $inscripcion_id, array $obj): void
{
    $pdo->prepare('UPDATE competicion_entrenador_pruebas SET objetivo = ?, objetivo_tiempo = ?, objetivo_seg = ?, objetivo_estado = ? WHERE id = ?')
        ->execute([$obj['objetivo'], $obj['tiempo'], $obj['seg'], $obj['estado'], $inscripcion_id]);
}

// Mejor tiempo por "user|prueba" de una competición; manda la piscina de la competición.
function ce_mejores_resultados(array $tiempos, string $piscina): array
{
    $out = [];
    foreach ($tiempos as $t) {
        $k = $t['user_id'] . '|' . $t['prueba'];
        $clave = fn($x) => [$x['piscina'] === $piscina ? 0 : 1, (float)$x['tiempo_seg']];
        if (!isset($out[$k]) || $clave($t) < $clave($out[$k])) $out[$k] = $t;
    }
    return $out;
}

// null (sin objetivo) | pendiente | conseguido | no_conseguido. Lo marcado a mano siempre manda.
function ce_estado_objetivo(array $comp, array $fila, ?array $resultado): ?string
{
    if ($fila['objetivo'] === null && $fila['objetivo_seg'] === null) return null;
    if ($fila['objetivo_estado'] !== null) return $fila['objetivo_estado'];
    if ($fila['objetivo_seg'] === null || !$resultado || $resultado['piscina'] !== $comp['piscina']) return 'pendiente';
    return round((float)$resultado['tiempo_seg'], 2) <= (float)$fila['objetivo_seg'] ? 'conseguido' : 'no_conseguido';
}

function render_ce_objetivo_badge(?string $estado): string
{
    return match ($estado) {
        'conseguido' => '<span class="ce-badge ce-badge--ok"><i class="bi bi-check-lg"></i> Conseguido</span>',
        'no_conseguido' => '<span class="ce-badge ce-badge--none">No conseguido</span>',
        'pendiente' => '<span class="ce-badge ce-badge--lejos">Pendiente</span>',
        default => '',
    };
}

// Texto del objetivo en HTML ya escapado, con su estado.
function render_ce_objetivo(array $fila, ?string $estado): string
{
    if ($estado === null) return '';
    $partes = [];
    if ($fila['objetivo'] !== null) $partes[] = e($fila['objetivo']);
    if ($fila['objetivo_tiempo'] !== null) $partes[] = '<strong>' . e($fila['objetivo_tiempo']) . '</strong>';
    return '<i class="bi bi-bullseye"></i> Objetivo: ' . implode(' · ', $partes) . ' ' . render_ce_objetivo_badge($estado);
}

// Diferencia del resultado con la marca de inscripción (solo si son de la misma piscina).
function render_ce_diff(array $fila, array $resultado): string
{
    if (!$fila['marca_seg'] || $resultado['piscina'] !== $fila['marca_piscina']) return '';
    $d = (float)$resultado['tiempo_seg'] - (float)$fila['marca_seg'];
    return '<span class="ce-diff ' . ($d < 0 ? 'ce-diff--mejor' : 'ce-diff--peor') . '">' . ($d < 0 ? '−' : '+') . number_format(abs($d), 2, ',', '') . '</span>';
}

// [inscripcion_id => comentarios] de las inscripciones indicadas.
function listar_comentarios_pruebas(PDO $pdo, array $inscripcion_ids): array
{
    if (!$inscripcion_ids) return [];
    $stmt = $pdo->prepare('
        SELECT c.*, u.nombre AS autor_nombre
        FROM competicion_entrenador_prueba_comentarios c
        JOIN users u ON u.id = c.user_id
        WHERE c.inscripcion_id IN (' . implode(',', array_fill(0, count($inscripcion_ids), '?')) . ')
        ORDER BY c.created_at, c.id
    ');
    $stmt->execute(array_values($inscripcion_ids));
    $out = [];
    foreach ($stmt->fetchAll() as $c) $out[(int)$c['inscripcion_id']][] = $c;
    return $out;
}

function agregar_comentario_prueba(PDO $pdo, int $inscripcion_id, int $user_id, string $contenido): void
{
    $contenido = trim($contenido);
    if ($contenido === '') throw new InvalidArgumentException('Comentario vacío');
    if (mb_strlen($contenido) > 2000) throw new InvalidArgumentException('El comentario no puede pasar de 2000 caracteres');
    $pdo->prepare('INSERT INTO competicion_entrenador_prueba_comentarios (inscripcion_id, user_id, contenido) VALUES (?, ?, ?)')
        ->execute([$inscripcion_id, $user_id, $contenido]);
}

// Hilo de una prueba con su formulario ($campos: inputs ocultos, $action: URL destino).
// $vistoHasta: último comentario leído, para marcar los «Nuevo»; null = nada nuevo.
function render_ce_hilo(array $comentarios, string $action, array $campos, ?int $vistoHasta = null, bool $readonly = false): void
{
    foreach ($comentarios as $c): ?>
  <div class="ce-comentario">
    <div class="text-sm"><strong><?= e($c['autor_nombre']) ?></strong> <span class="text-muted">· <?= date('d/m/Y H:i', strtotime($c['created_at'])) ?></span><?php if ($vistoHasta !== null && (int)$c['id'] > $vistoHasta && (int)$c['user_id'] !== (int)current_user()['id']): ?> <span class="badge badge-blue">Nuevo</span><?php endif; ?></div>
    <div class="ce-comentario__texto"><?= e($c['contenido']) ?></div>
  </div>
<?php endforeach;
    if (!$readonly): ?>
  <form method="POST" action="<?= e($action) ?>" class="ce-comentar">
    <?= csrf_field() ?>
    <?php foreach ($campos as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e((string)$v) ?>"><?php endforeach; ?>
    <textarea name="contenido" class="form-control" rows="2" maxlength="2000" placeholder="Escribe un comentario…" aria-label="Comentario" required></textarea>
    <button type="submit" class="btn btn-gray btn-sm">Comentar</button>
  </form>
<?php endif;
}

// ─── Vista del nadador ───────────────────────────────────────────────────────

// Competiciones a las que está convocado el socio, con sus pruebas y relevos.
function listar_convocatorias_socio(PDO $pdo, int $user_id): array
{
    $stmt = $pdo->prepare('
        SELECT c.*
        FROM competicion_entrenador_convocados v
        JOIN competicion_entrenador c ON c.id = v.competicion_id
        WHERE v.user_id = ? AND c.convocatoria_publicada_at IS NOT NULL
        ORDER BY c.fecha DESC, c.id DESC
    ');
    $stmt->execute([$user_id]);
    $comps = $stmt->fetchAll();
    if (!$comps) return [];

    $stmt = $pdo->prepare('SELECT * FROM competicion_entrenador_pruebas WHERE user_id = ? ORDER BY id');
    $stmt->execute([$user_id]);
    $pruebas = [];
    foreach ($stmt->fetchAll() as $p) $pruebas[(int)$p['competicion_id']][] = $p;

    $stmt = $pdo->prepare('
        SELECT r.*, rn.posicion, rn.parcial
        FROM competicion_entrenador_relevo_nadadores rn
        JOIN competicion_entrenador_relevos r ON r.id = rn.relevo_id
        WHERE rn.user_id = ?
    ');
    $stmt->execute([$user_id]);
    $relevos = [];
    foreach ($stmt->fetchAll() as $r) $relevos[(int)$r['competicion_id']][] = $r;

    foreach ($comps as &$c) {
        $lista = $pruebas[(int)$c['id']] ?? [];
        usort($lista, fn($a, $b) => array_search($a['prueba'], CE_PRUEBAS, true) <=> array_search($b['prueba'], CE_PRUEBAS, true));
        $c['pruebas'] = $lista;
        $c['relevos'] = $relevos[(int)$c['id']] ?? [];
    }
    return $comps;
}
