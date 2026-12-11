<?php
/**
 * api/index.php — v2.0
 * Router REST unificado (trabajadores + visitantes)
 *
 * VISITANTES:
 *   GET  /api/visitantes              — listado con búsqueda
 *   GET  /api/visitantes/buscar?q=   — autocomplete (≥2 chars)
 *   GET  /api/visitantes/{id}         — detalle + estado comedor hoy
 *   POST /api/visitantes              — crear visitante
 *   POST /api/visitantes/evento       — registrar evento a visitante existente
 *   POST /api/visitantes/crear-y-registrar — nuevo visitante + evento en 1 paso
 *   PUT  /api/visitantes/{id}         — editar
 *   GET  /api/visitantes/{id}/historial
 */

require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/core/Database.php';
require_once dirname(__DIR__) . '/core/Response.php';
require_once dirname(__DIR__) . '/models/EventoPersonal.php';
require_once dirname(__DIR__) . '/models/Visitante.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

$resource = $_GET['action'] ?? '';
$subRes   = $_GET['sub'] ?? '';
$subSub   = $_GET['sub2'] ?? '';
$id       = is_numeric($subRes) ? (int)$subRes : null;

$method   = $_SERVER['REQUEST_METHOD'];
$body     = json_decode(file_get_contents('php://input'), true) ?? [];

function qp(string $k, mixed $d = null): mixed {
    return isset($_GET[$k]) && $_GET[$k] !== '' ? $_GET[$k] : $d;
}

// ═══════════════════════════════════════════════════════════════
//  POST /api/scan   (trabajador o visitante por QR)
// ═══════════════════════════════════════════════════════════════
if ($resource === 'scan' && $method === 'POST') {
    $qr     = trim($body['qr'] ?? '');
    $modulo = $body['modulo'] ?? 'auto';

    if ($qr === '') Response::error('QR vacío');

    // 1. Limpiamos el texto para verificar si es un DNI (Solo números)
    $dni  = preg_replace('/\D/', '', $qr);
    $trab = null;

    // Si tiene longitud potencial de DNI (7 u 8 dígitos), buscamos primero en trabajadores
    if (strlen($dni) >= 7 && strlen($dni) <= 8) {
        $trab = Database::fetchOne(
            "SELECT t.*, a.nombre_area FROM trabajadores t
             JOIN areas a ON a.id_area = t.id_area
             WHERE t.dni = ? AND t.activo = 1",
            [$dni]
        );
    }

    // ── CASO A: SI ES TRABAJADOR (Prioridad Absoluta) ─────────────────────────
    if ($trab) {
        $id_t = (int)$trab['id_trabajador'];

        if ($modulo === 'comedor') {
            $tipo   = EventoPersonal::detectarComida();
            $result = EventoPersonal::registrar($id_t, $tipo);
        } elseif ($modulo === 'laboral') {
            $tipo = EventoPersonal::siguienteEventoLaboral($id_t);
            if (!$tipo) Response::conflict('Jornada laboral ya completada hoy.');
            $result = EventoPersonal::registrar($id_t, $tipo);
        } else {
            // ── MÓDULO AUTOMÁTICO INTELIGENTE (Prioridad Asistencia + Cooldown) ──
            $siguienteLaboral = EventoPersonal::siguienteEventoLaboral($id_t);

            // Si el sistema determina que el siguiente paso lógico es marcar su SALIDA definitiva:
            if ($siguienteLaboral === 'SALIDA_TRABAJO') {
                
                // ⚠️ BLINDAJE DE TIEMPO: Validamos si el REGRESO_BREAK ocurrió hace menos de 5 minutos
                // para evitar un doble escaneo accidental con el almuerzo.
                $antiduplicado = Database::fetchOne(
                    "SELECT fecha_hora FROM eventos_personal
                     WHERE id_trabajador = ? AND DATE(fecha_hora) = ? AND tipo_evento = 'REGRESO_BREAK'
                       AND fecha_hora >= NOW() - INTERVAL 5 MINUTE
                     ORDER BY fecha_hora DESC LIMIT 1",
                    [$id_t, date('Y-m-d')]
                );

                if ($antiduplicado) {
                    Response::conflict('⚠️ ¡Escaneo rápido! Acabas de registrar tu Retorno de Break hace menos de 5 minutos. Espera un momento para marcar tu salida.');
                }

                // Si ya pasaron los 5 minutos reglamentarios, forzamos el registro de la Salida de Trabajo
                $tipo   = 'SALIDA_TRABAJO';
                $result = EventoPersonal::registrar($id_t, $tipo);
                
            } else {
                // Si no le toca marcar salida definitiva, procedemos con el flujo normal de comida
                $tipoComedor = EventoPersonal::detectarComida();
                $yaComedor   = Database::fetchOne(
                    "SELECT 1 FROM eventos_personal
                     WHERE id_trabajador=? AND DATE(fecha_hora)=? AND tipo_evento=?",
                    [$id_t, date('Y-m-d'), $tipoComedor]
                );

                if (!$yaComedor) {
                    $tipo   = $tipoComedor;
                    $result = EventoPersonal::registrar($id_t, $tipo);
                } else {
                    if (!$siguienteLaboral) {
                        Response::conflict('Jornada laboral ya completada y comedor ya registrado.');
                    }
                    $tipo   = $siguienteLaboral;
                    $result = EventoPersonal::registrar($id_t, $tipo);
                }
            }
        }

        if (!$result['ok']) Response::conflict($result['error']);

        $horas = null;
        if ($result['tipo'] === 'SALIDA_TRABAJO') {
            $horas = EventoPersonal::calcularHoras($id_t, date('Y-m-d'));
        }

        Response::success([
            'persona'       => $trab['nombre_completo'],
            'tipo'          => 'trabajador',
            'dni'           => $trab['dni'],
            'area'          => $trab['nombre_area'],
            'cargo'         => $trab['cargo'],
            'empresa'       => $trab['empresa'],
            'evento'        => $result['label'],
            'tipo_raw'      => $result['tipo'],
            'hora'          => $result['hora'],
            'horas_resumen' => $horas,
        ], '✅ ' . $result['label'] . ' registrado');
    }

    // ── CASO B: SI NO ES TRABAJADOR, EVALUAMOS SI ES VISITANTE (ID corto 1-6 dígitos) ──
    if (preg_match('/^\d{1,6}$/', $qr)) {
        $vis = Visitante::getPorId((int)$qr);
        if (!$vis) Response::notFound('Visitante no encontrado (ID: ' . (int)$qr . ')');

        $tipo   = EventoPersonal::detectarComida();
        $result = Visitante::registrarEvento((int)$qr, $tipo, 'QR');

        if (!$result['ok']) Response::conflict($result['error']);

        Response::success([
            'persona'      => $vis['nombre'],
            'tipo'         => 'visitante',
            'empresa'      => $vis['empresa'],
            'evento'       => $result['label'],
            'tipo_raw'     => $result['tipo'],
            'hora'         => $result['hora'],
            'tuvo_desayuno'=> (bool)$vis['tuvo_desayuno'],
            'tuvo_almuerzo'=> (bool)$vis['tuvo_almuerzo'],
            'tuvo_cena'    => (bool)$vis['tuvo_cena'],
        ], '✅ ' . $result['label'] . ' registrado');
    }

    // Fallback si no cumple ninguna condición
    Response::notFound("Código QR no reconocido o persona no registrada");
}

