<?php
// Migración entre sedes, paso 1: exportar reservas (con sus cierres) y visitas de un turno a un archivo JSON,
// para importarlas en el sistema de otra sede con su propia numeración (admin/importar_sede.php).
// Paso 3 (después de importar allá): eliminar de esta sede las reservas ya migradas.
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/turno.php';
check_role(['admin']);

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$SEDE = 'VTA'; // prefijo de folios de esta sede
$zona = isset($db_tz) ? $db_tz : '-06:00'; // zona horaria de la base (Coolify: DB_TIMEZONE)

$error = '';
$success = '';

// Rango de turnos (5:00 pm a 4:59 pm del día siguiente) y filtro opcional por RP
$fecha_valida = function ($f) { return is_string($f) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) && strtotime($f) !== false; };
$entrada = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET; // el formulario de acciones reenvía el rango en campos ocultos
$desde = $fecha_valida($entrada['desde'] ?? null) ? $entrada['desde'] : turno_hoy();
$hasta = $fecha_valida($entrada['hasta'] ?? null) ? $entrada['hasta'] : $desde;
if ($hasta < $desde) $hasta = $desde;
$rp_filtro = intval($entrada['rp'] ?? 0);
$ini = turno_inicio($desde);
$fin = turno_fin($hasta);

$ids_reservas = array_values(array_filter(array_map('intval', (array)($_POST['reservas'] ?? []))));
$ids_visitas = array_values(array_filter(array_map('intval', (array)($_POST['visitas'] ?? []))));

