<?php
// admin/tickets/gestores.php - Gestión de Técnicos (Gestores)
require_once '../../includes/config.php';
require_once '../../includes/auth_check.php';

if (!isset($_SESSION['usuario_id'])) {
    header('Location: ../../login.php');
    exit();
}

$rol_usuario = (int)($_SESSION['rol'] ?? 3);
if ($rol_usuario !== 1) {
    $_SESSION['error'] = "❌ Solo los administradores pueden gestionar a los gestores.";
    header('Location: index.php');
    exit();
}

// ============================================
// PROCESAR ACCIONES (Agregar / Eliminar Gestor)
// ============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    // Agregar gestor
    if (isset($_POST['agregar_gestor']) && !empty($_POST['usuario_id'])) {
        $nuevo_gestor_id = (int)$_POST['usuario_id'];
        
        try {
            $stmt = $pdo->prepare("INSERT IGNORE INTO ticket_gestores (usuario_id) VALUES (?)");
            $stmt->execute([$nuevo_gestor_id]);
            $_SESSION['mensaje'] = "✅ Usuario agregado como gestor correctamente.";
        } catch (Exception $e) {
            $_SESSION['error'] = "❌ Error al agregar: " . $e->getMessage();
        }
    }
    
    // Eliminar gestor
    if (isset($_POST['eliminar_gestor']) && !empty($_POST['usuario_id'])) {
        $gestor_a_eliminar = (int)$_POST['usuario_id'];
        
        try {
            $stmt = $pdo->prepare("DELETE FROM ticket_gestores WHERE usuario_id = ?");
            $stmt->execute([$gestor_a_eliminar]);
            $_SESSION['mensaje'] = "✅ Usuario removido de los gestores.";
        } catch (Exception $e) {
            $_SESSION['error'] = "❌ Error al eliminar: " . $e->getMessage();
        }
    }
    
    header("Location: gestores.php");
    exit();
}