// ═══════════════════════════════════════════════════════════════
//  GET /api/dashboard
// ═══════════════════════════════════════════════════════════════
if ($resource === 'dashboard' && $method === 'GET') {
    $fecha = qp('fecha', date('Y-m-d'));

    // 1. Contadores del comedor para Trabajadores (eventos_personal)
    $comidaTrab = Database::fetchOne(
        "SELECT 
            SUM(CASE WHEN tipo_evento = 'DESAYUNO' THEN 1 ELSE 0 END) as desayunos,
            SUM(CASE WHEN tipo_evento = 'ALMUERZO' THEN 1 ELSE 0 END) as almuerzos,
            SUM(CASE WHEN tipo_evento = 'CENA' THEN 1 ELSE 0 END) as cenas
         FROM eventos_personal 
         WHERE DATE(fecha_hora) = ?", [$fecha]
    ) ?: ['desayunos' => 0, 'almuerzos' => 0, 'cenas' => 0];

    // 2. Contadores del comedor para Visitantes (consumo_visitantes)
    $comidaVis = Database::fetchOne(
        "SELECT 
            SUM(CASE WHEN tipo_comida = 'DESAYUNO' THEN 1 ELSE 0 END) as desayunos,
            SUM(CASE WHEN tipo_comida = 'ALMUERZO' THEN 1 ELSE 0 END) as almuerzos,
            SUM(CASE WHEN tipo_comida = 'CENA' THEN 1 ELSE 0 END) as cenas
         FROM consumo_visitantes 
         WHERE DATE(fecha_hora) = ?", [$fecha]
    ) ?: ['desayunos' => 0, 'almuerzos' => 0, 'cenas' => 0];

    // 3. Contadores de asistencia laboral (Trabajadores)
    $laboral = Database::fetchOne(
        "SELECT 
            SUM(CASE WHEN tipo_evento = 'INGRESO' THEN 1 ELSE 0 END) as ingresos,
            SUM(CASE WHEN tipo_evento = 'SALIDA_TRABAJO' THEN 1 ELSE 0 END) as salidas
         FROM eventos_personal 
         WHERE DATE(fecha_hora) = ?", [$fecha]
    ) ?: ['ingresos' => 0, 'salidas' => 0];

    // 4. Totales de personas únicas hoy
    $totalTrab = Database::fetchOne("SELECT COUNT(DISTINCT id_trabajador) as total FROM eventos_personal WHERE DATE(fecha_hora) = ?", [$fecha])['total'] ?? 0;
    $totalVis  = Database::fetchOne("SELECT COUNT(DISTINCT id_visitante) as total FROM consumo_visitantes WHERE DATE(fecha_hora) = ?", [$fecha])['total'] ?? 0;

    // 5. Feed: últimas marcaciones de Trabajadores (Sin ep.tipo_persona)
    $ultimasTrab = Database::fetchAll(
        "SELECT ep.fecha_hora, ep.tipo_evento, 'TRABAJADOR' AS tipo_persona,
                t.nombre_completo AS nombre, t.dni, a.nombre_area AS area
         FROM eventos_personal ep
         JOIN trabajadores t ON t.id_trabajador = ep.id_trabajador
         JOIN areas a ON a.id_area = t.id_area
         WHERE DATE(ep.fecha_hora) = ?
         ORDER BY ep.fecha_hora DESC LIMIT 20",
        [$fecha]
    );

    // 6. Feed: últimos consumos de Visitantes (De su tabla real consumo_visitantes)
    $ultimasVis = Database::fetchAll(
        "SELECT cv.fecha_hora, cv.tipo_comida AS tipo_evento, 'VISITANTE' AS tipo_persona,
                v.nombre, v.empresa AS area, '' AS dni
         FROM consumo_visitantes cv
         JOIN visitantes v ON v.id_visitante = cv.id_visitante
         WHERE DATE(cv.fecha_hora) = ?
         ORDER BY cv.fecha_hora DESC LIMIT 20",
        [$fecha]
    );

    // Unificar y ordenar combinados de más reciente a más antiguo
    $ultimas = array_merge($ultimasTrab, $ultimasVis);
    usort($ultimas, fn($a, $b) => strcmp($b['fecha_hora'], $a['fecha_hora']));
    $ultimas = array_slice($ultimas, 0, 30);

    // Retornamos la respuesta con la estructura exacta que tu JS espera recibir
    Response::success([
        'fecha'                   => $fecha,
        'desayunos'               => (int)$comidaTrab['desayunos'] + (int)$comidaVis['desayunos'],
        'almuerzos'               => (int)$comidaTrab['almuerzos'] + (int)$comidaVis['almuerzos'],
        'cenas'                   => (int)$comidaTrab['cenas'] + (int)$comidaVis['cenas'],
        'desayunos_trabajadores'  => (int)$comidaTrab['desayunos'],
        'desayunos_visitantes'    => (int)$comidaVis['desayunos'],
        'almuerzos_trabajadores'  => (int)$comidaTrab['almuerzos'],
        'almuerzos_visitantes'    => (int)$comidaVis['almuerzos'],
        'cenas_trabajadores'      => (int)$comidaTrab['cenas'],
        'cenas_visitantes'        => (int)$comidaVis['cenas'],
        'ingresos_laborales'      => (int)$laboral['ingresos'],
        'salidas_laborales'       => (int)$laboral['salidas'],
        'total_trabajadores'      => (int)$totalTrab,
        'total_visitantes'        => (int)$totalVis,
        'ultimas_marcaciones'     => $ultimas,
    ]);
}

