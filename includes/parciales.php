<?php
/**
 * Coeficientes de parciales para la calculadora (config clave 'parciales_coef').
 *
 * Cada prueba guarda el % del tiempo final que corresponde a cada parcial:
 *   50m  → 2 parciales de 25m
 *   100m → 4 parciales de 25m
 *   200m → 4 parciales de 50m
 * Iguales para masculino y femenino. Se pueden importar de World Aquatics
 * (media de finales y semifinales) y editar a mano en /admin/config.
 */

const PARCIALES_PRUEBAS = [
    '50L', '50E', '50B', '50M',
    '100L', '100E', '100B', '100M', '100X',
    '200L', '200E', '200B', '200M', '200X',
];

const WA_API = 'https://api.worldaquatics.com/fina';

/** Nº de parciales y metros por parcial de una prueba. */
function parciales_forma(string $prueba): array
{
    $dist = (int)$prueba;
    return match ($dist) {
        50      => ['n' => 2, 'tramo' => 25],
        100     => ['n' => 4, 'tramo' => 25],
        default => ['n' => 4, 'tramo' => 50],
    };
}

/** Valores por defecto: 50m del club; 100/200 = Mundial piscina corta 2024. */
function parciales_defaults(): array
{
    return [
        '50L'  => [0.478, 0.522],
        '50E'  => [0.488, 0.512],
        '50B'  => [0.465, 0.535],
        '50M'  => [0.465, 0.535],
        '100L' => [0.228, 0.252, 0.261, 0.259],
        '100E' => [0.233, 0.249, 0.259, 0.259],
        '100B' => [0.214, 0.254, 0.262, 0.270],
        '100M' => [0.213, 0.252, 0.263, 0.272],
        '100X' => [0.203, 0.249, 0.297, 0.251],
        '200L' => [0.234, 0.252, 0.256, 0.258],
        '200E' => [0.234, 0.254, 0.257, 0.255],
        '200B' => [0.226, 0.253, 0.258, 0.263],
        '200M' => [0.224, 0.252, 0.259, 0.265],
        '200X' => [0.216, 0.251, 0.291, 0.242],
    ];
}

/** Coeficientes vigentes (BD sobre defaults). */
function parciales_coef(PDO $pdo): array
{
    $coef = parciales_defaults();
    $raw  = $pdo->query("SELECT valor FROM config WHERE clave='parciales_coef' LIMIT 1")->fetchColumn();
    $db   = $raw ? (json_decode($raw, true) ?: []) : [];
    foreach (PARCIALES_PRUEBAS as $p) {
        if (isset($db[$p]) && is_array($db[$p]) && count($db[$p]) === parciales_forma($p)['n']) {
            $coef[$p] = array_map('floatval', $db[$p]);
        }
    }
    return $coef;
}

/**
 * Valida y normaliza (suma = 1) los coeficientes enviados desde el formulario.
 * Devuelve [coef, errores].
 */
function parciales_validar(array $input): array
{
    $coef = [];
    $errores = [];
    foreach (PARCIALES_PRUEBAS as $p) {
        $n = parciales_forma($p)['n'];
        $vals = [];
        for ($i = 0; $i < $n; $i++) {
            $v = str_replace(',', '.', trim((string)($input[$p][$i] ?? '')));
            if (!is_numeric($v) || (float)$v <= 0 || (float)$v >= 1) {
                $errores[] = format_prueba($p) . ': P' . ($i + 1) . ' no es válido.';
                continue 2;
            }
            $vals[] = (float)$v;
        }
        $suma = array_sum($vals);
        if (abs($suma - 1) > 0.02) {
            $errores[] = format_prueba($p) . ': los parciales suman ' . round($suma, 3) . ' (deben sumar 1).';
            continue;
        }
        $coef[$p] = array_map(fn($v) => round($v / $suma, 4), $vals);
    }
    return [$coef, $errores];
}

// ── World Aquatics ───────────────────────────────────────────────────────────

