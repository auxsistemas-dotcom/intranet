<?php
// admin/tickets/ver.php - Detalle del Ticket
require_once '../../includes/config.php';
require_once '../../includes/auth_check.php';
require_once '../../includes/email_config.php';

if (!isset($_SESSION['usuario_id'])) {
    header('Location: ../../login.php');
    exit();
}

$rol_usuario = (int)($_SESSION['rol'] ?? 3);
if ($rol_usuario !== 1 && $rol_usuario !== 2) {
    $_SESSION['error'] = "❌ No tienes permiso para ver este ticket.";
    header('Location: ../../index.php');
    exit();
}

$usuario_id_actual = (int)$_SESSION['usuario_id'];
$ticket_id = (int)($_GET['id'] ?? 0);
if ($ticket_id === 0) {
    header('Location: index.php');
    exit();
}

// ============================================
// OBTENER DATOS DEL TICKET
// ============================================
$sql = "SELECT t.*, u.nombre_completo as usuario_nombre, c.nombre as categoria_nombre, g.nombre_completo as gestor_nombre
        FROM tickets t
        LEFT JOIN usuarios u ON t.usuario_id = u.id
        LEFT JOIN ticket_categorias c ON t.categoria_id = c.id
        LEFT JOIN usuarios g ON t.gestor_id = g.id
        WHERE t.id = ?";
$stmt = $pdo->prepare($sql);
$stmt->execute([$ticket_id]);
$ticket = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$ticket) { die("El ticket no existe."); }

// Si el ticket está cerrado, NADIE puede modificar nada desde aquí
$es_cerrado = ($ticket['estado'] === 'cerrado');
$puede_gestionar = (!$es_cerrado) && ($rol_usuario === 1 || $ticket['gestor_id'] == $usuario_id_actual || $ticket['gestor_id'] === null);