// ═══════════════════════════════════════════════════════════════
//  VISITANTES — todas las rutas
// ═══════════════════════════════════════════════════════════════
if ($resource === 'visitantes') {

    // ── 1. GET /api/visitantes/buscar?q=texto — AUTOCOMPLETE (MÓVIL) ──
    if ($subRes === 'buscar' && $method === 'GET') {
        // Captura 'q' o 'search' de forma indistinta para blindar el teclado del celular
        $q = qp('q', qp('search', ''));
        Response::success(Visitante::buscar($q));
    }

    // ── 2. POST /api/visitantes/evento — registrar comedor a visitante existente ──
    if ($subRes === 'evento' && $method === 'POST') {
        $idVis  = (int)($body['id_visitante'] ?? 0);
        $tipo   = strtoupper(trim($body['tipo_evento'] ?? ''));
        $obs    = trim($body['observacion'] ?? '');

        if (!$idVis) Response::error('id_visitante requerido');
        if (!$tipo)  Response::error('tipo_evento requerido');

        $vis = Visitante::getPorId($idVis);
        if (!$vis) Response::notFound('Visitante no encontrado');

        $result = Visitante::registrarEvento($idVis, $tipo, 'MANUAL', $obs);
        if (!$result['ok']) Response::conflict($result['error']);

        Response::success([
            'id_visitante' => $idVis,
            'nombre'       => $vis['nombre'],
            'empresa'      => $vis['empresa'],
            'evento'       => $result['label'],
            'tipo_raw'     => $result['tipo'],
            'hora'         => $result['hora'],
        ], '✅ ' . $result['label'] . ' registrado — ' . $vis['nombre']);
    }

    // ── 3. POST /api/visitantes/crear-y-registrar — nuevo visitante + evento ──
    if ($subRes === 'crear-y-registrar' && $method === 'POST') {
        $nombre  = trim($body['nombre']      ?? '');
        $empresa = trim($body['empresa']     ?? '');
        $tipo    = strtoupper(trim($body['tipo_evento'] ?? ''));
        $obs     = trim($body['observacion'] ?? '');

        if (!$nombre)  Response::error('El nombre es obligatorio');
        if (!$empresa) Response::error('La empresa es obligatoria');
        if (!$tipo)    Response::error('tipo_evento es obligatorio');

        // ⚠️ CORRECCIÓN CRÍTICA: Tu modelo actual de Visitante::crearYRegistrar requiere 
        // 5 parámetros ($nombre, $empresa, $tipoEvento, $dni, $observacion). 
        // Pasamos null en el DNI (porque no existe en tu tabla) para evitar el Fatal Error de PHP.
        $result = Visitante::crearYRegistrar($nombre, $empresa, $tipo, null, $obs);
        if (!$result['ok']) Response::conflict($result['error']);

        Response::success($result, '✅ ' . $result['evento'] . ' registrado exitosamente');
    }

    // ── 4. GET /api/visitantes/{id}/historial ──
    if ($id && $subResLimpio !== 'buscar' && $subSub === 'historial' && $method === 'GET') {
        $vis = Visitante::getPorId($id);
        if (!$vis) Response::notFound('Visitante no encontrado');
        Response::success(Visitante::historialEvento($id));
    }

    // ── 5. GET /api/visitantes/{id} ──
    if ($id && $subResLimpio !== 'buscar' && !$subSub && $method === 'GET') {
        $vis = Visitante::getPorId($id);
        if (!$vis) Response::notFound('Visitante no encontrado');
        Response::success($vis);
    }

    // ── 6. GET /api/visitantes — listado general (Pestaña Visitantes) ──
    if (!$subRes && !$id && $method === 'GET') {
        $q = qp('search', qp('q', ''));
        Response::success(Visitante::listar($q));
    }

    // ── 7. POST /api/visitantes — crear sin evento inmediato ──
    if (!$subRes && !$id && $method === 'POST') {
        if (empty($body['nombre']))  Response::error('Nombre requerido');
        if (empty($body['empresa'])) Response::error('Empresa requerida');
        
        $result = Visitante::crear($body['nombre'], $body['empresa']);
        if (!$result['ok']) Response::error($result['error']);
        
        Response::success(['id_visitante' => $result['id']], 'Visitante creado');
    }

    // ── 8. PUT /api/visitantes/{id} ──
    if ($id && $method === 'PUT') {
        $data = [
            'nombre'  => $body['nombre'] ?? '',
            'empresa' => $body['empresa'] ?? ''
        ];
        
        $result = Visitante::editar($id, $data);
        if (!$result['ok']) Response::error($result['error']);
        Response::success(null, 'Visitante actualizado');
    }
}