/** GET JSON de la API de World Aquatics con reintentos (da 502/504 a menudo). */
function wa_get(string $path): ?array
{
    for ($intento = 0; $intento < 4; $intento++) {
        if ($intento > 0) sleep(2);
        $ch = curl_init(WA_API . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 45,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; club-natacion)',
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code === 200 && $body) {
            $json = json_decode($body, true);
            if (is_array($json)) return $json;
        }
    }
    return null;
}

/** Campeonatos de natación de World Aquatics, más recientes primero. */
function wa_competiciones(int $limite = 30): ?array
{
    $hasta = urlencode(date('Y-m-d') . 'T00:00:00+00:00');
    $json = wa_get("/competitions?pageSize={$limite}&disciplines=SW&group=FINA&sort=dateFrom,desc&venueDateTo={$hasta}");
    if (!$json) return null;
    $out = [];
    foreach ($json['content'] ?? [] as $c) {
        if (stripos($c['name'] ?? '', 'masters') !== false) continue;
        $out[] = [
            'id'     => (int)$c['id'],
            'nombre' => $c['name'],
            'fecha'  => substr($c['dateFrom'] ?? '', 0, 10),
            'corta'  => stripos($c['name'] ?? '', '25m') !== false,
        ];
    }
    return $out;
}

/** Pruebas individuales de 50/100/200 de un campeonato → [{id, nombre, prueba}]. */
function wa_pruebas(int $compId): ?array
{
    $json = wa_get("/competitions/{$compId}/events");
    if (!$json) return null;
    $estilos = ['Freestyle' => 'L', 'Backstroke' => 'E', 'Breaststroke' => 'B', 'Butterfly' => 'M', 'Medley' => 'X'];
    $out = [];
    foreach ($json['Sports'] ?? [] as $s) {
        if (($s['Code'] ?? '') !== 'SW') continue;
        foreach ($s['DisciplineList'] ?? [] as $d) {
            if (!preg_match("/^(Men|Women)'s (50|100|200)m (\w+)$/", $d['DisciplineName'] ?? '', $m)) continue;
            $prueba = $m[2] . ($estilos[$m[3]] ?? '?');
            if (!in_array($prueba, PARCIALES_PRUEBAS, true)) continue;
            $out[] = ['id' => $d['Id'], 'nombre' => $d['DisciplineName'], 'prueba' => $prueba];
        }
    }
    return $out;
}

function wa_segundos(string $t): float
{
    $t = trim($t);
    if (str_contains($t, ':')) {
        [$m, $s] = explode(':', $t, 2);
        return (int)$m * 60 + (float)$s;
    }
    return (float)$t;
}

/**
 * Parciales de finales y semifinales de una prueba, como fracción del tiempo final.
 * Solo cuentan los nadadores con parciales completos al detalle necesario
 * (en piscina larga no hay parciales de 25m, así que 50 y 100 no salen).
 * Devuelve la lista de muestras o null si la API falla.
 */
function wa_muestras(string $eventId, string $prueba): ?array
{
    if (!preg_match('/^[0-9a-f-]{36}$/i', $eventId)) return null;
    $json = wa_get('/events/' . $eventId);
    if (!$json) return null;
    ['n' => $n] = parciales_forma($prueba);
    $muestras = [];
    foreach ($json['Heats'] ?? [] as $h) {
        if (!preg_match('/^(Final|Semi)/i', $h['Name'] ?? '')) continue;
        foreach ($h['Results'] ?? [] as $r) {
            $splits = $r['Splits'] ?? [];
            if (!$splits || empty($r['Time'])) continue;
            $diffs = array_map(fn($s) => wa_segundos((string)($s['DifferentialTime'] ?? '0')), $splits);
            $total = wa_segundos((string)$r['Time']);
            if ($total <= 0 || count($diffs) % $n !== 0) continue;
            $paso = intdiv(count($diffs), $n);
            $partes = [];
            for ($i = 0; $i < $n; $i++) {
                $partes[] = array_sum(array_slice($diffs, $i * $paso, $paso));
            }
            if (abs(array_sum($partes) - $total) > 0.05) continue;
            $muestras[] = array_map(fn($p) => round($p / $total, 5), $partes);
        }
    }
    return $muestras;
}