// ============================================
// PROCESAR ACCIONES (POST) - Solo si NO está cerrado
// ============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$es_cerrado) {
    
    // 1. Cambiar estado
    if (isset($_POST['nuevo_estado']) && $puede_gestionar) {
        $nuevo_estado = $_POST['nuevo_estado'];
        if (in_array($nuevo_estado, ['abierto', 'en_proceso', 'cerrado'])) {
            
            // 🆕 Si se cierra, la observación es obligatoria
            if ($nuevo_estado === 'cerrado') {
                $observacion = trim($_POST['observacion_cierre'] ?? '');
                
                if (empty($observacion)) {
                    $_SESSION['error'] = "❌ Debes escribir una observación para cerrar el ticket.";
                    header("Location: ver.php?id=$ticket_id");
                    exit();
                }
                
                $pdo->prepare("UPDATE tickets SET estado = 'cerrado', observacion_cierre = ? WHERE id = ?")
                    ->execute([$observacion, $ticket_id]);
                $_SESSION['mensaje'] = "✅ Ticket cerrado correctamente.";
            } else {
                $pdo->prepare("UPDATE tickets SET estado = ? WHERE id = ?")
                    ->execute([$nuevo_estado, $ticket_id]);
                $_SESSION['mensaje'] = "✅ Estado actualizado correctamente.";
            }
        }
    }
    
    // 2. Asignarme el ticket
    if (isset($_POST['asignarme']) && $ticket['gestor_id'] === null) {
        $pdo->prepare("UPDATE tickets SET gestor_id = ?, estado = 'en_proceso' WHERE id = ?")->execute([$usuario_id_actual, $ticket_id]);
        $_SESSION['mensaje'] = "✅ Te has asignado el ticket correctamente.";
    }

    // 3. Reasignar a otro gestor
    if (isset($_POST['reasignar']) && $puede_gestionar) {
        $nuevo_gestor_id = (int)$_POST['nuevo_gestor_id'];
        
        if ($nuevo_gestor_id > 0 && $nuevo_gestor_id != $ticket['gestor_id']) {
            
            $gestor_anterior_id = (int)$ticket['gestor_id'];
            
            // Obtener datos del gestor anterior, el nuevo y el que reasigna
            $stmt_gestores = $pdo->prepare("SELECT id, nombre_completo, email FROM usuarios WHERE id IN (?, ?, ?)");
            $stmt_gestores->execute([$gestor_anterior_id, $nuevo_gestor_id, $usuario_id_actual]);
            $gestores_data = [];
            foreach ($stmt_gestores->fetchAll(PDO::FETCH_ASSOC) as $g) {
                $gestores_data[$g['id']] = $g;
            }
            
            $nombre_anterior        = $gestores_data[$gestor_anterior_id]['nombre_completo'] ?? '';
            $nombre_nuevo           = $gestores_data[$nuevo_gestor_id]['nombre_completo'] ?? '';
            $email_nuevo            = $gestores_data[$nuevo_gestor_id]['email'] ?? null;
            $nombre_quien_reasigna  = $gestores_data[$usuario_id_actual]['nombre_completo'] ?? '';
            
            // Actualizar el ticket
            $pdo->prepare("UPDATE tickets SET gestor_id = ? WHERE id = ?")->execute([$nuevo_gestor_id, $ticket_id]);
            
            // 🆕 Enviar correo al nuevo gestor
            if (!empty($email_nuevo)) {
                try {
                    enviarNotificacionReasignacionTicket(
                        [
                            'id'              => $ticket_id,
                            'codigo'          => $ticket['codigo'],
                            'categoria'       => $ticket['categoria_nombre'] ?? 'General',
                            'urgencia'        => $ticket['urgencia'] ?? 'medio',
                            'descripcion'     => $ticket['descripcion'] ?? '',
                            'correo_contacto' => $ticket['correo_contacto'] ?? '',
                            'celular'         => $ticket['celular'] ?? '',
                            'anydesk'         => $ticket['anydesk'] ?? '',
                            'fecha_limite'    => $ticket['fecha_limite'] ?? ''
                        ],
                        $ticket['sede'] ?? 'No asignada',
                        $ticket['usuario_nombre'] ?? 'Usuario',
                        $email_nuevo,
                        $nombre_anterior,
                        $nombre_nuevo,
                        $nombre_quien_reasigna
                    );
                } catch (Exception $e) {
                    error_log("⚠️ Error al enviar correo de reasignación: " . $e->getMessage());
                }
            }
            
            $_SESSION['mensaje'] = "✅ Ticket reasignado correctamente a " . $nombre_nuevo;
        }
    }

    header("Location: ver.php?id=$ticket_id");
    exit();
}

// Obtener adjuntos y gestores
$adjuntos = $pdo->prepare("SELECT * FROM ticket_adjuntos WHERE ticket_id = ?");
$adjuntos->execute([$ticket_id]);
$lista_adjuntos = $adjuntos->fetchAll(PDO::FETCH_ASSOC);

$gestores = $pdo->query("SELECT u.id, u.nombre_completo FROM usuarios u INNER JOIN ticket_gestores tg ON tg.usuario_id = u.id WHERE tg.activo = 1 ORDER BY u.nombre_completo ASC")->fetchAll(PDO::FETCH_ASSOC);