// ═══════════════════════════════════════════════════════════════
//  GET /api/comedor  — historial unificado
// ═══════════════════════════════════════════════════════════════
if ($resource === 'comedor' && $method === 'GET') {
    $desde     = qp('desde', date('Y-m-d'));
    $hasta     = qp('hasta', date('Y-m-d'));
    $area      = qp('area');
    $trabId    = qp('trabajador');
    $tipo      = qp('tipo');
    $persona   = qp('persona', 'todos'); // todos | trabajador | visitante

    $rows = [];

    // ── 1. TRABAJADORES (Leen de eventos_personal) ─────────────────
    if ($persona !== 'visitante') {
        $sql = "SELECT
                  ep.id_evento, 
                  ep.fecha_hora, 
                  ep.tipo_evento,
                  'TRABAJADOR' AS tipo_persona,
                  t.nombre_completo AS nombre, 
                  t.dni, 
                  a.nombre_area, 
                  t.empresa, 
                  t.cargo
                FROM eventos_personal ep
                JOIN trabajadores t ON t.id_trabajador = ep.id_trabajador
                JOIN areas a ON a.id_area = t.id_area
                WHERE ep.tipo_evento IN ('DESAYUNO','ALMUERZO','CENA')
                  AND DATE(ep.fecha_hora) BETWEEN ? AND ?";
        
        $p = [$desde, $hasta];
        if ($area)   { $sql .= " AND t.id_area = ?";        $p[] = $area; }
        if ($trabId) { $sql .= " AND ep.id_trabajador = ?"; $p[] = $trabId; }
        if ($tipo)   { $sql .= " AND ep.tipo_evento = ?";   $p[] = $tipo; }
        
        $rows = array_merge($rows, Database::fetchAll($sql . " LIMIT 500", $p));
    }

    // ── 2. VISITANTES (Leen de consumo_visitantes) ─────────────────
    if ($persona !== 'trabajador') {
        // Al usar '' AS dni, cubrimos la ausencia de la columna en la tabla visitantes
        $sql = "SELECT
                  cv.id_consumo AS id_evento, 
                  cv.fecha_hora, 
                  cv.tipo_comida AS tipo_evento,
                  'VISITANTE' AS tipo_persona,
                  v.nombre, 
                  '' AS dni, 
                  'Visitante' AS nombre_area, 
                  v.empresa, 
                  '' AS cargo
                FROM consumo_visitantes cv
                JOIN visitantes v ON v.id_visitante = cv.id_visitante
                WHERE DATE(cv.fecha_hora) BETWEEN ? AND ?";
        
        $p = [$desde, $hasta];
        if ($tipo) { $sql .= " AND cv.tipo_comida = ?"; $p[] = $tipo; }
        
        $rows = array_merge($rows, Database::fetchAll($sql . " LIMIT 500", $p));
    }

    // Ordenación unificada descendente (de más reciente a más antiguo)
    usort($rows, fn($a,$b) => strcmp($b['fecha_hora'], $a['fecha_hora']));

    Response::success(array_slice($rows, 0, 1000));
}