// Marcadores "?, ?, ?" para IN (...)
$marcas = function ($ids) { return implode(',', array_fill(0, count($ids), '?')); };

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
    $error = 'Sesión inválida. Vuelve a intentarlo.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'exportar') {
    // --- Descargar JSON con lo seleccionado ---
    if (!$ids_reservas && !$ids_visitas) {
        $error = 'Selecciona al menos una reserva o visita para exportar.';
    } else {
        $reservas = [];
        $cierres_por_reserva = [];
        $visitas = [];
        $ids_personas = [];
        if ($ids_reservas) {
            $stmt = $pdo->prepare("SELECT * FROM reservas WHERE id IN (" . $marcas($ids_reservas) . ") ORDER BY id");
            $stmt->execute($ids_reservas);
            $reservas = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt = $pdo->prepare("SELECT * FROM cuentas_cerradas WHERE id_reserva IN (" . $marcas($ids_reservas) . ") ORDER BY id");
            $stmt->execute($ids_reservas);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $cierres_por_reserva[$c['id_reserva']][] = $c;
                foreach (['pagado_por', 'devuelto_por'] as $col) if (!empty($c[$col])) $ids_personas[] = intval($c[$col]);
            }
            foreach ($reservas as &$r) {
                $r['cierres'] = $cierres_por_reserva[$r['id']] ?? [];
                $ids_personas[] = intval($r['id_rp']);
                if (!empty($r['creada_por'])) $ids_personas[] = intval($r['creada_por']);
            }
            unset($r);
        }
        if ($ids_visitas) {
            $stmt = $pdo->prepare("SELECT * FROM visitas WHERE id IN (" . $marcas($ids_visitas) . ") ORDER BY id");
            $stmt->execute($ids_visitas);
            $visitas = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($visitas as $v) $ids_personas[] = intval($v['id_hostes']);
        }
        $personas = [];
        $ids_personas = array_values(array_unique(array_filter($ids_personas)));
        if ($ids_personas) {
            $stmt = $pdo->prepare("SELECT id, nombre_completo, usuario, rol, tipo_rp, sin_acceso FROM usuarios WHERE id IN (" . $marcas($ids_personas) . ")");
            $stmt->execute($ids_personas);
            $personas = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        $paquete = [
            'formato' => 1,
            'sede' => $SEDE,
            'zona_horaria' => $zona,
            'turno_desde' => $desde,
            'turno_hasta' => $hasta,
            'exportado_en' => date('Y-m-d H:i:s'),
            'exportado_por' => $_SESSION['nombre'] ?? '',
            'personas' => $personas,
            'reservas' => $reservas,
            'visitas' => $visitas,
        ];
        $nombre_archivo = 'reservas_' . $SEDE . '_' . $desde . ($hasta != $desde ? '_a_' . $hasta : '') . '.json';
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $nombre_archivo . '"');
        echo json_encode($paquete, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        exit;
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'eliminar') {
    // --- Eliminar de esta sede lo ya migrado (queda respaldo en reservas_eliminadas) ---
    if (($_POST['confirmar'] ?? '') !== 'ELIMINAR') {
        $error = 'Para eliminar escribe la palabra ELIMINAR en el campo de confirmación.';
    } elseif (!$ids_reservas && !$ids_visitas) {
        $error = 'Selecciona las reservas o visitas que ya migraste.';
    } else {
        try {
            $pdo->beginTransaction();
            $stmt_r = $pdo->prepare("SELECT * FROM reservas WHERE id = :id FOR UPDATE");
            $stmt_c = $pdo->prepare("SELECT * FROM cuentas_cerradas WHERE id_reserva = :id ORDER BY id");
            $stmt_log = $pdo->prepare("INSERT INTO reservas_eliminadas (tipo, id_reserva, id_cierre, id_original, folio, venta_total, datos, eliminado_por, fecha_eliminacion)
                                       VALUES ('reserva', :id_reserva, NULL, 0, :folio, :venta, :datos, :por, NOW())");
            $del_c = $pdo->prepare("DELETE FROM cuentas_cerradas WHERE id_reserva = :id");
            $del_r = $pdo->prepare("DELETE FROM reservas WHERE id = :id");
            $del_v = $pdo->prepare("DELETE FROM visitas WHERE id = :id");
            $n_res = 0; $n_cie = 0; $n_vis = 0;
            foreach ($ids_reservas as $id) {
                $stmt_r->execute(['id' => $id]);
                $r = $stmt_r->fetch(PDO::FETCH_ASSOC);
                if (!$r) continue;
                $stmt_c->execute(['id' => $id]);
                $cierres = $stmt_c->fetchAll(PDO::FETCH_ASSOC);
                $venta = 0;
                foreach ($cierres as $c) $venta += floatval($c['venta_total']);
                $stmt_log->execute([
                    'id_reserva' => $id, 'folio' => $SEDE . $id, 'venta' => $venta,
                    'datos' => json_encode(['motivo' => 'Migrada a otra sede', 'reserva' => $r, 'cierres' => $cierres], JSON_UNESCAPED_UNICODE),
                    'por' => $_SESSION['id'],
                ]);
                $del_c->execute(['id' => $id]);
                $del_r->execute(['id' => $id]);
                $n_res++;
                $n_cie += count($cierres);
            }
            foreach ($ids_visitas as $id) {
                $del_v->execute(['id' => $id]);
                $n_vis++;
            }
            $pdo->commit();
            $success = "Se eliminaron de esta sede $n_res reserva(s) con $n_cie cierre(s) y $n_vis visita(s). Las reservas quedaron respaldadas en el registro de eliminadas.";
        } catch (PDOException $e) {
            $pdo->rollBack();
            $error = 'No se pudo eliminar: ' . htmlspecialchars($e->getMessage());
        }
    }
}

// --- Listado del rango ---
$sql_rp = $rp_filtro > 0 ? " AND r.id_rp = :rp" : "";
$params = ['ini' => $ini, 'fin' => $fin] + ($rp_filtro > 0 ? ['rp' => $rp_filtro] : []);
$stmt = $pdo->prepare("SELECT r.*, u.nombre_completo AS nombre_rp, u.tipo_rp,
                              (SELECT COUNT(*) FROM cuentas_cerradas c WHERE c.id_reserva = r.id) AS num_cierres,
                              (SELECT COALESCE(SUM(c.venta_total), 0) FROM cuentas_cerradas c WHERE c.id_reserva = r.id) AS venta_cierres
                       FROM reservas r JOIN usuarios u ON r.id_rp = u.id
                       WHERE r.fecha_reserva >= :ini AND r.fecha_reserva < :fin$sql_rp
                       ORDER BY r.fecha_reserva, r.id");
$stmt->execute($params);
$lista_reservas = $stmt->fetchAll(PDO::FETCH_ASSOC);

$stmt = $pdo->prepare("SELECT DISTINCT u.id, u.nombre_completo FROM reservas r JOIN usuarios u ON r.id_rp = u.id
                       WHERE r.fecha_reserva >= :ini AND r.fecha_reserva < :fin ORDER BY u.nombre_completo");
$stmt->execute(['ini' => $ini, 'fin' => $fin]);
$rps_del_rango = $stmt->fetchAll(PDO::FETCH_ASSOC);

$stmt = $pdo->prepare("SELECT v.*, u.nombre_completo AS nombre_hostes FROM visitas v LEFT JOIN usuarios u ON v.id_hostes = u.id
                       WHERE v.fecha_hora >= :ini AND v.fecha_hora < :fin ORDER BY v.fecha_hora, v.id");
$stmt->execute(['ini' => $ini, 'fin' => $fin]);
$lista_visitas = $stmt->fetchAll(PDO::FETCH_ASSOC);

require_once '../includes/header.php';
?>

<div class="max-w-6xl mx-auto">
    <div class="mb-6 flex flex-col sm:flex-row sm:items-end sm:justify-between gap-3">
        <div>
            <h1 class="text-xl font-bold text-white">Migrar a otra sede · Exportar</h1>
            <p class="mt-1 text-sm text-neutral-500">Si una sede capturó en este sistema, aquí se exportan sus reservas y visitas para importarlas allá con su propia numeración.</p>
        </div>
        <div class="flex gap-2 text-sm">
            <span class="btn-amber py-2 px-4 rounded-xl font-semibold text-white">Exportar</span>
            <a href="importar_sede.php" class="btn-secondary py-2 px-4 rounded-xl font-medium text-neutral-300">Importar</a>
        </div>
    </div>

    <?php if ($error): ?><div class="alert-error rounded-xl px-4 py-3 mb-5 text-sm"><?php echo $error; ?></div><?php endif; ?>
    <?php if ($success): ?><div class="alert-success rounded-xl px-4 py-3 mb-5 text-sm"><?php echo $success; ?></div><?php endif; ?>

    <form method="GET" class="glass-card rounded-xl p-4 flex flex-col sm:flex-row items-end gap-3 mb-6">
        <div class="w-full sm:w-auto">
            <label for="desde" class="block text-xs font-semibold text-neutral-400 mb-1.5 uppercase tracking-wider">Turno desde</label>
            <input type="date" name="desde" id="desde" value="<?php echo $desde; ?>" class="input-premium rounded-xl w-full py-2 px-3 text-sm text-white">
        </div>
        <div class="w-full sm:w-auto">
            <label for="hasta" class="block text-xs font-semibold text-neutral-400 mb-1.5 uppercase tracking-wider">Turno hasta</label>
            <input type="date" name="hasta" id="hasta" value="<?php echo $hasta; ?>" class="input-premium rounded-xl w-full py-2 px-3 text-sm text-white">
        </div>
        <div class="w-full sm:w-auto sm:min-w-[14rem]">
            <label for="rp" class="block text-xs font-semibold text-neutral-400 mb-1.5 uppercase tracking-wider">RP</label>
            <select name="rp" id="rp" class="input-premium rounded-xl w-full py-2 px-3 text-sm text-white">
                <option value="0">Todos los RPs</option>
                <?php foreach ($rps_del_rango as $u): ?>
                    <option value="<?php echo $u['id']; ?>" <?php echo $rp_filtro == $u['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($u['nombre_completo']); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button type="submit" class="btn-secondary w-full sm:w-auto py-2 px-5 rounded-xl text-sm font-semibold text-white">Buscar</button>
        <p class="text-xs text-neutral-500 sm:ml-auto">Turno: <?php echo date('d/m/Y H:i', strtotime($ini)); ?> → <?php echo date('d/m/Y H:i', strtotime($fin) - 60); ?></p>
    </form>

    <form method="POST" id="form-sel">
        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
        <input type="hidden" name="accion" id="accion" value="exportar">
        <input type="hidden" name="desde" value="<?php echo $desde; ?>">
        <input type="hidden" name="hasta" value="<?php echo $hasta; ?>">
        <input type="hidden" name="rp" value="<?php echo $rp_filtro; ?>">

        <div class="glass-card rounded-2xl p-5 mb-6">
            <div class="flex items-center justify-between mb-3">
                <h2 class="text-sm font-semibold text-white">Reservas del turno (<?php echo count($lista_reservas); ?>)</h2>
                <label class="text-xs text-neutral-400 flex items-center gap-2"><input type="checkbox" checked onchange="marcarTodo('reservas[]', this.checked)" class="rounded"> Marcar todas</label>
            </div>
            <?php if (empty($lista_reservas)): ?>
                <p class="text-sm text-neutral-500">No hay reservas con fecha dentro de este turno.</p>
            <?php else: ?>
            <div class="overflow-x-auto">
            <table class="w-full text-sm whitespace-nowrap">
                <thead><tr class="text-xs text-neutral-500 uppercase tracking-wider"><th class="py-1 w-8"></th><th class="text-left px-2">Folio</th><th class="text-left px-2">Cliente</th><th class="text-left px-2">RP</th><th class="text-right px-2">Pers.</th><th class="text-left px-2">Fecha</th><th class="text-left px-2">Estado</th><th class="text-right px-2">Cierres</th><th class="text-right pl-2">Venta</th></tr></thead>
                <tbody class="divide-y divide-neutral-800/50 text-neutral-300">
                    <?php foreach ($lista_reservas as $r): ?>
                    <tr>
                        <td class="py-2"><input type="checkbox" name="reservas[]" value="<?php echo $r['id']; ?>" checked class="rounded"></td>
                        <td class="px-2 font-mono text-white"><?php echo $SEDE . $r['id']; ?></td>
                        <td class="px-2"><?php echo htmlspecialchars($r['nombre_cliente']); ?></td>
                        <td class="px-2"><?php echo htmlspecialchars($r['nombre_rp']); ?><?php if (!empty($r['tipo_rp'])): ?> <span class="text-neutral-500">(<?php echo htmlspecialchars($r['tipo_rp']); ?>)</span><?php endif; ?></td>
                        <td class="px-2 text-right"><?php echo intval($r['num_personas']); ?></td>
                        <td class="px-2"><?php echo date('d/m/Y H:i', strtotime($r['fecha_reserva'])); ?></td>
                        <td class="px-2"><?php echo htmlspecialchars(ucfirst($r['estado'])); ?></td>
                        <td class="px-2 text-right"><?php echo intval($r['num_cierres']); ?></td>
                        <td class="pl-2 text-right">$<?php echo number_format($r['venta_cierres'], 2); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </div>

        <div class="glass-card rounded-2xl p-5 mb-6">
            <div class="flex items-center justify-between mb-3">
                <h2 class="text-sm font-semibold text-white">Visitas sin reserva del turno (<?php echo count($lista_visitas); ?>)</h2>
                <label class="text-xs text-neutral-400 flex items-center gap-2"><input type="checkbox" onchange="marcarTodo('visitas[]', this.checked)" class="rounded"> Marcar todas</label>
            </div>
            <?php if (empty($lista_visitas)): ?>
                <p class="text-sm text-neutral-500">No hay visitas registradas en este turno.</p>
            <?php else: ?>
            <p class="text-xs text-neutral-500 mb-2">Las visitas no se filtran por RP: márcalas solo si las registró la hostess de la otra sede.</p>
            <div class="overflow-x-auto">
            <table class="w-full text-sm whitespace-nowrap">
                <thead><tr class="text-xs text-neutral-500 uppercase tracking-wider"><th class="py-1 w-8"></th><th class="text-left px-2">Hostess</th><th class="text-right px-2">Pers.</th><th class="text-left px-2">Concepto</th><th class="text-left px-2">Hora</th></tr></thead>
                <tbody class="divide-y divide-neutral-800/50 text-neutral-300">
                    <?php foreach ($lista_visitas as $v): ?>
                    <tr>
                        <td class="py-2"><input type="checkbox" name="visitas[]" value="<?php echo $v['id']; ?>" class="rounded"></td>
                        <td class="px-2"><?php echo htmlspecialchars($v['nombre_hostes'] ?? '—'); ?></td>
                        <td class="px-2 text-right"><?php echo intval($v['num_personas']); ?></td>
                        <td class="px-2"><?php echo htmlspecialchars($v['concepto']); ?></td>
                        <td class="px-2"><?php echo date('d/m/Y H:i', strtotime($v['fecha_hora'])); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <div class="glass-card rounded-2xl p-5">
                <h2 class="text-sm font-semibold text-white mb-1">Paso 1 · Descargar archivo</h2>
                <p class="text-xs text-neutral-500 mb-3">Se descarga un archivo JSON con las reservas marcadas, sus cierres de caja, las visitas marcadas y los nombres de los RPs y personal involucrados. Luego súbelo en la otra sede en <em>Migrar a otra sede · Importar</em>.</p>
                <button type="submit" onclick="document.getElementById('accion').value='exportar'" class="btn-amber py-2.5 px-5 rounded-xl text-sm font-semibold text-white">Descargar JSON</button>
            </div>
            <div class="glass-card rounded-2xl p-5 border-red-500/30">
                <h2 class="text-sm font-semibold text-white mb-1">Paso 3 · Ya importadas allá: eliminar de esta sede</h2>
                <p class="text-xs text-neutral-500 mb-3">Hazlo solo después de confirmar la importación en la otra sede, para que no cuenten dos veces. Las reservas marcadas se borran con sus cierres (queda un respaldo en el registro de eliminadas); las visitas marcadas se borran directamente.</p>
                <div class="flex flex-col sm:flex-row gap-3">
                    <input type="text" name="confirmar" placeholder="Escribe ELIMINAR" autocomplete="off" class="input-premium rounded-xl w-full sm:w-48 py-2 px-3 text-sm text-white uppercase">
                    <button type="submit" onclick="document.getElementById('accion').value='eliminar'; return confirm('Se eliminarán de esta sede las reservas y visitas marcadas. ¿Continuar?');" class="btn-secondary py-2.5 px-5 rounded-xl text-sm font-semibold text-red-300 hover:text-red-200">Eliminar seleccionadas</button>
                </div>
            </div>
        </div>
    </form>
</div>

<script>
function marcarTodo(nombre, marcado) {
    document.querySelectorAll('input[name="' + nombre + '"]').forEach(function (c) { c.checked = marcado; });
}
</script>

<?php require_once '../includes/footer.php'; ?>
