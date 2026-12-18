<?php
// aplicaciones/otros/sistemas/ver.php - Detalle del Ticket (Vista Usuario)
require_once '../../../includes/config.php';
require_once '../../../includes/auth_check.php';

if (!isset($_SESSION['usuario_id'])) {
    header('Location: ../../../login.php');
    exit();
}

$usuario_id = $_SESSION['usuario_id'];
$ticket_id = (int)($_GET['id'] ?? 0);

// Obtener el ticket validando que pertenezca al usuario
$sql = "SELECT t.*, c.nombre as categoria_nombre 
        FROM tickets t
        LEFT JOIN ticket_categorias c ON t.categoria_id = c.id
        WHERE t.id = ? AND t.usuario_id = ?";
$stmt = $pdo->prepare($sql);
$stmt->execute([$ticket_id, $usuario_id]);
$ticket = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$ticket) {
    $_SESSION['error'] = "❌ El ticket no existe o no tienes permiso para verlo.";
    header('Location: index.php');
    exit();
}

$stmt_adj = $pdo->prepare("SELECT * FROM ticket_adjuntos WHERE ticket_id = ?");
$stmt_adj->execute([$ticket_id]);
$adjuntos = $stmt_adj->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Ticket <?php echo $ticket['codigo']; ?> | Soporte</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Poppins', sans-serif; background: #d3d3d3; color: #2c3e50; padding-bottom: 40px; }
        .container { max-width: 900px; margin: 0 auto; padding: 20px; }
        .header { background: #12232b; margin-bottom: 30px; border-bottom: 3px solid #173742; }
        .header .container { display: flex; justify-content: space-between; align-items: center; max-width: 1200px; }
        .logo h1 { color: white; font-size: 24px; font-weight: 700; margin: 0; }
        .logo small { color: #8aa8b8; font-size: 14px; font-weight: 300; }
        .btn-volver { background: #445960; color: white; padding: 10px 20px; text-decoration: none; border-radius: 8px; transition: all 0.3s ease; font-size: 14px; display: inline-flex; align-items: center; gap: 8px; }
        .btn-volver:hover { background: #ffc107; color: #12232b; transform: translateY(-2px); }
        
        .card { background: white; border-radius: 12px; padding: 25px; margin-bottom: 20px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .card h2 { margin-bottom: 20px; border-left: 4px solid #173742; padding-left: 15px; font-size: 18px; color: #12232b; }
        
        .header-info { display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #eee; padding-bottom: 15px; margin-bottom: 15px; flex-wrap: wrap; gap: 10px; }
        .header-info h3 { font-size: 22px; color: #12232b; margin: 0; }
        
        .badge { padding: 5px 12px; border-radius: 20px; font-size: 12px; font-weight: 600; }
        .badge-abierto { background: #fef9e7; color: #7f6000; border: 1px solid #f39c12; }
        .badge-en_proceso { background: #d6eaf8; color: #1a5276; border: 1px solid #3498db; }
        .badge-cerrado { background: #d5f5e3; color: #1a7a3a; border: 1px solid #27ae60; }

        .detalles-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; margin-bottom: 20px; }
        .dato-box { background: #f8f9fa; padding: 15px; border-radius: 8px; border-left: 3px solid #173742; }
        .dato-box label { font-size: 11px; color: #7f8c8d; text-transform: uppercase; font-weight: 700; display: block; margin-bottom: 3px; }
        .dato-box p { font-size: 14px; font-weight: 600; color: #2c3e50; }
        
        .descripcion { background: #f8f9fa; padding: 20px; border-radius: 8px; border: 1px dashed #ccc; font-size: 14px; line-height: 1.6; }

        /* 🆕 OBSERVACIÓN DE CIERRE */
        .observacion-box {
            background: #eafaf1;
            border: 1px solid #a9dfbf;
            border-left: 4px solid #27ae60;
            padding: 20px;
            border-radius: 8px;
            font-size: 14px;
            line-height: 1.7;
            color: #196f3d;
            white-space: pre-wrap;
        }
        .observacion-fecha {
            font-size: 11px;
            color: #7f8c8d;
            margin-top: 12px;
            padding-top: 10px;
            border-top: 1px dashed #a9dfbf;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        
        .adjuntos-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 15px; }
        .adjunto-item { border: 1px solid #eee; border-radius: 8px; overflow: hidden; box-shadow: 0 2px 5px rgba(0,0,0,0.05); }
        .adjunto-item img, .adjunto-item video { width: 100%; height: 140px; object-fit: cover; display: block; }
        .adjunto-item .nombre { padding: 8px; font-size: 11px; color: #7f8c8d; text-align: center; background: #f8f9fa; }

        @media (max-width: 768px) { .detalles-grid { grid-template-columns: 1fr; } .header .container { flex-direction: column; gap: 10px; } }
    </style>
</head>
<body>
    <header class="header">
        <div class="container">
            <div class="logo">
                <img src="../../../uploads/logo/30-años-blanco.webp" alt="logo intranet" style="display: flex; width: 130px;">
                <small style="color: #8aa8b8;">| Soporte Técnico</small>
            </div>
            <a href="index.php" class="btn-volver"><i class="fas fa-arrow-left"></i> Volver a mis tickets</a>
        </div>
    </header>

    <div class="container">
        <div class="card">
            <div class="header-info">
                <div>
                    <h3><?php echo htmlspecialchars($ticket['codigo']); ?></h3>
                    <p style="font-size: 13px; color: #7f8c8d; margin-top: 5px;"><i class="fas fa-calendar-alt"></i> Creado el <?php echo date('d/m/Y H:i', strtotime($ticket['creado_el'])); ?></p>
                </div>
                <?php 
                    $badge_class = 'badge-' . $ticket['estado'];
                    $estado_texto = str_replace('_', ' ', ucfirst($ticket['estado']));
                ?>
                <span class="badge <?php echo $badge_class; ?>"><?php echo $estado_texto; ?></span>
            </div>

            <h2><i class="fas fa-info-circle"></i> Detalles del Ticket</h2>
            <div class="detalles-grid">
                <div class="dato-box">
                    <label>Categoría</label>
                    <p><?php echo htmlspecialchars($ticket['categoria_nombre']); ?></p>
                </div>
                <div class="dato-box">
                    <label>Correo de Contacto</label>
                    <p><?php echo htmlspecialchars($ticket['correo_contacto']); ?></p>
                </div>
                <div class="dato-box">
                    <label>Celular</label>
                    <p><?php echo htmlspecialchars($ticket['celular']); ?></p>
                </div>
                <div class="dato-box">
                    <label>Código AnyDesk</label>
                    <p><?php echo !empty($ticket['anydesk']) ? htmlspecialchars($ticket['anydesk']) : 'No proporcionado'; ?></p>
                </div>
            </div>

            <h2><i class="fas fa-align-left"></i> Descripción</h2>
            <div class="descripcion">
                <?php echo nl2br(htmlspecialchars($ticket['descripcion'])); ?>
            </div>
        </div>

        <div class="card">
            <h2><i class="fas fa-paperclip"></i> Evidencias Adjuntas</h2>
            <?php if (empty($adjuntos)): ?>
                <p style="color: #7f8c8d; font-size: 14px;">No hay archivos adjuntos en este ticket.</p>
            <?php else: ?>
                <div class="adjuntos-grid">
                    <?php foreach ($adjuntos as $adj): ?>
                        <div class="adjunto-item">
                            <?php if ($adj['tipo_archivo'] === 'imagen'): ?>
                                <a href="../../../<?php echo $adj['ruta_archivo']; ?>" target="_blank">
                                    <img src="../../../<?php echo $adj['ruta_archivo']; ?>" alt="Evidencia">
                                </a>
                            <?php else: ?>
                                <video controls>
                                    <source src="../../../<?php echo $adj['ruta_archivo']; ?>" type="video/mp4">
                                </video>
                            <?php endif; ?>
                            <div class="nombre"><?php echo basename($adj['ruta_archivo']); ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- 🆕 OBSERVACIÓN DE CIERRE (ahora debajo de Evidencias Adjuntas) -->
        <?php if ($ticket['estado'] === 'cerrado' && !empty($ticket['observacion_cierre'])): ?>
        <div class="card">
            <h2 style="border-left-color: #27ae60; color: #196f3d;">
                <i class="fas fa-check-circle" style="color: #27ae60;"></i> 
                Solución / Observación de cierre
            </h2>
            <div class="observacion-box"><?php echo htmlspecialchars($ticket['observacion_cierre']); ?></div>
            <?php if (!empty($ticket['actualizado_el'])): ?>
                <div class="observacion-fecha">
                    <i class="fas fa-calendar-check"></i>
                    Cerrado el <?php echo date('d/m/Y H:i', strtotime($ticket['actualizado_el'])); ?>
                </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
</body>
</html>