// ═══════════════════════════════════════════════════════════════
//  GET /api/asistencia
// ═══════════════════════════════════════════════════════════════

if ($resource === 'asistencia' && $method === 'GET') {
    $desde  = qp('desde', date('Y-m-d'));
    $hasta  = qp('hasta', date('Y-m-d'));
    $area   = qp('area');
    $trabId = qp('trabajador');

    $p = [$desde, $hasta];
    $filtroTrab = '';
    if ($trabId) { $filtroTrab = ' AND e.id_trabajador = ?'; $p[] = $trabId; }

    $sql = "WITH ing AS (
                SELECT e.id_evento AS id_ingreso, e.id_trabajador, e.fecha_hora AS hora_ingreso, e.observacion,
                       LEAST(
                         COALESCE((SELECT MIN(n.fecha_hora) FROM eventos_personal n
                                   WHERE n.id_trabajador = e.id_trabajador AND n.tipo_evento = 'INGRESO'
                                     AND n.fecha_hora > e.fecha_hora),
                                  e.fecha_hora + INTERVAL 16 HOUR),
                         e.fecha_hora + INTERVAL 16 HOUR) AS limite
                FROM eventos_personal e
                WHERE e.tipo_evento = 'INGRESO'
                  AND e.fecha_hora >= ? AND e.fecha_hora < DATE_ADD(?, INTERVAL 1 DAY) $filtroTrab
            ), sal AS (
                SELECT ing.*,
                       (SELECT s.id_evento FROM eventos_personal s
                        WHERE s.id_trabajador = ing.id_trabajador AND s.tipo_evento = 'SALIDA_TRABAJO'
                          AND s.fecha_hora > ing.hora_ingreso AND s.fecha_hora < ing.limite
                        ORDER BY s.fecha_hora LIMIT 1) AS id_salida_trabajo
                FROM ing
            ), j AS (
                SELECT sal.*, st.fecha_hora AS hora_salida_trabajo,
                       (SELECT b.id_evento FROM eventos_personal b
                        WHERE b.id_trabajador = sal.id_trabajador AND b.tipo_evento = 'SALIDA_BREAK'
                          AND b.fecha_hora > sal.hora_ingreso AND b.fecha_hora < COALESCE(st.fecha_hora, sal.limite)
                        ORDER BY b.fecha_hora LIMIT 1) AS id_salida_break,
                       (SELECT b.id_evento FROM eventos_personal b
                        WHERE b.id_trabajador = sal.id_trabajador AND b.tipo_evento = 'REGRESO_BREAK'
                          AND b.fecha_hora > sal.hora_ingreso AND b.fecha_hora < COALESCE(st.fecha_hora, sal.limite)
                        ORDER BY b.fecha_hora LIMIT 1) AS id_regreso_break
                FROM sal
                LEFT JOIN eventos_personal st ON st.id_evento = sal.id_salida_trabajo
            )
            SELECT DATE(j.hora_ingreso) AS fecha,
                   j.id_ingreso, j.id_salida_break, j.id_regreso_break, j.id_salida_trabajo,
                   t.id_trabajador, t.nombre_completo, t.dni, t.empresa, t.cargo, a.nombre_area,
                   j.hora_ingreso,
                   sb.fecha_hora AS hora_salida_break,
                   rb.fecha_hora AS hora_ingreso_break,
                   j.hora_salida_trabajo,
                   j.observacion,
                   ROUND(GREATEST(0,
                       TIMESTAMPDIFF(MINUTE, j.hora_ingreso, j.hora_salida_trabajo)
                       - IFNULL(TIMESTAMPDIFF(MINUTE, sb.fecha_hora, rb.fecha_hora), 0)
                   ) / 60, 2) AS horas_netas
            FROM j
            JOIN trabajadores t ON t.id_trabajador = j.id_trabajador
            JOIN areas a ON a.id_area = t.id_area
            LEFT JOIN eventos_personal sb ON sb.id_evento = j.id_salida_break
            LEFT JOIN eventos_personal rb ON rb.id_evento = j.id_regreso_break
            WHERE 1 = 1";

    if ($area) { $sql .= " AND t.id_area = ?"; $p[] = $area; }

    $sql .= " ORDER BY fecha DESC, t.nombre_completo ASC, j.hora_ingreso ASC LIMIT 2000";

    $rows = Database::fetchAll($sql, $p);

    $consolidadoDiario = [];
    $turnosProcesados  = [];

    foreach ($rows as &$r) {
        $r['horas_netas'] = (float)$r['horas_netas'];

        if (!$r['hora_ingreso'] || !$r['hora_salida_trabajo']) {
            $r['horas_netas'] = 0.00;
        }

        $diaTrabajadorKey = "{$r['fecha']}_{$r['id_trabajador']}";

        // Doble turno: las 11 h programadas se cuentan una sola vez por día
        if (!isset($turnosProcesados[$diaTrabajadorKey])) {
            $r['horas_programadas'] = 11.00;
            $turnosProcesados[$diaTrabajadorKey] = true;
        } else {
            $r['horas_programadas'] = 0.00;
        }

        if (!isset($consolidadoDiario[$diaTrabajadorKey])) {
            $consolidadoDiario[$diaTrabajadorKey] = ['horas_netas' => 0.00, 'horas_programadas' => 11.00];
        }
        $consolidadoDiario[$diaTrabajadorKey]['horas_netas'] += $r['horas_netas'];

        $diferencia = $r['horas_netas'] - (float)$r['horas_programadas'];
        $r['diferencia_horas'] = round($diferencia, 2);
        $r['diferencia']       = abs(round($diferencia, 2));
        $r['tipo_diferencia']  = $diferencia >= 0 ? 'extra' : 'deficitaria';

        $r['observacion_automatica'] = '';
        $horaIngreso = (int)substr($r['hora_ingreso'], 11, 2);
        if ($horaIngreso >= 18 || $horaIngreso < 5) {
            $r['observacion_automatica'] = 'Turno Noche';
        }
    }
    unset($r);

    $totalHorasExtras    = 0.00;
    $totalHorasFaltantes = 0.00;
    foreach ($consolidadoDiario as $dia) {
        $balance = $dia['horas_netas'] - $dia['horas_programadas'];
        if ($balance > 0)      $totalHorasExtras    += $balance;
        elseif ($balance < 0)  $totalHorasFaltantes += abs($balance);
    }
    $balanceNeto = $totalHorasExtras - $totalHorasFaltantes;

    Response::success([
        'registros' => $rows,
        'resumen' => [
            'total_extras'    => round($totalHorasExtras, 2),
            'total_faltantes' => round($totalHorasFaltantes, 2),
            'balance_neto'    => round($balanceNeto, 2),
            'estado_balance'  => $balanceNeto >= 0 ? 'A favor' : 'En contra'
        ]
    ]);
}

