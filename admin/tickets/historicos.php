<?php
// admin/tickets/historicos.php - Historial de Tickets Cerrados
require_once '../../includes/config.php';
require_once '../../includes/auth_check.php';

if (!isset($_SESSION['usuario_id'])) {
    header('Location: ../../login.php');
    exit();
}

$rol_usuario = (int)($_SESSION['rol'] ?? 3);
if ($rol_usuario !== 1 && $rol_usuario !== 2) {
    $_SESSION['error'] = "❌ No tienes permiso para gestionar tickets.";
    header('Location: ../../index.php');
    exit();
}

// ============================================
// FILTROS
// ============================================
$filtro_categoria = $_GET['categoria'] ?? '';
$filtro_gestor = $_GET['gestor'] ?? '';
$filtro_buscar = trim($_GET['buscar'] ?? '');

// 🔒 REGLA DE ORO: En esta vista SOLO se muestran los cerrados
$where = ["t.estado = 'cerrado'"];
$params = [];

if (!empty($filtro_buscar)) {
    $where[] = "t.codigo LIKE ?";
    $params[] = '%' . $filtro_buscar . '%';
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
// ESTADÍSTICAS (KPIs de la vista actual)
// ============================================
// Para esta vista, el total es el total de cerrados
$stmt_kpi = $pdo->query("SELECT COUNT(*) as total FROM tickets WHERE estado = 'cerrado'");
$total_cerrados_global = $stmt_kpi->fetch(PDO::FETCH_ASSOC)['total'];

// Contar filtrados para mostrar en el header de la tabla
$stmt_filtrados = $pdo->prepare("SELECT COUNT(*) as total FROM tickets t $where_clause");
$stmt_filtrados->execute($params);
$total_filtrados = $stmt_filtrados->fetch(PDO::FETCH_ASSOC)['total'];

// ============================================
// LISTADO DE TICKETS (Cerrados)
// ============================================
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
        ORDER BY t.actualizado_el DESC"; // Ordenar por fecha de cierre/actualización

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$tickets = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Traer datos para los filtros
$categorias = $pdo->query("SELECT id, nombre FROM ticket_categorias WHERE activo = 1 ORDER BY nombre ASC")->fetchAll(PDO::FETCH_ASSOC);
$gestores = $pdo->query("SELECT u.id, u.nombre_completo FROM usuarios u INNER JOIN ticket_gestores tg ON tg.usuario_id = u.id WHERE tg.activo = 1 ORDER BY u.nombre_completo ASC")->fetchAll(PDO::FETCH_ASSOC);

// Mensajes de sesión
$mensaje = $_SESSION['mensaje'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['mensaje'], $_SESSION['error']);
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Histórico de Tickets | INTRANET</title>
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

        .btn-estadisticas { background: #3498db; color: white; }
        .btn-estadisticas:hover { background: #2980b9; color: white; }

        /* MENSAJES */
        .mensaje-exito { background: #d4edda; color: #155724; padding: 12px 18px; border-radius: 8px; margin-bottom: 20px; border: 1px solid #c3e6cb; }
        .mensaje-error { background: #f8d7da; color: #721c24; padding: 12px 18px; border-radius: 8px; margin-bottom: 20px; border: 1px solid #f5c6cb; }

        /* CARD TABLA */
        .card { background: white; border-radius: 12px; padding: 25px; margin-bottom: 30px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .card h2 { margin-bottom: 20px; border-left: 4px solid #27ae60; padding-left: 15px; font-size: 18px; display: flex; align-items: center; gap: 10px; justify-content: space-between; }
        .card h2 i { color: #27ae60; }
        .card h2 span { font-size: 13px; font-weight: 400; color: #7f8c8d; }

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
        .badge-cerrado { background: #d5f5e3; color: #1a7a3a; border: 1px solid #27ae60; }

        .gestor-asignado { display: inline-flex; align-items: center; gap: 5px; font-size: 12px; color: #1a5276; font-weight: 600; background: #e8f0fe; padding: 4px 10px; border-radius: 12px; }

        /* BOTÓN VER */
        .btn-ver { background: #3498db; color: white; padding: 6px 12px; border-radius: 6px; text-decoration: none; font-size: 12px; display: inline-flex; align-items: center; gap: 5px; transition: 0.3s; border: none; cursor: pointer; }
        .btn-ver:hover { background: #2980b9; }

        /* EMPTY STATE */
        .empty-state { text-align: center; padding: 30px; color: #7f8c8d; }
        .empty-state i { font-size: 40px; color: #d3d3d3; margin-bottom: 10px; }

        @media (max-width: 768px) {
            .header .container { flex-direction: column; gap: 15px; text-align: center; }
            .header-actions { justify-content: center; width: 100%; flex-direction: column; }
            .btn-volver { width: 100%; justify-content: center; }
            .filtros-fila { flex-direction: column; }
            .filtro-grupo { width: 100%; }
            .btn-filtrar, .btn-limpiar { width: 100%; justify-content: center; }
            .card h2 { flex-direction: column; align-items: flex-start; }
        }
    </style>
</head>
<body>
    <header class="header">
        <div class="container">
            <div class="logo">
                <img src="../../uploads/logo/30-años-blanco.webp" alt="logo intranet" style="display: flex; width: 130px;">
                <small style="color: #8aa8b8;">| Histórico</small>
            </div>
            
            <div class="header-actions">
                <a href="estadisticas.php" class="btn-volver btn-estadisticas">
                    <i class="fas fa-chart-line"></i> Estadísticas
                </a>
                <a href="index.php" class="btn-volver">
                    <i class="fas fa-arrow-left"></i> Volver a Activos
                </a>
            </div>
        </div>
    </header>

    <div class="container">
        <?php if ($mensaje): ?><div class="mensaje-exito"><i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($mensaje); ?></div><?php endif; ?>
        <?php if ($error): ?><div class="mensaje-error"><i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error); ?></div><?php endif; ?>

        <!-- LISTA -->
        <div class="card">
            <h2>
                <div><i class="fas fa-archive"></i> Histórico de Tickets</div>
                <span><?php echo $total_filtrados; ?> de <?php echo $total_cerrados_global; ?> cerrados</span>
            </h2>

            <!-- Filtros (Sin filtro de estado porque todos son cerrados) -->
            <div class="filtros-container">
                <form method="GET" action="">
                    <div class="filtros-fila">
                        <div class="filtro-grupo">
                            <label>Buscar Código</label>
                            <input type="text" name="buscar" value="<?php echo htmlspecialchars($filtro_buscar); ?>" placeholder="Ej: TK-0001">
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
                            <a href="historicos.php" class="btn-limpiar"><i class="fas fa-times"></i> Limpiar</a>
                        </div>
                    </div>
                </form>
            </div>

            <!-- Tabla -->
            <?php if (empty($tickets)): ?>
                <div class="empty-state">
                    <i class="fas fa-archive"></i>
                    <p>No hay tickets cerrados que coincidan con la búsqueda.</p>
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
                                <th>Creado el</th>
                                <th>Estado</th>
                                <th>Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($tickets as $t): ?>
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
                                    <td><?php echo date('d/m/Y H:i', strtotime($t['creado_el'])); ?></td>
                                    <td><span class="badge badge-cerrado"><i class="fas fa-check-circle"></i> Cerrado</span></td>
                                    <td>
                                        <a href="ver.php?id=<?php echo $t['id']; ?>" class="btn-ver"><i class="fas fa-eye"></i> Ver</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</body>
</html>