// ============================================
// OBTENER DATOS
// ============================================
// 1. Todos los usuarios de la intranet (excepto los que ya son gestores)
$stmt_usuarios = $pdo->query("
    SELECT u.id, u.nombre_completo, u.perfil_usuario, u.cargo
    FROM usuarios u
    LEFT JOIN ticket_gestores tg ON tg.usuario_id = u.id
    WHERE tg.usuario_id IS NULL
    ORDER BY u.nombre_completo ASC
");
$usuarios_disponibles = $stmt_usuarios->fetchAll(PDO::FETCH_ASSOC);

// 2. Los que YA son gestores (Nombre, Cargo y Fecha de registro)
$stmt_gestores = $pdo->query("
    SELECT u.id, u.nombre_completo, u.perfil_usuario, u.cargo, tg.fecha_registro
    FROM usuarios u
    INNER JOIN ticket_gestores tg ON tg.usuario_id = u.id
    WHERE tg.activo = 1
    ORDER BY tg.fecha_registro DESC
");
$gestores_actuales = $stmt_gestores->fetchAll(PDO::FETCH_ASSOC);

$mensaje = $_SESSION['mensaje'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['mensaje'], $_SESSION['error']);
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestión de Gestores | Soporte Técnico</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Poppins', sans-serif; background: #d3d3d3; color: #2c3e50; padding-bottom: 40px; }
        .container { max-width: 1000px; margin: 0 auto; padding: 20px; }

        /* HEADER */
        .header { background: #12232b; margin-bottom: 30px; border-bottom: 3px solid #173742; }
        .header .container { display: flex; justify-content: space-between; align-items: center; }
        .logo h1 { color: white; font-size: 24px; font-weight: 700; margin: 0; }
        .logo small { color: #8aa8b8; font-size: 14px; font-weight: 300; }
        .btn-volver { background: #445960; color: white; padding: 10px 20px; text-decoration: none; border-radius: 8px; transition: all 0.3s ease; font-size: 14px; display: inline-flex; align-items: center; gap: 8px; }
        .btn-volver:hover { background: #ffc107; color: #12232b; transform: translateY(-2px); }

        /* MENSAJES */
        .mensaje-exito { background: #d4edda; color: #155724; padding: 12px 18px; border-radius: 8px; margin-bottom: 20px; border: 1px solid #c3e6cb; }
        .mensaje-error { background: #f8d7da; color: #721c24; padding: 12px 18px; border-radius: 8px; margin-bottom: 20px; border: 1px solid #f5c6cb; }

        /* CARDS */
        .card { background: white; border-radius: 12px; padding: 25px; margin-bottom: 25px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .card h2 { margin-bottom: 20px; border-left: 4px solid #173742; padding-left: 15px; font-size: 18px; display: flex; align-items: center; gap: 10px; }
        .card h2 i { color: #173742; }
        .card-sub { font-size: 13px; color: #7f8c8d; margin-bottom: 20px; }

        /* FORMULARIO AGREGAR */
        .form-agregar { display: flex; gap: 15px; flex-wrap: wrap; align-items: flex-end; }
        .form-grupo { flex: 1; min-width: 250px; display: flex; flex-direction: column; gap: 5px; }
        .form-grupo label { font-size: 12px; font-weight: 600; color: #445960; text-transform: uppercase; }
        .form-grupo select { padding: 12px; border: 1px solid #ccc; border-radius: 6px; font-family: 'Poppins', sans-serif; font-size: 13px; }
        .btn-agregar { background: #173742; color: white; border: none; padding: 12px 25px; border-radius: 6px; cursor: pointer; font-weight: 600; font-size: 13px; transition: 0.3s; display: inline-flex; align-items: center; gap: 8px; height: 42px; }
        .btn-agregar:hover { background: #445960; }

        /* TABLA GESTORES */
        .table-responsive { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 15px; text-align: left; border-bottom: 1px solid #f0f0f0; font-size: 13px; vertical-align: middle; }
        th { background: #12232b; color: white; font-weight: 600; }
        tr:hover { background: #f8f9fa; }
        
        .btn-eliminar { background: #e74c3c; color: white; padding: 8px 15px; border-radius: 6px; border: none; cursor: pointer; font-size: 12px; display: inline-flex; align-items: center; gap: 5px; transition: 0.3s; font-family: 'Poppins', sans-serif; }
        .btn-eliminar:hover { background: #c0392b; }

        .empty-state { text-align: center; padding: 40px; color: #7f8c8d; }
        .empty-state i { font-size: 50px; color: #d3d3d3; margin-bottom: 10px; }

        /* MODAL DE CONFIRMACIÓN */
        .modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0, 0, 0, 0.5); z-index: 1000; justify-content: center; align-items: center; backdrop-filter: blur(3px); }
        .modal-overlay.active { display: flex; }
        .modal-box { background: white; border-radius: 12px; padding: 30px; max-width: 400px; width: 90%; text-align: center; box-shadow: 0 10px 30px rgba(0,0,0,0.2); animation: slideDown 0.3s ease; }
        @keyframes slideDown { from { transform: translateY(-30px); opacity: 0; } to { transform: translateY(0); opacity: 1; } }
        .modal-icon { font-size: 50px; color: #e74c3c; margin-bottom: 15px; }
        .modal-box h3 { font-size: 20px; color: #12232b; margin-bottom: 10px; }
        .modal-box p { font-size: 14px; color: #7f8c8d; margin-bottom: 25px; line-height: 1.5; }
        .modal-actions { display: flex; gap: 10px; justify-content: center; }
        .btn-modal { padding: 12px 24px; border-radius: 8px; border: none; cursor: pointer; font-family: 'Poppins', sans-serif; font-weight: 600; font-size: 14px; transition: 0.3s; }
        .btn-cancelar { background: #e2e6ea; color: #2c3e50; }
        .btn-cancelar:hover { background: #d1d5d9; }
        .btn-confirmar { background: #e74c3c; color: white; }
        .btn-confirmar:hover { background: #c0392b; }

        @media (max-width: 768px) {
            .header .container { flex-direction: column; gap: 15px; text-align: center; }
            .form-agregar { flex-direction: column; }
            .btn-agregar { width: 100%; justify-content: center; }
        }
    </style>
</head>
<body>
    <header class="header">
        <div class="container">
            <div class="logo">
                <img src="../../uploads/logo/30-años-blanco.webp" alt="logo intranet" style="display: flex; width: 130px;">
                <small style="color: #8aa8b8;">| Gestión de Gestores</small>
            </div>
            <a href="index.php" class="btn-volver">
                <i class="fas fa-arrow-left"></i> Volver a Tickets
            </a>
        </div>
    </header>

    <div class="container">
        <?php if ($mensaje): ?><div class="mensaje-exito"><i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($mensaje); ?></div><?php endif; ?>
        <?php if ($error): ?><div class="mensaje-error"><i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error); ?></div><?php endif; ?>

        <!-- AGREGAR NUEVO GESTOR -->
        <div class="card">
            <h2><i class="fas fa-user-plus"></i> Agregar Nuevo Gestor</h2>
            <p class="card-sub">Selecciona un usuario de la intranet para darle permisos de técnico de soporte.</p>
            
            <form method="POST" action="" class="form-agregar">
                <div class="form-grupo">
                    <label>Seleccionar Usuario</label>
                    <select name="usuario_id" required>
                        <option value="">Buscar usuario...</option>
                        <?php foreach ($usuarios_disponibles as $u): ?>
                            <option value="<?php echo $u['id']; ?>">
                                <?php echo htmlspecialchars($u['nombre_completo']); ?> 
                                (<?php echo htmlspecialchars($u['perfil_usuario'] ?? 'Sin perfil'); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" name="agregar_gestor" class="btn-agregar">
                    <i class="fas fa-plus-circle"></i> Agregar como Gestor
                </button>
            </form>
        </div>

        <!-- LISTA DE GESTORES ACTUALES -->
        <div class="card">
            <h2><i class="fas fa-users-cog"></i> Gestores Activos (<?php echo count($gestores_actuales); ?>)</h2>
            
            <?php if (empty($gestores_actuales)): ?>
                <div class="empty-state">
                    <i class="fas fa-user-slash"></i>
                    <p>No hay gestores registrados aún.</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table>
                        <thead>
                            <tr>
                                <th>Nombre</th>
                                <th>Cargo / Perfil</th>
                                <th>Fecha de Ingreso</th>
                                <th>Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($gestores_actuales as $g): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($g['nombre_completo']); ?></strong></td>
                                    <td><?php echo htmlspecialchars($g['perfil_usuario'] ?? $g['cargo'] ?? 'Sin cargo'); ?></td>
                                    <td>
                                        <i class="fas fa-calendar-alt" style="color: #7f8c8d; margin-right: 5px;"></i>
                                        <?php echo date('d/m/Y H:i', strtotime($g['fecha_registro'])); ?>
                                    </td>
                                    <td>
                                        <!-- Botón que abre el modal -->
                                        <button type="button" class="btn-eliminar" onclick="abrirModal(<?php echo $g['id']; ?>, '<?php echo htmlspecialchars($g['nombre_completo'], ENT_QUOTES); ?>')">
                                            <i class="fas fa-user-minus"></i> Quitar
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- MODAL DE CONFIRMACIÓN -->
    <div class="modal-overlay" id="modalEliminar">
        <div class="modal-box">
            <div class="modal-icon"><i class="fas fa-exclamation-triangle"></i></div>
            <h3>¿Quitar Gestor?</h3>
            <p id="modal-mensaje">¿Estás seguro de que deseas quitar a este usuario como gestor? Los tickets que tenga asignados quedarán sin gestor.</p>
            
            <form method="POST" action="" id="formEliminar">
                <input type="hidden" name="usuario_id" id="modal-usuario-id">
                <input type="hidden" name="eliminar_gestor" value="1">
                
                <div class="modal-actions">
                    <button type="button" class="btn-modal btn-cancelar" onclick="cerrarModal()">Cancelar</button>
                    <button type="submit" class="btn-modal btn-confirmar">Sí, quitar</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        // ============================================
        // FUNCIONES DEL MODAL (Restauradas)
        // ============================================
        function abrirModal(id, nombre) {
            document.getElementById('modal-usuario-id').value = id;
            document.getElementById('modal-mensaje').innerHTML = `¿Estás seguro de que deseas quitar a <strong>${nombre}</strong> como gestor? Los tickets que tenga asignados quedarán sin gestor.`;
            document.getElementById('modalEliminar').classList.add('active');
        }

        function cerrarModal() {
            document.getElementById('modalEliminar').classList.remove('active');
        }

        // Cerrar el modal si se hace clic fuera de la caja
        document.getElementById('modalEliminar').addEventListener('click', function(e) {
            if (e.target === this) {
                cerrarModal();
            }
        });

        // ============================================
        // OCULTAR NOTIFICACIÓN DE ÉXITO/ERROR
        // ============================================
        document.addEventListener('DOMContentLoaded', function() {
            const mensajeExito = document.querySelector('.mensaje-exito');
            const mensajeError = document.querySelector('.mensaje-error');

            function ocultarMensaje(elemento) {
                if (elemento) {
                    elemento.style.transition = 'opacity 0.5s ease';
                    elemento.style.opacity = '0';
                    setTimeout(function() {
                        elemento.style.display = 'none';
                    }, 500);
                }
            }

            // 1 segundo = 1000 ms
            if (mensajeExito) {
                setTimeout(() => ocultarMensaje(mensajeExito), 1000);
            }
            if (mensajeError) {
                setTimeout(() => ocultarMensaje(mensajeError), 1000);
            }
        });
    </script>
</body>
</html>