// ═══════════════════════════════════════════════════════════════
//  EDITAR UNA JORNADA (POST /api/asistencia/editar)
//  Recibe id_ingreso: solo se tocan las marcas de ESA jornada.
//  No borra comidas ni la otra jornada del mismo día.
//  Turno noche: si una hora es menor que la anterior, se guarda en el
//  día siguiente (19:00 → 00:30 → 01:30 → 06:30).
// ═══════════════════════════════════════════════════════════════
if ($resource === 'asistencia/editar' && $method === 'POST') {
    $idIngreso = (int)($body['id_ingreso'] ?? 0);
    $obs       = mb_strtoupper(trim($body['observacion'] ?? ''), 'UTF-8');
    $horas = [
        'INGRESO'        => trim($body['hora_ingreso'] ?? ''),
        'SALIDA_BREAK'   => trim($body['hora_salida_break'] ?? ''),
        'REGRESO_BREAK'  => trim($body['hora_ingreso_break'] ?? ''),
        'SALIDA_TRABAJO' => trim($body['hora_salida_trabajo'] ?? ''),
    ];

    if (!$idIngreso) Response::error('Falta identificar la jornada. Recarga la página (Ctrl+F5) e intenta de nuevo.');
    if ($horas['INGRESO'] === '') Response::error('La hora de ingreso es obligatoria.');
    foreach ($horas as $tipo => $h) {
        if ($h !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $h)) Response::error("Hora inválida: $h");
    }
    if (($horas['SALIDA_BREAK'] === '') !== ($horas['REGRESO_BREAK'] === '')) {
        Response::error('La salida y el retorno de break van juntos: llena los dos o deja los dos vacíos.');
    }

    $ing = Database::fetchOne(
        "SELECT id_evento, id_trabajador, fecha_hora FROM eventos_personal WHERE id_evento = ? AND tipo_evento = 'INGRESO'",
        [$idIngreso]
    );
    if (!$ing) Response::notFound('La jornada ya no existe. Recarga la lista.');

    $idTrab       = (int)$ing['id_trabajador'];
    $fechaJornada = substr($ing['fecha_hora'], 0, 10);

    // 1. Marcas actuales de ESTA jornada: desde su INGRESO hasta el siguiente INGRESO (máx. 16 h)
    $sigIngreso = Database::fetchOne(
        "SELECT MIN(fecha_hora) AS f FROM eventos_personal
         WHERE id_trabajador = ? AND tipo_evento = 'INGRESO' AND fecha_hora > ?",
        [$idTrab, $ing['fecha_hora']]
    )['f'] ?? null;
    $limite = date('Y-m-d H:i:s', strtotime($ing['fecha_hora'] . ' +16 hours'));
    if ($sigIngreso && $sigIngreso < $limite) $limite = $sigIngreso;

    $marcasJornada = Database::fetchAll(
        "SELECT id_evento FROM eventos_personal
         WHERE id_trabajador = ? AND tipo_evento IN ('SALIDA_BREAK','REGRESO_BREAK','SALIDA_TRABAJO')
           AND fecha_hora > ? AND fecha_hora < ?",
        [$idTrab, $ing['fecha_hora'], $limite]
    );
    $idsBorrar = array_map(fn($m) => (int)$m['id_evento'], $marcasJornada);

    // 2. Nuevas fechas-hora encadenadas (si la hora es menor a la anterior → día siguiente)
    $nuevas = [];
    $prev   = null;
    foreach ($horas as $tipo => $h) {
        if ($h === '') continue;
        $ts = strtotime("$fechaJornada $h:00");
        while ($prev !== null && $ts <= $prev) $ts = strtotime('+1 day', $ts);
        $nuevas[$tipo] = $ts;
        $prev = $ts;
    }
    if ($prev - $nuevas['INGRESO'] > 16 * 3600) {
        Response::error('La jornada quedaría de más de 16 horas. Revisa las horas ingresadas.');
    }
    $inicio = date('Y-m-d H:i:s', $nuevas['INGRESO']);
    $fin    = date('Y-m-d H:i:s', $prev);

    // 3. No debe chocar con otra jornada del mismo trabajador
    $idsPropios = array_merge([$idIngreso], $idsBorrar);
    $ph = implode(',', array_fill(0, count($idsPropios), '?'));
    $choque = Database::fetchOne(
        "SELECT tipo_evento, fecha_hora FROM eventos_personal
         WHERE id_trabajador = ? AND tipo_evento IN ('INGRESO','SALIDA_BREAK','REGRESO_BREAK','SALIDA_TRABAJO')
           AND fecha_hora BETWEEN ? AND ? AND id_evento NOT IN ($ph)
         ORDER BY fecha_hora LIMIT 1",
        array_merge([$idTrab, $inicio, $fin], $idsPropios)
    );
    if ($choque) {
        Response::conflict('Las horas se cruzan con otra jornada de este trabajador ('
            . EventoPersonal::labelTipo($choque['tipo_evento']) . ' del ' . $choque['fecha_hora'] . ').');
    }

    // 4. Guardar todo junto (si algo falla, no se pierde nada)
    $pdo = Database::getInstance();
    try {
        $pdo->beginTransaction();

        // El INGRESO conserva su id: la jornada sigue siendo la misma
        Database::query(
            "UPDATE eventos_personal SET fecha_hora = ?, observacion = ? WHERE id_evento = ?",
            [$inicio, $obs ?: null, $idIngreso]
        );

        if ($idsBorrar) {
            $phB = implode(',', array_fill(0, count($idsBorrar), '?'));
            Database::query("DELETE FROM eventos_personal WHERE id_evento IN ($phB)", $idsBorrar);
        }

        foreach (['SALIDA_BREAK', 'REGRESO_BREAK', 'SALIDA_TRABAJO'] as $tipo) {
            if (!isset($nuevas[$tipo])) continue;
            Database::query(
                "INSERT INTO eventos_personal (id_trabajador, tipo_evento, fecha_hora, observacion) VALUES (?, ?, ?, ?)",
                [$idTrab, $tipo, date('Y-m-d H:i:s', $nuevas[$tipo]), $obs ?: null]
            );
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        Response::error('No se pudo guardar la edición: ' . $e->getMessage(), 500);
    }

    Response::success([
        'id_ingreso' => $idIngreso,
        'ingreso'    => $inicio,
        'salida'     => isset($nuevas['SALIDA_TRABAJO']) ? date('Y-m-d H:i:s', $nuevas['SALIDA_TRABAJO']) : null,
    ], 'Jornada actualizada correctamente.');
}