$mensaje = $_SESSION['mensaje'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['mensaje']);
unset($_SESSION['error']);
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Ticket <?php echo $ticket['codigo']; ?> | INTRANET</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        /* ===== ESTILOS GENERALES ===== */
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Poppins', sans-serif; background: #d3d3d3; color: #2c3e50; padding-bottom: 40px; }
        .container { max-width: 1200px; margin: 0 auto; padding: 20px; }

        /* ===== HEADER ===== */
        .header { background: #12232b; margin-bottom: 30px; border-bottom: 3px solid #173742; }
        .header .container { display: flex; justify-content: space-between; align-items: center; }
        .logo h1 { color: white; font-size: 24px; font-weight: 700; margin: 0; }
        .logo small { color: #8aa8b8; font-size: 14px; font-weight: 300; }
        .btn-volver { background: #445960; color: white; padding: 10px 20px; text-decoration: none; border-radius: 8px; transition: all 0.3s ease; font-size: 14px; display: inline-flex; align-items: center; gap: 8px; }
        .btn-volver:hover { background: #ffc107; color: #12232b; transform: translateY(-2px); }

        /* ===== MENSAJES ===== */
        .mensaje-exito { background: #d4edda; color: #155724; padding: 12px 18px; border-radius: 8px; margin-bottom: 20px; border: 1px solid #c3e6cb; transition: opacity 0.5s ease; }
        .mensaje-error { background: #f8d7da; color: #721c24; padding: 12px 18px; border-radius: 8px; margin-bottom: 20px; border: 1px solid #f5c6cb; transition: opacity 0.5s ease; }

        /* ===== LAYOUT DE 2 COLUMNAS ===== */
        .layout-grid { display: grid; grid-template-columns: 2fr 1fr; gap: 25px; align-items: start; }
        @media (max-width: 900px) { .layout-grid { grid-template-columns: 1fr; } }

        /* ===== TARJETAS ===== */
        .card { background: white; border-radius: 12px; padding: 25px; margin-bottom: 25px; box-shadow: 0 2px 10px rgba(0,0,0,0.08); }
        .card-title { font-size: 16px; color: #12232b; font-weight: 600; margin-bottom: 20px; display: flex; align-items: center; gap: 10px; border-bottom: 2px solid #f0f0f0; padding-bottom: 10px; }
        .card-title i { color: #173742; }

        /* ===== CABECERA DEL TICKET ===== */
        .ticket-main-header { margin-bottom: 25px; }
        .ticket-main-header h2 { font-size: 26px; color: #12232b; margin-bottom: 8px; }
        .ticket-meta { font-size: 13px; color: #7f8c8d; display: flex; gap: 15px; flex-wrap: wrap; }
        .ticket-meta span { display: flex; align-items: center; gap: 6px; }

        /* ===== BADGES ===== */
        .badge { padding: 6px 14px; border-radius: 20px; font-size: 12px; font-weight: 600; display: inline-block; }
        .badge-abierto { background: #fef9e7; color: #7f6000; border: 1px solid #f39c12; }
        .badge-en_proceso { background: #d6eaf8; color: #1a5276; border: 1px solid #3498db; }
        .badge-cerrado { background: #d5f5e3; color: #1a7a3a; border: 1px solid #27ae60; }

        /* ===== DESCRIPCIÓN ===== */
        .descripcion-box { background: #f8f9fa; border: 1px solid #e9ecef; padding: 20px; border-radius: 8px; font-size: 14px; line-height: 1.7; color: #34495e; }

        /* ===== OBSERVACIÓN DE CIERRE ===== */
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

        /* ===== ADJUNTOS ===== */
        .adjuntos-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 15px; }
        .adjunto-item { border: 1px solid #eee; border-radius: 8px; overflow: hidden; background: #fff; }
        .adjunto-item img, .adjunto-item video { width: 100%; height: 130px; object-fit: cover; display: block; }
        .adjunto-item .nombre { padding: 8px; font-size: 11px; color: #7f8c8d; text-align: center; background: #f8f9fa; border-top: 1px solid #eee; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

        /* ===== SIDEBAR (COLUMNA DERECHA) ===== */
        .sidebar-sticky { position: sticky; top: 20px; }
        
        .info-row { display: flex; justify-content: space-between; padding: 12px 0; border-bottom: 1px solid #f0f0f0; font-size: 13px; }
        .info-row:last-child { border-bottom: none; }
        .info-row .label { color: #7f8c8d; font-weight: 500; }
        .info-row .value { font-weight: 600; color: #2c3e50; text-align: right; max-width: 60%; word-break: break-all; }

        /* Formularios en Sidebar */
        .form-group { margin-bottom: 15px; }
        .form-group label { display: block; font-size: 12px; font-weight: 600; color: #445960; margin-bottom: 5px; }
        .form-control { width: 100%; padding: 10px; border: 1px solid #ccc; border-radius: 6px; font-family: 'Poppins', sans-serif; font-size: 13px; }
        .form-control:focus { outline: none; border-color: #173742; box-shadow: 0 0 0 3px rgba(23,55,66,0.1); }
        textarea.form-control { resize: vertical; min-height: 80px; }
        
        .btn-accion { width: 100%; padding: 12px; border: none; border-radius: 8px; cursor: pointer; font-family: 'Poppins', sans-serif; font-weight: 600; font-size: 13px; transition: 0.3s; display: flex; align-items: center; justify-content: center; gap: 8px; margin-top: 10px; }
        .btn-primary { background: #173742; color: white; }
        .btn-primary:hover { background: #445960; }
        .btn-warning { background: #f39c12; color: white; }
        .btn-warning:hover { background: #e67e22; }

        .alerta-gestor { background: #e8f0fe; color: #1a5276; padding: 12px; border-radius: 8px; font-size: 13px; text-align: center; font-weight: 600; display: flex; align-items: center; justify-content: center; gap: 8px; margin-bottom: 15px; }
        .alerta-info { background: #fdf2e9; border-left: 4px solid #e67e22; padding: 12px; border-radius: 8px; font-size: 12px; color: #7e5109; margin-top: 15px; }
        
        .aviso-cerrado { background: #d5f5e3; color: #1a7a3a; padding: 15px; border-radius: 8px; font-size: 13px; text-align: center; border: 1px solid #27ae60; margin-bottom: 15px; font-weight: 600; }
    </style>
</head>
<body>
    <header class="header">
        <div class="container">
            <div class="logo">
                <img src="../../uploads/logo/30-años-blanco.webp" alt="logo intranet" style="display: flex; width: 130px;">
                <small style="color: #8aa8b8;">| Soporte Técnico</small>
            </div>
            <a href="index.php" class="btn-volver"><i class="fas fa-arrow-left"></i> Volver a la lista</a>
        </div>
    </header>

    <div class="container">
        <?php if ($mensaje): ?><div class="mensaje-exito" id="mensajeExito"><i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($mensaje); ?></div><?php endif; ?>
        <?php if ($error): ?><div class="mensaje-error" id="mensajeError"><i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error); ?></div><?php endif; ?>

        <!-- CABECERA DEL TICKET -->
        <div class="card">
            <div class="ticket-main-header">
                <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 15px;">
                    <div>
                        <h2><?php echo htmlspecialchars($ticket['codigo']); ?></h2>
                        <div class="ticket-meta">
                            <span><i class="fas fa-calendar-alt"></i> <?php echo date('d/m/Y H:i', strtotime($ticket['creado_el'])); ?></span>
                            <span><i class="fas fa-user"></i> <strong><?php echo htmlspecialchars($ticket['usuario_nombre']); ?></strong></span>
                            <span><i class="fas fa-map-marker-alt"></i> <strong><?php echo htmlspecialchars($ticket['sede'] ?? 'Sin sede'); ?></strong></span>
                            <span><i class="fas fa-tag"></i> <?php echo htmlspecialchars($ticket['categoria_nombre']); ?></span>
                        </div>
                    </div>
                    <?php 
                        $badge_class = 'badge-' . $ticket['estado'];
                        $estado_texto = str_replace('_', ' ', ucfirst($ticket['estado']));
                    ?>
                    <span class="badge <?php echo $badge_class; ?>" style="font-size: 14px; padding: 8px 16px;"><?php echo $estado_texto; ?></span>
                </div>
            </div>
        </div>

        <!-- LAYOUT PRINCIPAL (2 Columnas) -->
        <div class="layout-grid">
            
            <!-- COLUMNA IZQUIERDA (Contenido) -->
            <div>
                <div class="card">
                    <div class="card-title"><i class="fas fa-align-left"></i> Descripción del Problema</div>
                    <div class="descripcion-box">
                        <?php echo nl2br(htmlspecialchars($ticket['descripcion'])); ?>
                    </div>
                </div>

                <div class="card">
                    <div class="card-title"><i class="fas fa-paperclip"></i> Evidencias Adjuntas (<?php echo count($lista_adjuntos); ?>)</div>
                    <?php if (empty($lista_adjuntos)): ?>
                        <p style="color: #7f8c8d; font-size: 14px; text-align: center; padding: 20px;">No hay archivos adjuntos en este ticket.</p>
                    <?php else: ?>
                        <div class="adjuntos-grid">
                            <?php foreach ($lista_adjuntos as $adj): ?>
                                <div class="adjunto-item">
                                    <?php if ($adj['tipo_archivo'] === 'imagen'): ?>
                                        <a href="../../<?php echo $adj['ruta_archivo']; ?>" target="_blank">
                                            <img src="../../<?php echo $adj['ruta_archivo']; ?>" alt="Evidencia">
                                        </a>
                                    <?php else: ?>
                                        <video controls>
                                            <source src="../../<?php echo $adj['ruta_archivo']; ?>" type="video/mp4">
                                        </video>
                                    <?php endif; ?>
                                    <div class="nombre" title="<?php echo basename($adj['ruta_archivo']); ?>"><?php echo basename($adj['ruta_archivo']); ?></div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- 🆕 OBSERVACIÓN DE CIERRE (ahora debajo de Evidencias Adjuntas) -->
                <?php if ($es_cerrado && !empty($ticket['observacion_cierre'])): ?>
                <div class="card">
                    <div class="card-title" style="color: #196f3d;">
                        <i class="fas fa-check-circle" style="color: #27ae60;"></i> 
                        Solución / Observación de cierre
                    </div>
                    <div class="observacion-box"><?php echo htmlspecialchars($ticket['observacion_cierre']); ?></div>
                    <?php if (!empty($ticket['actualizado_el'])): ?>
                        <div class="observacion-fecha">
                            <i class="fas fa-calendar-check"></i>
                            Cerrado el <?php echo date('d/m/Y H:i', strtotime($ticket['actualizado_el'])); ?>
                            <?php if (!empty($ticket['gestor_nombre'])): ?>
                                · por <strong><?php echo htmlspecialchars($ticket['gestor_nombre']); ?></strong>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>

            <!-- COLUMNA DERECHA (Sidebar de Acciones) -->
            <div class="sidebar-sticky">
                
                <!-- Panel de Gestión -->
                <div class="card">
                    <div class="card-title"><i class="fas fa-cogs"></i> Gestión del Ticket</div>
                    
                    <?php if ($es_cerrado): ?>
                        <div class="aviso-cerrado">
                            <i class="fas fa-lock"></i> Este ticket está <strong>Cerrado</strong>.<br>
                            <span style="font-size: 11px; font-weight: 400;">No se puede modificar desde la interfaz.</span>
                        </div>
                        
                        <?php if ($ticket['gestor_nombre']): ?>
                            <div class="alerta-gestor">
                                <i class="fas fa-user-check"></i> Gestor: <?php echo htmlspecialchars($ticket['gestor_nombre']); ?>
                            </div>
                        <?php endif; ?>

                    <?php elseif ($puede_gestionar): ?>
                        
                        <!-- 1. Asignación -->
                        <?php if ($ticket['gestor_id'] === null): ?>
                            <p style="font-size: 13px; color: #7f8c8d; margin-bottom: 15px;">Este ticket no tiene gestor asignado.</p>
                            <form method="POST">
                                <button type="submit" name="asignarme" class="btn-accion btn-warning"><i class="fas fa-hand-paper"></i> Asignarme este Ticket</button>
                            </form>
                        <?php else: ?>
                            <div class="alerta-gestor">
                                <i class="fas fa-user-check"></i> Gestor: <?php echo htmlspecialchars($ticket['gestor_nombre']); ?>
                            </div>
                            
                            <form method="POST">
                                <div class="form-group">
                                    <label>Reasignar a otro Gestor:</label>
                                    <select name="nuevo_gestor_id" class="form-control">
                                        <option value="">Seleccione...</option>
                                        <?php foreach ($gestores as $g): ?>
                                            <option value="<?php echo $g['id']; ?>" <?php echo ($g['id'] == $ticket['gestor_id']) ? 'disabled' : ''; ?>>
                                                <?php echo htmlspecialchars($g['nombre_completo']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <button type="submit" name="reasignar" class="btn-accion btn-primary"><i class="fas fa-exchange-alt"></i> Reasignar</button>
                            </form>
                        <?php endif; ?>

                        <hr style="border: 0; border-top: 1px solid #eee; margin: 20px 0;">

                        <!-- 2. Cambio de Estado -->
                        <form method="POST">
                            <div class="form-group">
                                <label>Cambiar Estado del Ticket:</label>
                                <select name="nuevo_estado" class="form-control" id="selectEstado" onchange="toggleObservacion()">
                                    <option value="abierto" <?php echo $ticket['estado'] === 'abierto' ? 'selected' : ''; ?>>Abierto</option>
                                    <option value="en_proceso" <?php echo $ticket['estado'] === 'en_proceso' ? 'selected' : ''; ?>>En Proceso</option>
                                    <option value="cerrado" <?php echo $ticket['estado'] === 'cerrado' ? 'selected' : ''; ?>>Cerrado</option>
                                </select>
                            </div>
                            
                            <!-- 🆕 Campo de observación (solo visible cuando se selecciona "Cerrado") -->
                            <div class="form-group" id="campoObservacion" style="display: none;">
                                <label style="color: #e74c3c;">
                                    <i class="fas fa-exclamation-circle"></i> Observación de cierre *
                                </label>
                                <textarea name="observacion_cierre" 
                                          id="observacion_cierre" 
                                          class="form-control" 
                                          rows="4" 
                                          placeholder="Describe lo que se hizo con este ticket..."></textarea>
                                <small style="color: #7f8c8d; font-size: 11px; display: block; margin-top: 4px;">
                                    Obligatorio para cerrar el ticket. El usuario podrá ver esta observación.
                                </small>
                            </div>
                            
                            <button type="submit" class="btn-accion btn-primary"><i class="fas fa-sync-alt"></i> Actualizar Estado</button>
                        </form>

                    <?php else: ?>
                        <div class="alerta-info">
                            <i class="fas fa-lock"></i> Solo el gestor asignado o un Administrador pueden modificar este ticket.
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Datos del Solicitante -->
                <div class="card">
                    <div class="card-title"><i class="fas fa-id-card"></i> Datos de Contacto</div>
                    <div class="info-row">
                        <span class="label">Sede</span>
                        <span class="value"><?php echo htmlspecialchars($ticket['sede'] ?? 'No especificada'); ?></span>
                    </div>
                    <div class="info-row">
                        <span class="label">Correo</span>
                        <span class="value"><?php echo htmlspecialchars($ticket['correo_contacto']); ?></span>
                    </div>
                    <div class="info-row">
                        <span class="label">Celular</span>
                        <span class="value"><?php echo htmlspecialchars($ticket['celular']); ?></span>
                    </div>
                    <div class="info-row">
                        <span class="label">AnyDesk</span>
                        <span class="value"><?php echo !empty($ticket['anydesk']) ? htmlspecialchars($ticket['anydesk']) : 'No proporcionado'; ?></span>
                    </div>
                </div>

            </div>
        </div>
    </div>

    <script>
        // Mostrar/ocultar el campo de observación según el estado seleccionado
        function toggleObservacion() {
            const select = document.getElementById('selectEstado');
            const campo = document.getElementById('campoObservacion');
            if (!select || !campo) return;
            
            if (select.value === 'cerrado') {
                campo.style.display = 'block';
            } else {
                campo.style.display = 'none';
            }
        }
        
        // Ejecutar al cargar la página (por si el estado actual es "cerrado")
        document.addEventListener('DOMContentLoaded', function() {
            toggleObservacion();
            
            // 🆕 Auto-ocultar mensajes después de 2 segundos
            const mensajeExito = document.getElementById('mensajeExito');
            const mensajeError = document.getElementById('mensajeError');
            
            if (mensajeExito) {
                setTimeout(function() {
                    mensajeExito.style.opacity = '0';
                    setTimeout(function() {
                        mensajeExito.style.display = 'none';
                    }, 500);
                }, 2000);
            }
            
            if (mensajeError) {
                setTimeout(function() {
                    mensajeError.style.opacity = '0';
                    setTimeout(function() {
                        mensajeError.style.display = 'none';
                    }, 500);
                }, 2000);
            }
        });
    </script>
</body>
</html>