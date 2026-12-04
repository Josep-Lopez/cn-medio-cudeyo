<?php
/**
 * API JSON para importar parciales desde World Aquatics (lo usa /admin/config).
 *   ?accion=competiciones           → campeonatos recientes
 *   ?accion=pruebas&comp=ID         → pruebas 50/100/200 individuales del campeonato
 *   ?accion=muestras&id=GUID&prueba=50L → parciales (fracciones) de finales y semis
 * Una llamada por prueba para no chocar con el timeout de PHP/Apache.
 */
require_once dirname(__DIR__, 2) . '/config/db.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/parciales.php';

require_admin_area(['director_tecnico']);
session_write_close(); // no bloquear otras peticiones mientras espera a la API
set_time_limit(240);
header('Content-Type: application/json; charset=utf-8');

function responder(?array $data): never
{
    if ($data === null) {
        http_response_code(502);
        echo json_encode(['error' => 'World Aquatics no responde. Inténtalo de nuevo en un rato.']);
    } else {
        echo json_encode($data);
    }
    exit;
}

$accion = $_GET['accion'] ?? '';

if ($accion === 'competiciones') {
    $comps = wa_competiciones();
    responder($comps === null ? null : ['competiciones' => $comps]);
}

if ($accion === 'pruebas') {
    $pruebas = wa_pruebas((int)($_GET['comp'] ?? 0));
    responder($pruebas === null ? null : ['pruebas' => $pruebas]);
}

if ($accion === 'muestras') {
    $prueba = $_GET['prueba'] ?? '';
    $id     = (string)($_GET['id'] ?? '');
    if (!in_array($prueba, PARCIALES_PRUEBAS, true) || !preg_match('/^[0-9a-f-]{36}$/i', $id)) {
        http_response_code(400);
        responder(['error' => 'Prueba no válida']);
    }
    $muestras = wa_muestras($id, $prueba);
    responder($muestras === null ? null : ['prueba' => $prueba, 'muestras' => $muestras]);
}

http_response_code(400);
responder(['error' => 'Acción no válida']);