// ═══════════════════════════════════════════════════════════════
//  GET /api/trabajadores
// ═══════════════════════════════════════════════════════════════
if ($resource === 'trabajadores') {
    if ($method === 'GET') {
        $q=$area=null;
        $q    = qp('q');
        $area = qp('area');
        $sql  = "SELECT t.*, a.nombre_area FROM trabajadores t
                 JOIN areas a ON a.id_area = t.id_area WHERE t.activo=1";
        $p = [];
        if ($q)    { $sql .= " AND (t.nombre_completo LIKE ? OR t.dni LIKE ?)"; $p[]="%$q%"; $p[]="%$q%"; }
        if ($area) { $sql .= " AND t.id_area=?"; $p[]=$area; }
        $sql .= " ORDER BY t.nombre_completo LIMIT 500";
        Response::success(Database::fetchAll($sql, $p));
    }
    if ($method === 'POST') {
        foreach (['dni','nombre_completo','id_area','fecha_ingreso'] as $f)
            if (empty($body[$f])) Response::error("Campo requerido: $f");
        if (Database::fetchOne("SELECT 1 FROM trabajadores WHERE dni=?",[$body['dni']]))
            Response::conflict("DNI {$body['dni']} ya registrado");
        Database::query("INSERT INTO trabajadores (dni,nombre_completo,id_area,cargo,empresa,fecha_ingreso) VALUES(?,?,?,?,?,?)",
            [$body['dni'],$body['nombre_completo'],(int)$body['id_area'],$body['cargo']??'',$body['empresa']??'',$body['fecha_ingreso']]);
        Response::success(['id_trabajador'=>(int)Database::lastInsertId()],'Trabajador creado');
    }
    if ($method === 'PUT' && $id) {
        $fields=[]; $params=[];
        foreach (['nombre_completo','id_area','cargo','empresa','fecha_ingreso','activo'] as $f)
            if (array_key_exists($f,$body)) { $fields[]="$f=?"; $params[]=$body[$f]; }
        if (!$fields) Response::error('Sin datos');
        $params[]=$id;
        Database::query("UPDATE trabajadores SET ".implode(',',$fields)." WHERE id_trabajador=?",$params);
        Response::success(null,'Trabajador actualizado');
    }
}

