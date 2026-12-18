<?php
// admin/tickets/index.php - Panel de Administración de Tickets (Solo Activos)
require_once '../../includes/config.php';
require_once '../../includes/auth_check.php';

// ✅ VERIFICAR ACCESO: Administradores (rol_id = 1) o Supervisores (rol_id = 2)
if (!isset($_SESSION['usuario_id'])) {
    header('Location: ../login.php');
    exit();
}

$rol_usuario = $_SESSION['rol'] ?? 3;
$usuario_id  = $_SESSION['usuario_id'];

if ($rol_usuario != 1 && $rol_usuario != 2) {
    $_SESSION['error'] = "❌ No tienes permiso para Gestionar Tickets";
    header('Location: ../../index.php');
    exit();
}

// ============================================
// ✅ ¿PUEDE VER ESTADÍSTICAS? (admin o emails autorizados)
// ============================================
$stmt_email = $pdo->prepare("SELECT email FROM usuarios WHERE id = ?");
$stmt_email->execute([$usuario_id]);
$email_usuario = $stmt_email->fetchColumn() ?: '';

$es_admin = ($rol_usuario === 1);

// 🆕 Lista de emails autorizados para ver estadísticas
$emails_autorizados = [
    'sistemas@armotor.com',      // Edward
    // 'otro@armotor.com',        // Agregar más aquí si es necesario
];

$es_autorizado = in_array($email_usuario, $emails_autorizados);
$puede_ver_estadisticas = $es_admin || $es_autorizado;

// ============================================
// FUNCIÓN PARA CALCULAR EL TIEMPO RESTANTE (SLA)
// ============================================
function calcularTiempoRestante($fecha_limite, $estado) {
    if ($estado === 'cerrado') return null;
    if (empty($fecha_limite)) return null;
    
    $ahora = new DateTime();
    $limite = new DateTime($fecha_limite);
    
    if ($ahora > $limite) {
        $diferencia = $ahora->diff($limite);
        $minutos_vencido = ($diferencia->days * 24 * 60) + ($diferencia->h * 60) + $diferencia->i;
        return ['texto' => 'Vencido hace ' . $minutos_vencido . ' min', 'clase' => 'vencido'];
    }
    
    $diferencia = $ahora->diff($limite);
    $minutos = ($diferencia->days * 24 * 60) + ($diferencia->h * 60) + $diferencia->i;
    
    if ($minutos <= 5) {
        return ['texto' => '¡Quedan ' . $minutos . ' min!', 'clase' => 'urgente'];
    }
    if ($minutos <= 15) {
        return ['texto' => 'Quedan ' . $minutos . ' min', 'clase' => 'advertencia'];
    }
    return ['texto' => 'Quedan ' . $minutos . ' min', 'clase' => 'a-tiempo'];
}

// ============================================
// FILTROS
// ============================================
$filtro_estado = $_GET['estado'] ?? '';
$filtro_categoria = $_GET['categoria'] ?? '';
$filtro_gestor = $_GET['gestor'] ?? '';
$filtro_buscar = trim($_GET['buscar'] ?? '');

$where = ["t.estado != 'cerrado'"];
$params = [];

if (!empty($filtro_buscar)) {
    $where[] = "t.codigo LIKE ?";
    $params[] = '%' . $filtro_buscar . '%';
}
if (!empty($filtro_estado)) {
    $where[] = "t.estado = ?";
    $params[] = $filtro_estado;
}
if (!empty($filtro_categoria)) {
    $where[] = "t.categoria_id = ?";
    $params[] = $filtro_categoria;
}
if (!empty($filtro_gestor)) {
    if ($filtro_gestor === 'sin_asignar') {
        $where[] = "t.gestor_id IS NULL";
    } elseif (is_numeric($filtro_gestor)) {
        $where[] = "t.gestor_id = ?";
        $params[] = $filtro_gestor;
    }
}

