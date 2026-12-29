<?php
// Migración entre sedes, paso 2: importar el archivo JSON exportado en otra sede (admin/exportar_sede.php).
// Las reservas se dan de alta con número nuevo de ESTA sede y los folios de caja se renumeran
// (PUE412 -> VTA57, PUE412A -> VTA57A). RPs y personal se emparejan por nombre; lo que no coincida se elige a mano.
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/rps.php';
require_once '../includes/folio.php';
check_role(['admin']);

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$SEDE = 'VTA'; // prefijo de folios de esta sede
$zona = isset($db_tz) ? $db_tz : '-06:00'; // zona horaria de la base (Coolify: DB_TIMEZONE)
$ESTADOS = ['nueva', 'iniciada', 'finalizada', 'cancelada', 'inasistente'];

$error = '';
$paso = 1;
$datos = null;
$resultado = $_SESSION['migracion_resultado'] ?? null;
unset($_SESSION['migracion_resultado']);

// "-07:00" -> -420 minutos
function minutos_zona($z) {
    if (preg_match('/^([+-])(\d{2}):(\d{2})$/', trim((string)$z), $m)) {
        return ($m[1] === '-' ? -1 : 1) * (intval($m[2]) * 60 + intval($m[3]));
    }
    return 0;
}

// Corre un datetime N minutos (hora real registrada por el servidor de la otra sede -> hora local de esta sede)
function desplazar_fecha($dt, $minutos) {
    if ($dt === null || $dt === '' || strtotime($dt) === false) return null;
    return date('Y-m-d H:i:s', strtotime($dt) + $minutos * 60);
}

// Nombre comparable: minúsculas, sin espacios dobles
function clave_nombre($s) {
    $s = function_exists('mb_strtolower') ? mb_strtolower((string)$s, 'UTF-8') : strtolower((string)$s);
    return trim(preg_replace('/\s+/', ' ', $s));
}

// Sufijo de cuenta dividida de un folio de la otra sede: "PUE412-B" -> "B"
function sufijo_folio($folio, $prefijo) {
    if (preg_match('/^' . preg_quote($prefijo, '/') . '\s*\d+\s*(.*)$/i', trim((string)$folio), $m)) {
        return strtoupper(preg_replace('/[\s\-]+/', '', $m[1]));
    }
    return '';
}

// Valida el archivo exportado. Devuelve el arreglo o null (y el motivo en $motivo).
function leer_paquete($texto, &$motivo) {
    $d = json_decode((string)$texto, true);
    if (!is_array($d) || intval($d['formato'] ?? 0) !== 1) { $motivo = 'El archivo no es una exportación válida de este sistema.'; return null; }
    if (!preg_match('/^[A-Z]{2,4}$/', (string)($d['sede'] ?? ''))) { $motivo = 'El archivo no indica la sede de origen.'; return null; }
    foreach (['personas', 'reservas', 'visitas'] as $k) {
        if (!isset($d[$k]) || !is_array($d[$k])) { $motivo = "El archivo no trae la sección '$k'."; return null; }
    }
    foreach ($d['reservas'] as $r) {
        foreach (['id', 'id_rp', 'nombre_cliente', 'num_personas', 'fecha_reserva', 'estado'] as $k) {
            if (!isset($r[$k])) { $motivo = "Una reserva del archivo no trae el dato '$k'."; return null; }
        }
        if (strtotime($r['fecha_reserva']) === false) { $motivo = 'Una reserva del archivo trae una fecha inválida.'; return null; }
    }
    foreach ($d['visitas'] as $v) {
        foreach (['id', 'id_hostes', 'num_personas', 'concepto', 'fecha_hora'] as $k) {
            if (!isset($v[$k])) { $motivo = "Una visita del archivo no trae el dato '$k'."; return null; }
        }
    }
    $d['zona_horaria'] = (string)($d['zona_horaria'] ?? '-06:00');
    return $d;
}

// Usuarios de esta sede, para emparejar
$usuarios = $pdo->query("SELECT id, nombre_completo, usuario, rol, tipo_rp, activo, sin_acceso FROM usuarios ORDER BY nombre_completo")->fetchAll(PDO::FETCH_ASSOC);
$por_id = [];
$por_nombre = [];
$por_login = [];
$listas = ['sin_usuario' => [], 'con_usuario' => []];
$personal = [];
foreach ($usuarios as $u) {
    $por_id[$u['id']] = $u;
    $por_nombre[clave_nombre($u['nombre_completo'])][] = $u;
    $por_login[strtolower($u['usuario'])] = $u;
    if ($u['rol'] === 'rp') {
        $listas[$u['sin_acceso'] ? 'sin_usuario' : 'con_usuario'][] = $u;
    } else {
        $personal[] = $u;
    }
}