// ═══════════════════════════════════════════════════════════════
//  GET /api/areas
// ═══════════════════════════════════════════════════════════════
if ($resource === 'areas' && $method === 'GET') {
    // Agrupamos por id_area para traer solo las áreas con personal activo
    $sql = "SELECT DISTINCT a.id_area, a.nombre_area 
            FROM areas a
            INNER JOIN trabajadores t ON t.id_area = a.id_area
            WHERE t.activo = 1 
            ORDER BY a.nombre_area ASC";
            
    Response::success(Database::fetchAll($sql));
}

// ═══════════════════════════════════════════════════════════════
//  POST /api/carga-historica (Transcripción por ID desde Autocomplete)
// ═══════════════════════════════════════════════════════════════
if ($resource === 'carga-historica' && $method === 'POST') {
    $registros = $body['registros'] ?? [];
    
    if (empty($registros)) Response::error('No se enviaron registros.');

    $insertados = 0;

    foreach ($registros as $reg) {
        $tipoPersona = $reg['tipo_persona'];
        $idPersona   = (int)$reg['id_persona'];
        $fechaHora   = $reg['fecha'] . ' ' . $reg['hora'] . ':00';
        $tipoEvento  = $reg['tipo_evento'];

        if ($tipoPersona === 'TRABAJADOR') {
            // Inserción directa limpia en la tabla de personal
            $sql = "INSERT INTO eventos_personal (id_trabajador, fecha_hora, tipo_evento, observacion) 
                    VALUES (?, ?, ?, 'CARGA_HISTORICA')";
            Database::query($sql, [$idPersona, $fechaHora, $tipoEvento]);
            $insertados++;
        } else {
            // Inserción directa limpia en tu tabla real de consumos de visitas
            $sql = "INSERT INTO consumo_visitantes (id_visitante, fecha_hora, tipo_comida) 
                    VALUES (?, ?, ?)";
            Database::query($sql, [$idPersona, $fechaHora, $tipoEvento]);
            $insertados++;
        }
    }

    Response::success(null, "Se transcribieron exitosamente {$insertados} registros a la base de datos.");
}

// ═══════════════════════════════════════════════════════════════
//  GET /api/export/*
// ═══════════════════════════════════════════════════════════════
if ((str_starts_with($resource, 'export') || $resource === 'export') && $method === 'GET') {
    require_once dirname(__DIR__) . '/exports/ExportController.php';
    
    // Si la acción vino junta (ej: "export/comedor"), la separamos por la barra
    $partes = explode('/', trim($resource, '/'));
    
    // El tipo de reporte ('comedor' o 'asistencia') será el segundo segmento,
    // si no existe, intentamos usar la variable $subRes original limpiando barras.
    $tipoReporte = isset($partes[1]) ? $partes[1] : trim($subRes, '/');
    
    // Ejecutamos la exportación de forma segura
    ExportController::export($tipoReporte);
    exit; // ⚠️ Detiene la ejecución aquí para que jamás llegue al Response::error de abajo
}

// Tu fallback original (se mantiene intacto)
Response::error("Ruta no encontrada: /$resource/", 404);