$where_clause = !empty($where) ? "WHERE " . implode(" AND ", $where) : "";

// ============================================
// PAGINACIÓN
// ============================================
$por_pagina = 10;
$pagina_actual = isset($_GET['pagina']) ? max(1, intval($_GET['pagina'])) : 1;

// Contar total con filtros aplicados
$sql_count = "SELECT COUNT(*) as total FROM tickets t $where_clause";
$stmt_count = $pdo->prepare($sql_count);
$stmt_count->execute($params);
$total_registros = $stmt_count->fetch(PDO::FETCH_ASSOC)['total'] ?? 0;

$total_paginas = max(1, ceil($total_registros / $por_pagina));

if ($pagina_actual > $total_paginas) {
    $pagina_actual = $total_paginas;
}

$offset = ($pagina_actual - 1) * $por_pagina;

// ============================================
// ESTADÍSTICAS (KPIs)
// ============================================
$stmt_kpi_activos = $pdo->query("
    SELECT 
        COUNT(*) as total,
        SUM(CASE WHEN estado = 'abierto' THEN 1 ELSE 0 END) as abiertos,
        SUM(CASE WHEN estado = 'en_proceso' THEN 1 ELSE 0 END) as en_proceso
    FROM tickets 
    WHERE estado != 'cerrado'
");
$kpis_activos = $stmt_kpi_activos->fetch(PDO::FETCH_ASSOC);

$stmt_kpi_cerrados = $pdo->query("SELECT COUNT(*) as total FROM tickets WHERE estado = 'cerrado'");
$total_cerrados = $stmt_kpi_cerrados->fetch(PDO::FETCH_ASSOC)['total'];

// ============================================
// LISTADO DE TICKETS (PAGINADO)
// ============================================
// ⚠️ IMPORTANTE: ORDER BY ... t.id ASC para que el orden sea determinístico.
// Si no, cuando varios tickets tienen la misma fecha, MySQL puede devolverlos en cualquier orden
// y repetirlos entre páginas.
$sql = "SELECT t.*, 
               u.nombre_completo as usuario_nombre, 
               c.nombre as categoria_nombre,
               g.nombre_completo as gestor_nombre,
               (SELECT COUNT(*) FROM ticket_adjuntos WHERE ticket_id = t.id) as total_adjuntos
        FROM tickets t
        LEFT JOIN usuarios u ON t.usuario_id = u.id
        LEFT JOIN ticket_categorias c ON t.categoria_id = c.id
        LEFT JOIN usuarios g ON t.gestor_id = g.id
        $where_clause
        ORDER BY 
            CASE t.estado 
                WHEN 'abierto' THEN 1 
                WHEN 'en_proceso' THEN 2 
            END, 
            t.creado_el DESC,
            t.id ASC
        LIMIT $por_pagina OFFSET $offset";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$tickets = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ============================================
// HELPER: URL con página preservando filtros
// ============================================
function url_con_pagina($pagina) {
    $params = $_GET;
    $params['pagina'] = $pagina;
    return '?' . http_build_query($params);
}

// Traer datos para los filtros
$categorias = $pdo->query("SELECT id, nombre FROM ticket_categorias WHERE activo = 1 ORDER BY nombre ASC")->fetchAll(PDO::FETCH_ASSOC);
$gestores = $pdo->query("SELECT u.id, u.nombre_completo FROM usuarios u INNER JOIN ticket_gestores tg ON tg.usuario_id = u.id WHERE tg.activo = 1 ORDER BY u.nombre_completo ASC")->fetchAll(PDO::FETCH_ASSOC);

$mensaje = $_SESSION['mensaje'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['mensaje'], $_SESSION['error']);
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Soporte Técnico | INTRANET</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Poppins', sans-serif; background: #d3d3d3; color: #2c3e50; }
        .container { max-width: 1300px; margin: 0 auto; padding: 20px; }

        /* HEADER */
        .header { background: #12232b; margin-bottom: 30px; border-bottom: 3px solid #173742; }
        .header .container { display: flex; justify-content: space-between; align-items: center; }
        .logo h1 { color: white; font-size: 24px; font-weight: 700; margin: 0; }
        .logo small { color: #8aa8b8; font-size: 14px; font-weight: 300; }
        
        .header-actions { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
        
        .btn-volver { background: #445960; color: white; padding: 10px 20px; text-decoration: none; border-radius: 8px; transition: all 0.3s ease; font-size: 14px; display: inline-flex; align-items: center; gap: 8px; border: none; cursor: pointer; }
        .btn-volver:hover { background: #ffc107; color: #12232b; transform: translateY(-2px); }
        
        .btn-gestor { background: #7f8d7f; color: white; }
        .btn-gestor:hover { background: #9bb09b; color: white; }
        .btn-estadisticas { background: #3498db; color: white; }
        .btn-estadisticas:hover { background: #2980b9; color: white; }

        /* MENSAJES */
        .mensaje-exito { background: #d4edda; color: #155724; padding: 12px 18px; border-radius: 8px; margin-bottom: 20px; border: 1px solid #c3e6cb; transition: opacity 0.5s ease; }
        .mensaje-error { background: #f8d7da; color: #721c24; padding: 12px 18px; border-radius: 8px; margin-bottom: 20px; border: 1px solid #f5c6cb; transition: opacity 0.5s ease; }

        /* DASHBOARD */
        .dashboard-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px; margin-bottom: 30px; }
        .card-dashboard { background: white; border-radius: 12px; padding: 25px 20px; text-align: center; box-shadow: 0 2px 10px rgba(0,0,0,0.1); transition: transform 0.3s; text-decoration: none; color: inherit; display: block; }
        .card-dashboard:hover { transform: translateY(-5px); }
        .card-dashboard .icon { width: 50px; height: 50px; border-radius: 12px; display: flex; align-items: center; justify-content: center; margin: 0 auto 12px; }
        .card-dashboard .icon.total { background: #e8f0fe; color: #173742; }
        .card-dashboard .icon.abiertos { background: #fff3cd; color: #f39c12; }
        .card-dashboard .icon.proceso { background: #d6eaf8; color: #3498db; }
        .card-dashboard .icon.cerrados { background: #d5f5e3; color: #27ae60; }
        .card-dashboard .icon i { font-size: 24px; }
        .card-dashboard .numero { font-size: 32px; font-weight: 700; color: #12232b; }
        .card-dashboard .label { font-size: 14px; color: #7f8c8d; margin-top: 5px; }

        /* CARD TABLA */
        .card { background: white; border-radius: 12px; padding: 25px; margin-bottom: 30px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .card h2 { margin-bottom: 20px; border-left: 4px solid #173742; padding-left: 15px; font-size: 18px; display: flex; align-items: center; gap: 10px; }
        .card h2 i { color: #173742; }

        /* FILTROS */
        .filtros-container { background: #f8f9fa; padding: 15px; border-radius: 10px; margin-bottom: 20px; border: 1px solid #e9ecef; }
        .filtros-fila { display: flex; gap: 15px; flex-wrap: wrap; align-items: flex-end; }
        .filtro-grupo { flex: 1; min-width: 160px; display: flex; flex-direction: column; gap: 5px; }
        .filtro-grupo label { font-size: 12px; font-weight: 600; color: #445960; text-transform: uppercase; }
        .filtro-grupo input, .filtro-grupo select { padding: 10px; border: 1px solid #ccc; border-radius: 6px; font-family: 'Poppins', sans-serif; font-size: 13px; }
        .btn-filtrar { background: #173742; color: white; border: none; padding: 10px 20px; border-radius: 6px; cursor: pointer; font-weight: 500; font-size: 13px; transition: 0.3s; height: 40px; }
        .btn-filtrar:hover { background: #445960; }
        .btn-limpiar { background: #e2e6ea; color: #2c3e50; padding: 10px 20px; border-radius: 6px; text-decoration: none; font-weight: 500; font-size: 13px; height: 40px; display: inline-flex; align-items: center; }
        .btn-limpiar:hover { background: #d1d5d9; }

        /* TABLA */
        .table-responsive { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 12px 15px; text-align: left; border-bottom: 1px solid #f0f0f0; font-size: 13px; vertical-align: middle; }
        th { background: #12232b; color: white; font-weight: 600; }
        tr:hover { background: #f8f9fa; }

        /* BADGES */
        .badge { padding: 4px 12px; border-radius: 20px; font-size: 11px; font-weight: 600; display: inline-block; }
        .badge-abierto { background: #fef9e7; color: #7f6000; border: 1px solid #f39c12; }
        .badge-en_proceso { background: #d6eaf8; color: #1a5276; border: 1px solid #3498db; }

        .gestor-asignado { display: inline-flex; align-items: center; gap: 5px; font-size: 12px; color: #1a5276; font-weight: 600; background: #e8f0fe; padding: 4px 10px; border-radius: 12px; }

        /* ESTILOS DE TIEMPO SLA */
        .tiempo-badge { display: inline-flex; align-items: center; gap: 5px; padding: 4px 10px; border-radius: 12px; font-size: 11px; font-weight: 600; white-space: nowrap; }
        .tiempo-badge.a-tiempo { background: #d5f5e3; color: #1a7a3a; border: 1px solid #27ae60; }
        .tiempo-badge.advertencia { background: #fef9e7; color: #7f6000; border: 1px solid #f39c12; }
        .tiempo-badge.urgente { background: #fadbd8; color: #922b21; border: 1px solid #e74c3c; animation: pulse 1.5s infinite; }
        .tiempo-badge.vencido { background: #e74c3c; color: white; border: 1px solid #c0392b; }
        
        @keyframes pulse {
            0% { opacity: 1; }
            50% { opacity: 0.6; }
            100% { opacity: 1; }
        }

        /* BOTÓN VER */
        .btn-ver { background: #3498db; color: white; padding: 6px 12px; border-radius: 6px; text-decoration: none; font-size: 12px; display: inline-flex; align-items: center; gap: 5px; transition: 0.3s; border: none; cursor: pointer; }
        .btn-ver:hover { background: #2980b9; }

        /* EMPTY STATE */
        .empty-state { text-align: center; padding: 30px; color: #7f8c8d; }
        .empty-state i { font-size: 40px; color: #d3d3d3; margin-bottom: 10px; }

        /* ===== PAGINACIÓN ===== */
        .paginacion { display: flex; justify-content: center; align-items: center; gap: 6px; flex-wrap: wrap; margin-top: 25px; padding-top: 20px; border-top: 1px solid #f0f0f0; }
        .pag-btn { min-width: 38px; height: 38px; padding: 0 10px; display: inline-flex; align-items: center; justify-content: center; background: white; border: 1.5px solid #e0e0e0; border-radius: 8px; color: #2c3e50; font-size: 13px; font-weight: 600; text-decoration: none; transition: all 0.25s ease; cursor: pointer; }
        .pag-btn:hover:not(.disabled):not(.activa) { background: #f8f9fa; border-color: #173742; color: #173742; transform: translateY(-2px); }
        .pag-btn.activa { background: linear-gradient(135deg, #173742, #1a4a55); border-color: #173742; color: white; cursor: default; }
        .pag-btn.disabled { opacity: 0.35; cursor: not-allowed; background: #f8f9fa; color: #b0b0b0; }
        .pag-btn.pag-nav { background: #f8f9fa; color: #445960; }
        .pag-btn.pag-nav:hover:not(.disabled) { background: #173742; color: white; border-color: #173742; }
        .pag-ellipsis { color: #b0b0b0; font-weight: 700; padding: 0 4px; }
        .pag-info { margin-left: 12px; font-size: 12.5px; color: #7f8c8d; }
        .pag-info strong { color: #173742; }

        @media (max-width: 768px) {
            .header .container { flex-direction: column; gap: 15px; text-align: center; }
            .header-actions { justify-content: center; width: 100%; flex-direction: column; }
            .btn-volver { width: 100%; justify-content: center; }
            .dashboard-cards { grid-template-columns: repeat(2, 1fr); }
            .filtros-fila { flex-direction: column; }
            .filtro-grupo { width: 100%; }
            .btn-filtrar, .btn-limpiar { width: 100%; justify-content: center; }
            .paginacion { gap: 4px; }
            .pag-btn { min-width: 34px; height: 34px; font-size: 12px; padding: 0 8px; }
            .pag-ellipsis { padding: 0 2px; }
            .pag-info { width: 100%; text-align: center; margin-left: 0; margin-top: 10px; }
        }
    </style>
</head>
<body>
    <header class="header">
        <div class="container">
            <div class="logo">
                <img src="../../uploads/logo/30-años-blanco.webp" alt="logo intranet" style="display: flex; width: 130px;">
                <small style="color: #8aa8b8;">| Soporte Técnico</small>
            </div>
            
            <div class="header-actions">
                <?php if ($puede_ver_estadisticas): ?>
                    <a href="estadisticas.php" class="btn-volver btn-estadisticas">
                        <i class="fas fa-chart-line"></i> Estadísticas
                    </a>
                <?php else: ?>
                    <span class="btn-volver btn-estadisticas" style="opacity: 0.4; cursor: not-allowed; pointer-events: none;" title="Solo administradores y autorizados">
                        <i class="fas fa-chart-line"></i> Estadísticas
                    </span>
                <?php endif; ?>

                <?php if ($rol_usuario === 1): ?>
                    <a href="gestores.php" class="btn-volver btn-gestor">
                        <i class="fas fa-users-cog"></i> Gestionar Gestores
                    </a>
                <?php endif; ?>
                
                <a href="../index.php" class="btn-volver">
                    <i class="fas fa-arrow-left"></i> Volver al Panel
                </a>
            </div>
        </div>
    </header>

    <div class="container">
        <?php if ($mensaje): ?><div class="mensaje-exito" id="mensajeExito"><i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($mensaje); ?></div><?php endif; ?>
        <?php if ($error): ?><div class="mensaje-error" id="mensajeError"><i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error); ?></div><?php endif; ?>

        <!-- KPIs -->
        <div class="dashboard-cards">
            <a href="?estado=" class="card-dashboard">
                <div class="icon total"><i class="fas fa-ticket-alt"></i></div>
                <div class="numero"><?php echo $kpis_activos['total'] ?? 0; ?></div>
                <div class="label">Total Activos</div>
            </a>
            <a href="?estado=abierto" class="card-dashboard">
                <div class="icon abiertos"><i class="fas fa-folder-open"></i></div>
                <div class="numero"><?php echo $kpis_activos['abiertos'] ?? 0; ?></div>
                <div class="label">Abiertos</div>
            </a>
            <a href="?estado=en_proceso" class="card-dashboard">
                <div class="icon proceso"><i class="fas fa-spinner"></i></div>
                <div class="numero"><?php echo $kpis_activos['en_proceso'] ?? 0; ?></div>
                <div class="label">En Proceso</div>
            </a>
            <a href="historicos.php" class="card-dashboard">
                <div class="icon cerrados"><i class="fas fa-archive"></i></div>
                <div class="numero"><?php echo $total_cerrados; ?></div>
                <div class="label">Histórico (Cerrados)</div>
            </a>
        </div>

        <!-- LISTA -->
        <div class="card">
            <h2>
                <i class="fas fa-list"></i> Gestión de Tickets
                <span style="font-size: 13px; font-weight: 400; color: #7f8c8d;">
                    (<?php echo $total_registros; ?> en total
                    <?php if ($total_paginas > 1): ?>
                        · mostrando <?php echo $offset + 1; ?>–<?php echo min($offset + $por_pagina, $total_registros); ?>
                    <?php endif; ?>)
                </span>
            </h2>

            <!-- Filtros -->
            <div class="filtros-container">
                <form method="GET" action="">
                    <div class="filtros-fila">
                        <div class="filtro-grupo">
                            <label>Buscar Código</label>
                            <input type="text" name="buscar" value="<?php echo htmlspecialchars($filtro_buscar); ?>" placeholder="Ej: TK-0001">
                        </div>
                        <div class="filtro-grupo">
                            <label>Estado</label>
                            <select name="estado">
                                <option value="">Todos los activos</option>
                                <option value="abierto" <?php echo $filtro_estado === 'abierto' ? 'selected' : ''; ?>>Abiertos</option>
                                <option value="en_proceso" <?php echo $filtro_estado === 'en_proceso' ? 'selected' : ''; ?>>En Proceso</option>
                            </select>
                        </div>
                        <div class="filtro-grupo">
                            <label>Categoría</label>
                            <select name="categoria">
                                <option value="">Todas</option>
                                <?php foreach ($categorias as $cat): ?>
                                    <option value="<?php echo $cat['id']; ?>" <?php echo $filtro_categoria == $cat['id'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($cat['nombre']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="filtro-grupo">
                            <label>Gestor</label>
                            <select name="gestor">
                                <option value="">Todos</option>
                                <option value="sin_asignar" <?php echo $filtro_gestor === 'sin_asignar' ? 'selected' : ''; ?>>⚠️ Sin asignar</option>
                                <?php foreach ($gestores as $g): ?>
                                    <option value="<?php echo $g['id']; ?>" <?php echo $filtro_gestor == $g['id'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($g['nombre_completo']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div style="display: flex; gap: 10px;">
                            <button type="submit" class="btn-filtrar"><i class="fas fa-filter"></i> Filtrar</button>
                            <a href="index.php" class="btn-limpiar"><i class="fas fa-times"></i> Limpiar</a>
                        </div>
                    </div>
                </form>
            </div>

            <!-- Tabla -->
            <?php if (empty($tickets)): ?>
                <div class="empty-state">
                    <i class="fas fa-ticket-alt"></i>
                    <p>No hay tickets activos que coincidan con la búsqueda.</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table>
                        <thead>
                            <tr>
                                <th>Código</th>
                                <th>Categoría</th>
                                <th>Solicitante</th>
                                <th>Gestor</th>
                                <th>Tiempo SLA</th>
                                <th>Fecha</th>
                                <th>Estado</th>
                                <th>Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($tickets as $t): 
                                $badge_class = 'badge-' . $t['estado'];
                                $estado_texto = str_replace('_', ' ', ucfirst($t['estado']));
                                $tiempo = calcularTiempoRestante($t['fecha_limite'], $t['estado']);
                            ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($t['codigo']); ?></strong></td>
                                    <td><?php echo htmlspecialchars($t['categoria_nombre'] ?? 'Sin categoría'); ?></td>
                                    <td><?php echo htmlspecialchars($t['usuario_nombre']); ?></td>
                                    <td>
                                        <?php if ($t['gestor_nombre']): ?>
                                            <span class="gestor-asignado"><i class="fas fa-user-check"></i> <?php echo htmlspecialchars($t['gestor_nombre']); ?></span>
                                        <?php else: ?>
                                            <span style="color: #e74c3c; font-size: 12px; font-weight: 600;">⚠️ Sin asignar</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($tiempo): ?>
                                            <span class="tiempo-badge <?php echo $tiempo['clase']; ?>">
                                                <i class="fas fa-clock"></i> <?php echo $tiempo['texto']; ?>
                                            </span>
                                        <?php else: ?>
                                            <span style="color: #7f8c8d; font-size: 11px;">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo date('d/m/Y H:i', strtotime($t['creado_el'])); ?></td>
                                    <td><span class="badge <?php echo $badge_class; ?>"><?php echo $estado_texto; ?></span></td>
                                    <td>
                                        <a href="ver.php?id=<?php echo $t['id']; ?>" class="btn-ver"><i class="fas fa-eye"></i> Ver</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <!-- ===== PAGINACIÓN ===== -->
                <?php if ($total_paginas > 1): ?>
                    <div class="paginacion">
                        <?php if ($pagina_actual > 1): ?>
                            <a href="<?php echo url_con_pagina(1); ?>" class="pag-btn pag-nav" title="Primera">
                                <i class="fas fa-angle-double-left"></i>
                            </a>
                            <a href="<?php echo url_con_pagina($pagina_actual - 1); ?>" class="pag-btn pag-nav" title="Anterior">
                                <i class="fas fa-angle-left"></i>
                            </a>
                        <?php else: ?>
                            <span class="pag-btn pag-nav disabled"><i class="fas fa-angle-double-left"></i></span>
                            <span class="pag-btn pag-nav disabled"><i class="fas fa-angle-left"></i></span>
                        <?php endif; ?>

                        <?php
                        $rango = 2;
                        $inicio = max(1, $pagina_actual - $rango);
                        $fin = min($total_paginas, $pagina_actual + $rango);

                        if ($inicio > 1) {
                            echo '<a href="' . url_con_pagina(1) . '" class="pag-btn">1</a>';
                            if ($inicio > 2) echo '<span class="pag-ellipsis">...</span>';
                        }

                        for ($i = $inicio; $i <= $fin; $i++) {
                            $clase = $i == $pagina_actual ? 'pag-btn activa' : 'pag-btn';
                            echo '<a href="' . url_con_pagina($i) . '" class="' . $clase . '">' . $i . '</a>';
                        }

                        if ($fin < $total_paginas) {
                            if ($fin < $total_paginas - 1) echo '<span class="pag-ellipsis">...</span>';
                            echo '<a href="' . url_con_pagina($total_paginas) . '" class="pag-btn">' . $total_paginas . '</a>';
                        }
                        ?>

                        <?php if ($pagina_actual < $total_paginas): ?>
                            <a href="<?php echo url_con_pagina($pagina_actual + 1); ?>" class="pag-btn pag-nav" title="Siguiente">
                                <i class="fas fa-angle-right"></i>
                            </a>
                            <a href="<?php echo url_con_pagina($total_paginas); ?>" class="pag-btn pag-nav" title="Última">
                                <i class="fas fa-angle-double-right"></i>
                            </a>
                        <?php else: ?>
                            <span class="pag-btn pag-nav disabled"><i class="fas fa-angle-right"></i></span>
                            <span class="pag-btn pag-nav disabled"><i class="fas fa-angle-double-right"></i></span>
                        <?php endif; ?>

                        <div class="pag-info">
                            Página <strong><?php echo $pagina_actual; ?></strong> de <strong><?php echo $total_paginas; ?></strong>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

    <!-- ============================================ -->
    <!-- SCRIPT PARA OCULTAR NOTIFICACIONES (2 SEG) -->
    <!-- ============================================ -->
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const mensajeExito = document.getElementById('mensajeExito');
            const mensajeError = document.getElementById('mensajeError');

            if (mensajeExito) {
                setTimeout(function() {
                    mensajeExito.style.opacity = '0';
                    setTimeout(function() {
                        mensajeExito.remove();
                    }, 500);
                }, 2000);
            }

            if (mensajeError) {
                setTimeout(function() {
                    mensajeError.style.opacity = '0';
                    setTimeout(function() {
                        mensajeError.remove();
                    }, 500);
                }, 2000);
            }
        });
    </script>
</body>
</html>