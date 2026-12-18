<?php
// aplicaciones/otros/sistemas/index.php - Panel de Tickets del Usuario (con Paginación)
require_once '../../../includes/config.php';
require_once '../../../includes/auth_check.php';

if (!isset($_SESSION['usuario_id'])) {
    header('Location: ../../../login.php');
    exit();
}

$usuario_id = $_SESSION['usuario_id'];

// Mensajes de sesión (ej. después de crear un ticket)
$mensaje = $_SESSION['mensaje'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['mensaje'], $_SESSION['error']);

// ============================================
// ESTADÍSTICAS PERSONALES DEL USUARIO
// ============================================
$stmt_kpi = $pdo->prepare("
    SELECT 
        COUNT(*) as total,
        SUM(CASE WHEN estado = 'abierto' THEN 1 ELSE 0 END) as abiertos,
        SUM(CASE WHEN estado = 'en_proceso' THEN 1 ELSE 0 END) as en_proceso,
        SUM(CASE WHEN estado = 'cerrado' THEN 1 ELSE 0 END) as cerrados
    FROM tickets
    WHERE usuario_id = ?
");
$stmt_kpi->execute([$usuario_id]);
$kpis = $stmt_kpi->fetch(PDO::FETCH_ASSOC);

// ============================================
// PAGINACIÓN
// ============================================
$por_pagina = 5; // 🆕 5 tickets por página
$pagina_actual = isset($_GET['pagina']) ? max(1, intval($_GET['pagina'])) : 1;

// Contar total de tickets del usuario
$stmt_total = $pdo->prepare("SELECT COUNT(*) as total FROM tickets WHERE usuario_id = ?");
$stmt_total->execute([$usuario_id]);
$total_registros = $stmt_total->fetch(PDO::FETCH_ASSOC)['total'] ?? 0;

$total_paginas = max(1, ceil($total_registros / $por_pagina));

if ($pagina_actual > $total_paginas) {
    $pagina_actual = $total_paginas;
}

$offset = ($pagina_actual - 1) * $por_pagina;

// ============================================
// LISTADO DE TICKETS DEL USUARIO (PAGINADO)
// ============================================
// ⚠️ IMPORTANTE: ORDER BY t.creado_el DESC, t.id ASC para que el orden sea determinístico.
// Si no, cuando varios tickets tienen la misma fecha, MySQL puede devolverlos en cualquier orden
// y repetirlos entre páginas.
$stmt_tickets = $pdo->prepare("
    SELECT t.*, c.nombre as categoria_nombre 
    FROM tickets t
    LEFT JOIN ticket_categorias c ON t.categoria_id = c.id
    WHERE t.usuario_id = ?
    ORDER BY t.creado_el DESC, t.id ASC
    LIMIT $por_pagina OFFSET $offset
");
$stmt_tickets->execute([$usuario_id]);
$tickets = $stmt_tickets->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mis Tickets | Soporte Técnico</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        /* ===== ESTILOS GENERALES ===== */
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Poppins', sans-serif; background: #d3d3d3; color: #2c3e50; padding-bottom: 40px; }
        .container { max-width: 1200px; margin: 0 auto; padding: 20px; }

        /* ===== HEADER ===== */
        .header { background: #12232b; margin-bottom: 30px; border-bottom: 3px solid #173742; }
        .header .container { display: flex; justify-content: space-between; align-items: center; max-width: 1200px; }
        .logo h1 { color: white; font-size: 24px; font-weight: 700; margin: 0; }
        .logo small { color: #8aa8b8; font-size: 14px; font-weight: 300; }
        .btn-volver { background: #445960; color: white; padding: 10px 20px; text-decoration: none; border-radius: 8px; transition: all 0.3s ease; font-size: 14px; display: inline-flex; align-items: center; gap: 8px; }
        .btn-volver:hover { background: #ffc107; color: #12232b; transform: translateY(-2px); }

        /* ===== MENSAJES ===== */
        .mensaje-exito { background: #d4edda; color: #155724; padding: 12px 18px; border-radius: 8px; margin-bottom: 20px; border: 1px solid #c3e6cb; transition: opacity 0.5s ease; }
        .mensaje-error { background: #f8d7da; color: #721c24; padding: 12px 18px; border-radius: 8px; margin-bottom: 20px; border: 1px solid #f5c6cb; }

        /* ===== BOTÓN CREAR ===== */
        .top-actions { display: flex; justify-content: space-between; align-items: center; margin-bottom: 25px; flex-wrap: wrap; gap: 15px; }
        .top-actions h2 { font-size: 20px; color: #12232b; }
        .btn-crear { background: #173742; color: white; padding: 12px 24px; border-radius: 8px; text-decoration: none; font-weight: 600; font-size: 14px; display: inline-flex; align-items: center; gap: 8px; transition: 0.3s; box-shadow: 0 4px 10px rgba(23,55,66,0.2); }
        .btn-crear:hover { background: #445960; transform: translateY(-2px); }

        /* ===== DASHBOARD CARDS ===== */
        .dashboard-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 15px; margin-bottom: 30px; }
        .card-dashboard { background: white; border-radius: 12px; padding: 20px 15px; text-align: center; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .card-dashboard .icon { width: 45px; height: 45px; border-radius: 10px; display: flex; align-items: center; justify-content: center; margin: 0 auto 10px; }
        .card-dashboard .icon.total { background: #e8f0fe; color: #173742; }
        .card-dashboard .icon.abiertos { background: #fff3cd; color: #f39c12; }
        .card-dashboard .icon.proceso { background: #d6eaf8; color: #3498db; }
        .card-dashboard .icon.cerrados { background: #d5f5e3; color: #27ae60; }
        .card-dashboard .numero { font-size: 28px; font-weight: 700; color: #12232b; }
        .card-dashboard .label { font-size: 13px; color: #7f8c8d; margin-top: 5px; }

        /* ===== LISTA DE TICKETS ===== */
        .card { background: white; border-radius: 12px; padding: 25px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        
        .ticket-item { display: flex; justify-content: space-between; align-items: center; padding: 15px; border: 1px solid #eee; border-radius: 10px; margin-bottom: 15px; transition: 0.3s; flex-wrap: wrap; gap: 15px; }
        .ticket-item:hover { background: #f8f9fa; box-shadow: 0 3px 10px rgba(0,0,0,0.05); }
        
        .ticket-info { flex: 1; min-width: 250px; }
        .ticket-info h3 { font-size: 16px; color: #12232b; margin-bottom: 5px; }
        .ticket-info p { font-size: 13px; color: #7f8c8d; margin-bottom: 8px; }
        
        .ticket-meta { display: flex; gap: 15px; font-size: 12px; color: #7f8c8d; flex-wrap: wrap; }
        .ticket-meta span { display: inline-flex; align-items: center; gap: 5px; }
        
        /* Badges */
        .badge { padding: 6px 14px; border-radius: 20px; font-size: 11px; font-weight: 600; display: inline-block; margin-bottom: 10px;}
        .badge-abierto { background: #fef9e7; color: #7f6000; border: 1px solid #f39c12; }
        .badge-en_proceso { background: #d6eaf8; color: #1a5276; border: 1px solid #3498db; }
        .badge-cerrado { background: #d5f5e3; color: #1a7a3a; border: 1px solid #27ae60; }

        .btn-ver { background: #f8f9fa; color: #173742; border: 1px solid #ccc; padding: 8px 16px; border-radius: 6px; text-decoration: none; font-size: 13px; font-weight: 500; display: inline-flex; align-items: center; gap: 5px; transition: 0.3s; }
        .btn-ver:hover { background: #173742; color: white; border-color: #173742; }

        .empty-state { text-align: center; padding: 40px; color: #7f8c8d; }
        .empty-state i { font-size: 50px; color: #d3d3d3; margin-bottom: 15px; }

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
            .dashboard-cards { grid-template-columns: repeat(2, 1fr); }
            .ticket-item { flex-direction: column; align-items: flex-start; }
            .btn-ver { width: 100%; justify-content: center; }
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
                <img src="../../../uploads/logo/30-años-blanco.webp" alt="logo intranet" style="display: flex; width: 130px;">
                <small style="color: #8aa8b8;">| Soporte Técnico</small>
            </div>
            <a href="../index.php" class="btn-volver">
                <i class="fas fa-arrow-left"></i> Volver al Panel
            </a>
        </div>
    </header>

    <div class="container">
        <?php if ($mensaje): ?>
            <div class="mensaje-exito" id="mensajeExito"><i class="fas fa-check-circle"></i> <?php echo $mensaje; ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="mensaje-error"><i class="fas fa-exclamation-circle"></i> <?php echo $error; ?></div>
        <?php endif; ?>

        <!-- ACCIONES Y BOTÓN CREAR -->
        <div class="top-actions">
            <h2><i class="fas fa-ticket-alt" style="color: #173742; margin-right: 8px;"></i> Mis Tickets de Soporte</h2>
            <a href="crear.php" class="btn-crear"><i class="fas fa-plus-circle"></i> Crear Nuevo Ticket</a>
        </div>

        <!-- DASHBOARD -->
        <div class="dashboard-cards">
            <div class="card-dashboard">
                <div class="icon total"><i class="fas fa-ticket-alt"></i></div>
                <div class="numero"><?php echo $kpis['total'] ?? 0; ?></div>
                <div class="label">Total</div>
            </div>
            <div class="card-dashboard">
                <div class="icon abiertos"><i class="fas fa-folder-open"></i></div>
                <div class="numero"><?php echo $kpis['abiertos'] ?? 0; ?></div>
                <div class="label">Abiertos</div>
            </div>
            <div class="card-dashboard">
                <div class="icon proceso"><i class="fas fa-spinner"></i></div>
                <div class="numero"><?php echo $kpis['en_proceso'] ?? 0; ?></div>
                <div class="label">En Proceso</div>
            </div>
            <div class="card-dashboard">
                <div class="icon cerrados"><i class="fas fa-check-circle"></i></div>
                <div class="numero"><?php echo $kpis['cerrados'] ?? 0; ?></div>
                <div class="label">Cerrados</div>
            </div>
        </div>

        <!-- LISTADO -->
        <div class="card">
            <?php if (empty($tickets)): ?>
                <div class="empty-state">
                    <i class="fas fa-inbox"></i>
                    <h3>No has creado ningún ticket aún</h3>
                    <p>Usa el botón "Crear Nuevo Ticket" para reportar un problema.</p>
                </div>
            <?php else: ?>
                <?php foreach ($tickets as $t): 
                    $badge_class = 'badge-' . $t['estado'];
                    $estado_texto = str_replace('_', ' ', ucfirst($t['estado']));
                ?>
                    <div class="ticket-item">
                        <div class="ticket-info">
                            <span class="badge <?php echo $badge_class; ?>"><?php echo $estado_texto; ?></span>
                            <h3><?php echo htmlspecialchars($t['codigo']); ?> - <?php echo htmlspecialchars($t['categoria_nombre'] ?? 'General'); ?></h3>
                            <p><?php echo htmlspecialchars(mb_strimwidth($t['descripcion'], 0, 100, '...')); ?></p>
                            <div class="ticket-meta">
                                <span><i class="fas fa-calendar-alt"></i> <?php echo date('d/m/Y H:i', strtotime($t['creado_el'])); ?></span>
                                <span><i class="fas fa-clock"></i> Última actualización: <?php echo date('d/m/Y H:i', strtotime($t['actualizado_el'])); ?></span>
                            </div>
                        </div>
                        <a href="ver.php?id=<?php echo $t['id']; ?>" class="btn-ver">
                            <i class="fas fa-eye"></i> Ver Detalle
                        </a>
                    </div>
                <?php endforeach; ?>

                <!-- 🆕 PAGINACIÓN -->
                <?php if ($total_paginas > 1): ?>
                    <div class="paginacion">
                        <?php if ($pagina_actual > 1): ?>
                            <a href="?pagina=1" class="pag-btn pag-nav" title="Primera">
                                <i class="fas fa-angle-double-left"></i>
                            </a>
                            <a href="?pagina=<?php echo $pagina_actual - 1; ?>" class="pag-btn pag-nav" title="Anterior">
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
                            echo '<a href="?pagina=1" class="pag-btn">1</a>';
                            if ($inicio > 2) echo '<span class="pag-ellipsis">...</span>';
                        }

                        for ($i = $inicio; $i <= $fin; $i++) {
                            $clase = $i == $pagina_actual ? 'pag-btn activa' : 'pag-btn';
                            echo '<a href="?pagina=' . $i . '" class="' . $clase . '">' . $i . '</a>';
                        }

                        if ($fin < $total_paginas) {
                            if ($fin < $total_paginas - 1) echo '<span class="pag-ellipsis">...</span>';
                            echo '<a href="?pagina=' . $total_paginas . '" class="pag-btn">' . $total_paginas . '</a>';
                        }
                        ?>

                        <?php if ($pagina_actual < $total_paginas): ?>
                            <a href="?pagina=<?php echo $pagina_actual + 1; ?>" class="pag-btn pag-nav" title="Siguiente">
                                <i class="fas fa-angle-right"></i>
                            </a>
                            <a href="?pagina=<?php echo $total_paginas; ?>" class="pag-btn pag-nav" title="Última">
                                <i class="fas fa-angle-double-right"></i>
                            </a>
                        <?php else: ?>
                            <span class="pag-btn pag-nav disabled"><i class="fas fa-angle-right"></i></span>
                            <span class="pag-btn pag-nav disabled"><i class="fas fa-angle-double-right"></i></span>
                        <?php endif; ?>

                        <div class="pag-info">
                            Página <strong><?php echo $pagina_actual; ?></strong> de <strong><?php echo $total_paginas; ?></strong>
                            (<?php echo $total_registros; ?> tickets)
                        </div>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

    <!-- ============================================ -->
    <!-- SCRIPT PARA OCULTAR LA NOTIFICACIÓN (2 SEG) -->
    <!-- ============================================ -->
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const mensajeExito = document.getElementById('mensajeExito');

            if (mensajeExito) {
                setTimeout(function() {
                    mensajeExito.style.transition = 'opacity 0.5s ease';
                    mensajeExito.style.opacity = '0';
                    setTimeout(function() {
                        mensajeExito.remove();
                    }, 500);
                }, 2000);
            }
        });
    </script>
</body>
</html>