// Con quién de esta sede corresponde una persona del archivo: id, 'nuevo' (RP sin usuario) o 'yo' (quien importa)
function sugerir_mapa($p, $por_nombre, $por_login) {
    $es_rp = ($p['rol'] ?? '') === 'rp';
    $candidatos = $por_nombre[clave_nombre($p['nombre_completo'] ?? '')] ?? [];
    if (!$candidatos && !empty($p['usuario']) && isset($por_login[strtolower($p['usuario'])]) && strpos($p['usuario'], 'sin-usuario-') !== 0) {
        $candidatos = [$por_login[strtolower($p['usuario'])]];
    }
    $mejor = null;
    foreach ($candidatos as $u) {
        $mismo_tipo = $es_rp ? ($u['rol'] === 'rp') : ($u['rol'] !== 'rp');
        if (!$mismo_tipo) continue;
        // Preferir el que tiene cuenta y está activo
        $puntos = ($u['activo'] ? 2 : 0) + (empty($u['sin_acceso']) ? 1 : 0) + ($u['rol'] === ($p['rol'] ?? '') ? 4 : 0);
        if ($mejor === null || $puntos > $mejor[0]) $mejor = [$puntos, intval($u['id'])];
    }
    if ($mejor !== null) return $mejor[1];
    return $es_rp ? 'nuevo' : 'yo';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
    $error = 'Sesión inválida. Vuelve a intentarlo.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'revisar') {
    // --- Subir archivo y mostrar vista previa ---
    $archivo = $_FILES['archivo'] ?? null;
    if (!$archivo || ($archivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $error = 'Selecciona el archivo JSON exportado en la otra sede.';
    } elseif ($archivo['size'] > 10 * 1024 * 1024) {
        $error = 'El archivo es demasiado grande (máximo 10 MB).';
    } else {
        $datos = leer_paquete(file_get_contents($archivo['tmp_name']), $error);
        if ($datos && $datos['sede'] === $SEDE) {
            $error = 'Este archivo se exportó de esta misma sede; importarlo duplicaría las reservas.';
            $datos = null;
        }
        if ($datos) $paso = 2;
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'importar') {
    // --- Importar lo revisado ---
    $datos = leer_paquete($_POST['datos'] ?? '', $error);
    $lote = preg_replace('/[^a-f0-9]/', '', $_POST['lote'] ?? '');
    if ($datos && $datos['sede'] === $SEDE) {
        $error = 'Este archivo se exportó de esta misma sede.';
        $datos = null;
    }
    if ($datos && $lote !== '' && in_array($lote, $_SESSION['migracion_lotes'] ?? [], true)) {
        $error = 'Este archivo ya se importó. Si necesitas repetirlo, vuelve a subirlo desde el paso 1.';
        $datos = null;
    }
    if ($datos) {
        $desfase = !empty($_POST['ajustar_horas']) ? minutos_zona($zona) - minutos_zona($datos['zona_horaria']) : 0;
        $sel_reservas = array_map('intval', (array)($_POST['reservas'] ?? []));
        $sel_visitas = array_map('intval', (array)($_POST['visitas'] ?? []));
        $res = ['origen' => $datos['sede'], 'reservas' => [], 'cierres' => [], 'visitas' => 0, 'rps_creados' => [], 'desfase' => $desfase];
        try {
            if (!$sel_reservas && !$sel_visitas) throw new RuntimeException('No marcaste nada para importar.');
            $pdo->beginTransaction();

            // Personas del archivo -> usuarios de esta sede
            $mapa = [];
            foreach ($datos['personas'] as $p) {
                $v = (string)($_POST['mapa'][$p['id']] ?? '');
                if ($v === 'yo') {
                    $mapa[$p['id']] = intval($_SESSION['id']);
                } elseif ($v === 'nuevo') {
                    if (($p['rol'] ?? '') !== 'rp') throw new RuntimeException("Solo los RPs se pueden crear sin usuario ({$p['nombre_completo']}).");
                    $mapa[$p['id']] = crear_rp_sin_usuario($pdo, $p['nombre_completo'], $p['tipo_rp'] ?: 'RP');
                    $res['rps_creados'][] = $p['nombre_completo'];
                } elseif (ctype_digit($v) && isset($por_id[intval($v)])) {
                    $mapa[$p['id']] = intval($v);
                } else {
                    throw new RuntimeException("Indica quién es \"{$p['nombre_completo']}\" en esta sede.");
                }
            }
            $yo = intval($_SESSION['id']);
            $mapear = function ($id, $obligatorio) use ($mapa, $yo) {
                if ($id === null || $id === '') return null;
                if (isset($mapa[intval($id)])) return $mapa[intval($id)];
                if ($obligatorio) throw new RuntimeException("El archivo no trae los datos de la persona #$id.");
                return $yo; // quien registró/pagó ya no existe en el origen: queda quien importa
            };

            $ins_r = $pdo->prepare("INSERT INTO reservas (id_rp, nombre_cliente, nombre_rp_asignado, num_personas, fecha_reserva, estado, fecha_creacion, fecha_llegada, fecha_cierre,
                                        folio_pos, venta_total, porcentaje_comision, monto_comision, propina, porcentaje_comision_sugerido, creada_por)
                                    VALUES (:id_rp, :cliente, :rp_asignado, :personas, :fecha, :estado, :creacion, :llegada, :cierre,
                                        :folio_pos, :venta, :pct, :monto, :propina, :pct_sug, :creada_por)");
            $ins_c = $pdo->prepare("INSERT INTO cuentas_cerradas (id_reserva, folio_cierre, folio_pos, mesero_asignado, venta_total, porcentaje_comision, monto_comision, propina, fecha_cierre,
                                        comision_pagada, fecha_pago_comision, pagado_por, comision_devuelta, fecha_devolucion, devuelto_por, motivo_devolucion)
                                    VALUES (:id_reserva, :folio, :pos, :mesero, :venta, :pct, :monto, :propina, :fecha,
                                        :pagada, :fecha_pago, :pagado_por, :devuelta, :fecha_dev, :devuelto_por, :motivo_dev)");
            $ins_v = $pdo->prepare("INSERT INTO visitas (id_hostes, num_personas, concepto, fecha_hora) VALUES (:hostes, :n, :concepto, :fecha)");

            // Reservas en el orden original, para que la numeración nueva conserve el orden
            $reservas = array_filter($datos['reservas'], function ($r) use ($sel_reservas) { return in_array(intval($r['id']), $sel_reservas, true); });
            usort($reservas, function ($a, $b) { return intval($a['id']) - intval($b['id']); });
            foreach ($reservas as $r) {
                $ins_r->execute([
                    'id_rp' => $mapear($r['id_rp'], true),
                    'cliente' => $r['nombre_cliente'],
                    'rp_asignado' => $r['nombre_rp_asignado'] ?? null,
                    'personas' => intval($r['num_personas']),
                    'fecha' => date('Y-m-d H:i:s', strtotime($r['fecha_reserva'])), // hora tecleada: se respeta tal cual
                    'estado' => in_array($r['estado'], $ESTADOS, true) ? $r['estado'] : 'nueva',
                    'creacion' => desplazar_fecha($r['fecha_creacion'] ?? null, $desfase) ?: date('Y-m-d H:i:s'),
                    'llegada' => desplazar_fecha($r['fecha_llegada'] ?? null, $desfase),
                    'cierre' => desplazar_fecha($r['fecha_cierre'] ?? null, $desfase),
                    'folio_pos' => $r['folio_pos'] ?? null,
                    'venta' => $r['venta_total'] ?? null,
                    'pct' => $r['porcentaje_comision'] ?? 0,
                    'monto' => $r['monto_comision'] ?? 0,
                    'propina' => $r['propina'] ?? 0,
                    'pct_sug' => $r['porcentaje_comision_sugerido'] ?? 0,
                    'creada_por' => $mapear($r['creada_por'] ?? null, false),
                ]);
                $nuevo = intval($pdo->lastInsertId());
                $usados = [];
                $cierres_res = [];
                $cierres = is_array($r['cierres'] ?? null) ? $r['cierres'] : [];
                usort($cierres, function ($a, $b) { return intval($a['id'] ?? 0) - intval($b['id'] ?? 0); });
                foreach ($cierres as $c) {
                    $folio_nuevo = $SEDE . $nuevo . sufijo_folio($c['folio_cierre'] ?? '', $datos['sede']);
                    if (folio_repetido($folio_nuevo, $usados)) $folio_nuevo = folio_sugerido($SEDE, $nuevo, $usados);
                    $usados[] = $folio_nuevo;
                    $ins_c->execute([
                        'id_reserva' => $nuevo, 'folio' => $folio_nuevo,
                        'pos' => (string)($c['folio_pos'] ?? ''), 'mesero' => $c['mesero_asignado'] ?? null,
                        'venta' => $c['venta_total'] ?? 0, 'pct' => $c['porcentaje_comision'] ?? 0, 'monto' => $c['monto_comision'] ?? 0, 'propina' => $c['propina'] ?? 0,
                        'fecha' => desplazar_fecha($c['fecha_cierre'] ?? null, $desfase) ?: date('Y-m-d H:i:s'),
                        'pagada' => intval($c['comision_pagada'] ?? 0), 'fecha_pago' => desplazar_fecha($c['fecha_pago_comision'] ?? null, $desfase), 'pagado_por' => $mapear($c['pagado_por'] ?? null, false),
                        'devuelta' => intval($c['comision_devuelta'] ?? 0), 'fecha_dev' => desplazar_fecha($c['fecha_devolucion'] ?? null, $desfase), 'devuelto_por' => $mapear($c['devuelto_por'] ?? null, false),
                        'motivo_dev' => $c['motivo_devolucion'] ?? null,
                    ]);
                    $cierres_res[] = ['origen' => $c['folio_cierre'] ?? '', 'nuevo' => $folio_nuevo, 'venta' => floatval($c['venta_total'] ?? 0)];
                }
                $res['cierres'] = array_merge($res['cierres'], $cierres_res);
                $res['reservas'][] = ['origen' => $datos['sede'] . $r['id'], 'nuevo' => $SEDE . $nuevo, 'cliente' => $r['nombre_cliente'], 'cierres' => $cierres_res];
            }

            foreach ($datos['visitas'] as $v) {
                if (!in_array(intval($v['id']), $sel_visitas, true)) continue;
                $ins_v->execute([
                    'hostes' => $mapear($v['id_hostes'], true), 'n' => intval($v['num_personas']), 'concepto' => $v['concepto'],
                    'fecha' => desplazar_fecha($v['fecha_hora'], $desfase) ?: date('Y-m-d H:i:s'),
                ]);
                $res['visitas']++;
            }

            $pdo->commit();
            if ($lote !== '') $_SESSION['migracion_lotes'][] = $lote;
            $_SESSION['migracion_resultado'] = $res;
            header('Location: importar_sede.php');
            exit;
        } catch (RuntimeException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $e->getMessage();
            $paso = 2; // volver a la vista previa con lo que había
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = 'No se pudo importar (no se guardó nada): ' . htmlspecialchars($e->getMessage());
            $paso = 2;
        }
    }
}

// --- Datos para la vista previa ---
if ($paso === 2 && $datos) {
    $desfase_previo = minutos_zona($zona) - minutos_zona($datos['zona_horaria']);
        $ajustar_previo = ($_POST['accion'] ?? '') === 'revisar' ? ($desfase_previo !== 0) : !empty($_POST['ajustar_horas']);
    $lote_previo = (($_POST['accion'] ?? '') === 'importar' && !empty($_POST['lote'])) ? preg_replace('/[^a-f0-9]/', '', $_POST['lote']) : bin2hex(random_bytes(8));
    $sugerencias = [];
    foreach ($datos['personas'] as $p) {
        $sugerencias[$p['id']] = ($_POST['accion'] ?? '') === 'importar' && isset($_POST['mapa'][$p['id']]) ? $_POST['mapa'][$p['id']] : sugerir_mapa($p, $por_nombre, $por_login);
    }
    $nombres_origen = [];
    foreach ($datos['personas'] as $p) $nombres_origen[$p['id']] = $p['nombre_completo'];
    // Posibles duplicados (ya importados antes): misma cliente, personas y fecha
    $dup = $pdo->prepare("SELECT id FROM reservas WHERE nombre_cliente = :n AND num_personas = :p AND fecha_reserva = :f LIMIT 1");
    $duplicados = [];
    foreach ($datos['reservas'] as $r) {
        $dup->execute(['n' => $r['nombre_cliente'], 'p' => intval($r['num_personas']), 'f' => date('Y-m-d H:i:s', strtotime($r['fecha_reserva']))]);
        $id_dup = $dup->fetchColumn();
        if ($id_dup) $duplicados[$r['id']] = intval($id_dup);
    }
    $dup_v = $pdo->prepare("SELECT id FROM visitas WHERE num_personas = :p AND concepto = :c AND fecha_hora = :f LIMIT 1");
    $duplicados_v = [];
    foreach ($datos['visitas'] as $v) {
        $dup_v->execute(['p' => intval($v['num_personas']), 'c' => $v['concepto'], 'f' => desplazar_fecha($v['fecha_hora'], $ajustar_previo ? $desfase_previo : 0) ?: $v['fecha_hora']]);
        if ($dup_v->fetchColumn()) $duplicados_v[$v['id']] = true;
    }
    $sel_previa = ($_POST['accion'] ?? '') === 'importar' ? array_map('intval', (array)($_POST['reservas'] ?? [])) : null;
    $sel_previa_v = ($_POST['accion'] ?? '') === 'importar' ? array_map('intval', (array)($_POST['visitas'] ?? [])) : null;
}

require_once '../includes/header.php';
?>

<div class="max-w-6xl mx-auto">
    <div class="mb-6 flex flex-col sm:flex-row sm:items-end sm:justify-between gap-3">
        <div>
            <h1 class="text-xl font-bold text-white">Migrar a otra sede · Importar</h1>
            <p class="mt-1 text-sm text-neutral-500">Sube el archivo exportado en la otra sede. Las reservas se dan de alta con folio nuevo de esta sede (<?php echo $SEDE; ?>) y los cierres de caja se renumeran igual.</p>
        </div>
        <div class="flex gap-2 text-sm">
            <a href="exportar_sede.php" class="btn-secondary py-2 px-4 rounded-xl font-medium text-neutral-300">Exportar</a>
            <span class="btn-amber py-2 px-4 rounded-xl font-semibold text-white">Importar</span>
        </div>
    </div>

    <?php if ($error): ?><div class="alert-error rounded-xl px-4 py-3 mb-5 text-sm"><?php echo $error; ?></div><?php endif; ?>

    <?php if ($resultado): ?>
        <div class="alert-success rounded-xl px-4 py-3 mb-5 text-sm">
            Importación terminada: <?php echo count($resultado['reservas']); ?> reserva(s), <?php echo count($resultado['cierres']); ?> cierre(s) y <?php echo intval($resultado['visitas']); ?> visita(s) desde <?php echo htmlspecialchars($resultado['origen']); ?>.
            <?php if ($resultado['rps_creados']): ?> Se crearon como RP sin usuario: <?php echo htmlspecialchars(implode(', ', $resultado['rps_creados'])); ?>.<?php endif; ?>
            <?php if ($resultado['desfase']): ?> Las horas registradas por el servidor se ajustaron <?php echo ($resultado['desfase'] > 0 ? '+' : '') . round($resultado['desfase'] / 60, 1); ?> h por la zona horaria.<?php endif; ?>
            <strong>Siguiente paso:</strong> en la sede <?php echo htmlspecialchars($resultado['origen']); ?>, entra a <em>Migrar a otra sede · Exportar</em> y elimina estas reservas (Paso 3) para que no cuenten dos veces.
        </div>
        <?php if ($resultado['reservas']): ?>
        <div class="glass-card rounded-2xl p-5 mb-6">
            <h2 class="text-sm font-semibold text-white mb-3">Equivalencia de folios</h2>
            <div class="overflow-x-auto">
            <table class="w-full text-sm whitespace-nowrap">
                <thead><tr class="text-xs text-neutral-500 uppercase tracking-wider"><th class="text-left py-1">Folio origen</th><th class="text-left px-2">Folio nuevo</th><th class="text-left px-2">Cliente</th><th class="text-left px-2">Cierres</th></tr></thead>
                <tbody class="divide-y divide-neutral-800/50 text-neutral-300">
                    <?php foreach ($resultado['reservas'] as $r): ?>
                    <tr>
                        <td class="py-2 font-mono"><?php echo htmlspecialchars($r['origen']); ?></td>
                        <td class="px-2 font-mono text-white"><?php echo htmlspecialchars($r['nuevo']); ?></td>
                        <td class="px-2"><?php echo htmlspecialchars($r['cliente']); ?></td>
                        <td class="px-2 font-mono text-xs">
                            <?php foreach ($r['cierres'] as $c): ?>
                                <?php echo htmlspecialchars($c['origen']); ?> → <span class="text-white"><?php echo htmlspecialchars($c['nuevo']); ?></span> ($<?php echo number_format($c['venta'], 2); ?>)<br>
                            <?php endforeach; ?>
                            <?php if (!$r['cierres']): ?><span class="text-neutral-500">sin cierres</span><?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($paso === 1): ?>
        <form method="POST" enctype="multipart/form-data" class="glass-card rounded-2xl p-6 space-y-4 max-w-xl">
            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
            <input type="hidden" name="accion" value="revisar">
            <div>
                <label for="archivo" class="block text-xs font-semibold text-neutral-400 mb-1.5 uppercase tracking-wider">Archivo exportado (.json)</label>
                <input type="file" name="archivo" id="archivo" accept=".json,application/json" required class="input-premium rounded-xl w-full py-2 px-3 text-sm text-white">
            </div>
            <p class="text-xs text-neutral-500">Primero verás una vista previa para revisar a qué RP y personal de esta sede corresponde cada nombre; nada se guarda hasta que confirmes.</p>
            <button type="submit" class="btn-amber py-2.5 px-5 rounded-xl text-sm font-semibold text-white">Revisar archivo</button>
        </form>

    <?php elseif ($paso === 2 && $datos): ?>
        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
            <input type="hidden" name="accion" value="importar">
            <input type="hidden" name="lote" value="<?php echo $lote_previo; ?>">
            <input type="hidden" name="datos" value="<?php echo htmlspecialchars(json_encode($datos, JSON_UNESCAPED_UNICODE)); ?>">

            <div class="glass-card rounded-2xl p-5 mb-6 text-sm text-neutral-300">
                <h2 class="text-sm font-semibold text-white mb-2">Archivo</h2>
                <p>Sede de origen <strong class="text-white"><?php echo htmlspecialchars($datos['sede']); ?></strong> · turno <?php echo htmlspecialchars($datos['turno_desde'] ?? '?'); ?><?php if (($datos['turno_hasta'] ?? '') !== ($datos['turno_desde'] ?? '')): ?> a <?php echo htmlspecialchars($datos['turno_hasta']); ?><?php endif; ?> · exportado el <?php echo htmlspecialchars($datos['exportado_en'] ?? '?'); ?> por <?php echo htmlspecialchars($datos['exportado_por'] ?? '?'); ?>.</p>
                <p class="mt-1"><?php echo count($datos['reservas']); ?> reserva(s), <?php echo array_sum(array_map(function ($r) { return count($r['cierres'] ?? []); }, $datos['reservas'])); ?> cierre(s) de caja y <?php echo count($datos['visitas']); ?> visita(s) sin reserva.</p>
                <?php if ($desfase_previo !== 0): ?>
                    <label class="mt-3 flex items-start gap-2 text-xs text-amber-300">
                        <input type="checkbox" name="ajustar_horas" value="1" <?php echo $ajustar_previo ? 'checked' : ''; ?> class="mt-0.5 rounded">
                        <span>La otra sede está en zona <?php echo htmlspecialchars($datos['zona_horaria']); ?> y esta en <?php echo htmlspecialchars($zona); ?>: ajustar <?php echo ($desfase_previo > 0 ? '+' : '') . round($desfase_previo / 60, 1); ?> h las horas que registró el servidor (llegada, cierre de caja, pagos, visitas). La hora de la reserva que tecleó el RP se respeta tal cual.</span>
                    </label>
                <?php endif; ?>
            </div>

            <div class="glass-card rounded-2xl p-5 mb-6">
                <h2 class="text-sm font-semibold text-white mb-1">¿Quién es quién en esta sede?</h2>
                <p class="text-xs text-neutral-500 mb-3">Se emparejó por nombre. Revisa los marcados en ámbar: si el RP ya existe aquí con otro nombre, elígelo; si no existe, se crea como RP sin usuario.</p>
                <div class="overflow-x-auto">
                <table class="w-full text-sm whitespace-nowrap">
                    <thead><tr class="text-xs text-neutral-500 uppercase tracking-wider"><th class="text-left py-1">En <?php echo htmlspecialchars($datos['sede']); ?></th><th class="text-left px-2">Rol</th><th class="text-left px-2">Aquí será</th></tr></thead>
                    <tbody class="divide-y divide-neutral-800/50 text-neutral-300">
                        <?php foreach ($datos['personas'] as $p): $sug = $sugerencias[$p['id']]; $sin_match = !ctype_digit((string)$sug); ?>
                        <tr class="<?php echo $sin_match ? 'bg-amber-500/5' : ''; ?>">
                            <td class="py-2 <?php echo $sin_match ? 'text-amber-300' : 'text-white'; ?>"><?php echo htmlspecialchars($p['nombre_completo']); ?><?php if (!empty($p['tipo_rp'])): ?> <span class="text-neutral-500">(<?php echo htmlspecialchars($p['tipo_rp']); ?>)</span><?php endif; ?><?php if (!empty($p['sin_acceso'])): ?> <span class="text-xs text-neutral-500">· sin usuario</span><?php endif; ?></td>
                            <td class="px-2"><?php echo htmlspecialchars(ucfirst($p['rol'])); ?></td>
                            <td class="px-2">
                                <select name="mapa[<?php echo intval($p['id']); ?>]" class="input-premium rounded-lg py-1.5 px-2 text-sm text-white min-w-[16rem]">
                                    <?php if ($p['rol'] === 'rp'): ?>
                                        <option value="nuevo" <?php echo $sug === 'nuevo' ? 'selected' : ''; ?>>+ Crear "<?php echo htmlspecialchars($p['nombre_completo']); ?>" como RP sin usuario</option>
                                        <?php echo opciones_rps($listas, ctype_digit((string)$sug) ? intval($sug) : null); ?>
                                    <?php else: ?>
                                        <option value="yo" <?php echo $sug === 'yo' ? 'selected' : ''; ?>>Yo (<?php echo htmlspecialchars($_SESSION['nombre'] ?? 'admin'); ?>)</option>
                                        <?php foreach ($personal as $u): ?>
                                            <option value="<?php echo $u['id']; ?>" <?php echo (string)$sug === (string)$u['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($u['nombre_completo'] . ' · ' . ucfirst($u['rol']) . ($u['activo'] ? '' : ' · inactivo')); ?></option>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </select>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($datos['personas'])): ?><tr><td colspan="3" class="py-2 text-neutral-500">El archivo no trae personas.</td></tr><?php endif; ?>
                    </tbody>
                </table>
                </div>
            </div>

            <div class="glass-card rounded-2xl p-5 mb-6">
                <div class="flex items-center justify-between mb-3">
                    <h2 class="text-sm font-semibold text-white">Reservas a importar</h2>
                    <label class="text-xs text-neutral-400 flex items-center gap-2"><input type="checkbox" checked onchange="marcarTodo('reservas[]', this.checked)" class="rounded"> Marcar todas</label>
                </div>
                <?php if ($duplicados): ?><p class="text-xs text-amber-300 mb-2">Las marcadas como "ya existe" parecen importadas antes (mismo cliente, personas y fecha); quedan desmarcadas.</p><?php endif; ?>
                <div class="overflow-x-auto">
                <table class="w-full text-sm whitespace-nowrap">
                    <thead><tr class="text-xs text-neutral-500 uppercase tracking-wider"><th class="py-1 w-8"></th><th class="text-left px-2">Folio origen</th><th class="text-left px-2">Cliente</th><th class="text-left px-2">RP</th><th class="text-right px-2">Pers.</th><th class="text-left px-2">Fecha</th><th class="text-left px-2">Estado</th><th class="text-left px-2">Cierres</th></tr></thead>
                    <tbody class="divide-y divide-neutral-800/50 text-neutral-300">
                        <?php foreach ($datos['reservas'] as $r): $marcada = $sel_previa !== null ? in_array(intval($r['id']), $sel_previa, true) : !isset($duplicados[$r['id']]); ?>
                        <tr>
                            <td class="py-2"><input type="checkbox" name="reservas[]" value="<?php echo intval($r['id']); ?>" <?php echo $marcada ? 'checked' : ''; ?> class="rounded"></td>
                            <td class="px-2 font-mono text-white"><?php echo htmlspecialchars($datos['sede'] . $r['id']); ?><?php if (isset($duplicados[$r['id']])): ?> <span class="text-xs text-amber-300">ya existe <?php echo $SEDE . $duplicados[$r['id']]; ?></span><?php endif; ?></td>
                            <td class="px-2"><?php echo htmlspecialchars($r['nombre_cliente']); ?></td>
                            <td class="px-2"><?php echo htmlspecialchars($nombres_origen[$r['id_rp']] ?? ('#' . $r['id_rp'])); ?></td>
                            <td class="px-2 text-right"><?php echo intval($r['num_personas']); ?></td>
                            <td class="px-2"><?php echo date('d/m/Y H:i', strtotime($r['fecha_reserva'])); ?></td>
                            <td class="px-2"><?php echo htmlspecialchars(ucfirst($r['estado'])); ?></td>
                            <td class="px-2 font-mono text-xs"><?php $tot = 0; foreach (($r['cierres'] ?? []) as $c) { $tot += floatval($c['venta_total'] ?? 0); echo htmlspecialchars($c['folio_cierre'] ?? '') . ' '; } if ($tot > 0) echo '<span class="text-neutral-500">$' . number_format($tot, 2) . '</span>'; ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($datos['reservas'])): ?><tr><td colspan="8" class="py-2 text-neutral-500">El archivo no trae reservas.</td></tr><?php endif; ?>
                    </tbody>
                </table>
                </div>
            </div>

            <?php if ($datos['visitas']): ?>
            <div class="glass-card rounded-2xl p-5 mb-6">
                <div class="flex items-center justify-between mb-3">
                    <h2 class="text-sm font-semibold text-white">Visitas sin reserva a importar</h2>
                    <label class="text-xs text-neutral-400 flex items-center gap-2"><input type="checkbox" checked onchange="marcarTodo('visitas[]', this.checked)" class="rounded"> Marcar todas</label>
                </div>
                <div class="overflow-x-auto">
                <table class="w-full text-sm whitespace-nowrap">
                    <thead><tr class="text-xs text-neutral-500 uppercase tracking-wider"><th class="py-1 w-8"></th><th class="text-left px-2">Hostess (origen)</th><th class="text-right px-2">Pers.</th><th class="text-left px-2">Concepto</th><th class="text-left px-2">Hora origen</th></tr></thead>
                    <tbody class="divide-y divide-neutral-800/50 text-neutral-300">
                        <?php foreach ($datos['visitas'] as $v): $marcada = $sel_previa_v !== null ? in_array(intval($v['id']), $sel_previa_v, true) : !isset($duplicados_v[$v['id']]); ?>
                        <tr>
                            <td class="py-2"><input type="checkbox" name="visitas[]" value="<?php echo intval($v['id']); ?>" <?php echo $marcada ? 'checked' : ''; ?> class="rounded"></td>
                            <td class="px-2"><?php echo htmlspecialchars($nombres_origen[$v['id_hostes']] ?? ('#' . $v['id_hostes'])); ?></td>
                            <td class="px-2 text-right"><?php echo intval($v['num_personas']); ?></td>
                            <td class="px-2"><?php echo htmlspecialchars($v['concepto']); ?></td>
                            <td class="px-2"><?php echo date('d/m/Y H:i', strtotime($v['fecha_hora'])); ?><?php if (isset($duplicados_v[$v['id']])): ?> <span class="text-xs text-amber-300">ya existe</span><?php endif; ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            </div>
            <?php endif; ?>

            <div class="flex flex-col sm:flex-row gap-3">
                <button type="submit" class="btn-amber py-2.5 px-6 rounded-xl text-sm font-semibold text-white" onclick="return confirm('Se darán de alta en esta sede las reservas y visitas marcadas, con folios nuevos. ¿Continuar?');">Importar seleccionadas</button>
                <a href="importar_sede.php" class="btn-secondary py-2.5 px-6 rounded-xl text-sm font-medium text-neutral-300 text-center">Cancelar</a>
            </div>
        </form>
    <?php endif; ?>
</div>

<script>
function marcarTodo(nombre, marcado) {
    document.querySelectorAll('input[name="' + nombre + '"]').forEach(function (c) { c.checked = marcado; });
}
</script>

<?php require_once '../includes/footer.php'; ?>
