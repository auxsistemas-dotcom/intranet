<?php
// aplicaciones/otros/sistemas/index.php - Panel de Tickets del Usuario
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
// LISTADO DE TICKETS DEL USUARIO
// ============================================
$stmt_tickets = $pdo->prepare("
    SELECT t.*, c.nombre as categoria_nombre 
    FROM tickets t
    LEFT JOIN ticket_categorias c ON t.categoria_id = c.id
    WHERE t.usuario_id = ?
    ORDER BY t.creado_el DESC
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
        .mensaje-exito { background: #d4edda; color: #155724; padding: 12px 18px; border-radius: 8px; margin-bottom: 20px; border: 1px solid #c3e6cb; }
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

        @media (max-width: 768px) {
            .header .container { flex-direction: column; gap: 15px; text-align: center; }
            .dashboard-cards { grid-template-columns: repeat(2, 1fr); }
            .ticket-item { flex-direction: column; align-items: flex-start; }
            .btn-ver { width: 100%; justify-content: center; }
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
            <div class="mensaje-exito"><i class="fas fa-check-circle"></i> <?php echo $mensaje; ?></div>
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
            <?php endif; ?>
        </div>
    </div>
</body>
</html>