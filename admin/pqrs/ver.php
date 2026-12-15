<?php
// admin/pqrs/ver.php - Detalle completo de una PQRS (Admin/Supervisor)

require_once '../../includes/config.php';
require_once '../../includes/auth_check.php';
require_once '../../includes/pqrs_helpers.php';
require_once '../../includes/email_config.php';

// ============================================
// 1. VERIFICAR SESIÓN Y ROL
// ============================================
if (!isset($_SESSION['usuario_id'])) {
    header('Location: ../../login.php');
    exit();
}

$rol_usuario = (int)($_SESSION['rol'] ?? 3);
$usuario_id  = (int)$_SESSION['usuario_id'];

if ($rol_usuario === 1) {
    // Admin
} elseif ($rol_usuario === 2) {
    $stmt = $pdo->prepare("SELECT COUNT(*) AS tiene_permiso FROM permisos_usuarios pu JOIN modulos m ON pu.modulo_id = m.id WHERE pu.usuario_id = ? AND m.nombre = 'PQRS' AND m.activo = 1");
    $stmt->execute([$usuario_id]);
    if ((int)($stmt->fetch(PDO::FETCH_ASSOC)['tiene_permiso'] ?? 0) === 0) {
        $_SESSION['error'] = "❌ No tienes permiso para ver esta PQRS.";
        header('Location: ../../aplicaciones/otros/pqrs/index.php');
        exit();
    }
} else {
    $id_redir = intval($_GET['id'] ?? 0);
    header('Location: ../../aplicaciones/otros/pqrs/ver.php?id=' . $id_redir);
    exit();
}

$usuario = obtenerUsuario();
$nombre_usuario = $usuario['nombre_completo'];

// ============================================
// 2. VALIDAR ID
// ============================================
$pqrs_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
if ($pqrs_id <= 0) {
    $_SESSION['error'] = "❌ PQRS no válida";
    header('Location: index.php');
    exit();
}

// ============================================
// 3. CARGAR LA PQRS
// ============================================
$stmt = $pdo->prepare("SELECT p.*, u.nombre_completo AS gestor_principal_nombre, u.usuario AS gestor_principal_usuario, u.email AS gestor_principal_email, u.cargo AS gestor_principal_cargo FROM pqrs p LEFT JOIN usuarios u ON p.gestor_principal_id = u.id WHERE p.id = ? LIMIT 1");
$stmt->execute([$pqrs_id]);
$pqrs = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$pqrs) {
    $_SESSION['error'] = "❌ La PQRS no existe o fue eliminada";
    header('Location: index.php');
    exit();
}

verificarVencimientoPQRS($pdo, $pqrs_id);

$stmt = $pdo->prepare("SELECT p.*, u.nombre_completo AS gestor_principal_nombre, u.usuario AS gestor_principal_usuario, u.email AS gestor_principal_email, u.cargo AS gestor_principal_cargo FROM pqrs p LEFT JOIN usuarios u ON p.gestor_principal_id = u.id WHERE p.id = ? LIMIT 1");
$stmt->execute([$pqrs_id]);
$pqrs = $stmt->fetch(PDO::FETCH_ASSOC);

$ticket_cerrado = ($pqrs['estado'] === 'cerrado');

// ============================================
// 4. PROCESAR ACCIONES POST
// ============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    
    if ($ticket_cerrado && $action !== 'reabrir') {
        $_SESSION['error'] = "🔒 Este ticket está cerrado. Solo puedes reabrirlo.";
        header("Location: ver.php?id=$pqrs_id");
        exit();
    }
    
    try {
        // --- COMENTAR ---
        if ($action === 'comentar') {
            $texto = trim($_POST['mensaje'] ?? '');
            $archivo_info = null;
            if (!empty($_FILES['archivo']['name'])) {
                $archivo_info = procesarArchivoSubido($_FILES['archivo'], $pqrs['codigo']);
                if (isset($archivo_info['error'])) {
                    $_SESSION['error'] = "❌ " . $archivo_info['error'];
                    header("Location: ver.php?id=$pqrs_id"); exit();
                }
            }
            if (empty($texto) && !$archivo_info) {
                $_SESSION['error'] = "❌ Escribe un mensaje o adjunta un archivo";
            } else {
                if ($archivo_info) {
                    $stmt = $pdo->prepare("INSERT INTO pqrs_mensajes (pqrs_id, usuario_id, mensaje, tipo, archivo, archivo_tipo, archivo_nombre_original, leido, creado_el) VALUES (?, ?, ?, 'comentario', ?, ?, ?, 0, NOW())");
                    $stmt->execute([$pqrs_id, $usuario_id, $texto, $archivo_info['archivo'], $archivo_info['archivo_tipo'], $archivo_info['archivo_nombre_original']]);
                } else {
                    $stmt = $pdo->prepare("INSERT INTO pqrs_mensajes (pqrs_id, usuario_id, mensaje, tipo, leido, creado_el) VALUES (?, ?, ?, 'comentario', 0, NOW())");
                    $stmt->execute([$pqrs_id, $usuario_id, $texto]);
                }
                $pdo->prepare("UPDATE pqrs SET actualizado_el = NOW() WHERE id = ?")->execute([$pqrs_id]);
                $_SESSION['mensaje'] = "✅ Comentario publicado";
            }
            header("Location: ver.php?id=$pqrs_id"); exit();
        }
        
        // --- CAMBIAR ESTADO ---
        elseif ($action === 'cambiar_estado') {
            $nuevo_estado = $_POST['nuevo_estado'] ?? '';
            if (!in_array($nuevo_estado, ['abierto', 'en_proceso', 'analisis_servicio_cliente', 'cerrado'])) {
                $_SESSION['error'] = "❌ Estado no válido";
            } elseif ($nuevo_estado === $pqrs['estado']) {
                $_SESSION['error'] = "❌ La PQRS ya está en ese estado";
            } else {
                $estado_anterior = $pqrs['estado'];
                if ($nuevo_estado === 'cerrado') {
                    $stmt = $pdo->prepare("UPDATE pqrs SET estado = ?, fecha_cierre = NOW(), actualizado_el = NOW() WHERE id = ?");
                } else {
                    $stmt = $pdo->prepare("UPDATE pqrs SET estado = ?, actualizado_el = NOW() WHERE id = ?");
                }
                $stmt->execute([$nuevo_estado, $pqrs_id]);
                registrarEventoSistema($pdo, $pqrs_id, $usuario_id, 'cambio_estado', $estado_anterior, $nuevo_estado);
                $_SESSION['mensaje'] = "✅ Estado cambiado a " . estadoLegible($nuevo_estado);
            }
            header("Location: ver.php?id=$pqrs_id"); exit();
        }
        
        // --- CERRAR PQRS ---
        elseif ($action === 'cerrar') {
            if ($pqrs['estado'] === 'cerrado') {
                $_SESSION['error'] = "❌ La PQRS ya está cerrada";
            } else {
                $estado_anterior = $pqrs['estado'];
                $stmt = $pdo->prepare("UPDATE pqrs SET estado = 'cerrado', fecha_cierre = NOW(), actualizado_el = NOW() WHERE id = ?");
                $stmt->execute([$pqrs_id]);
                registrarEventoSistema($pdo, $pqrs_id, $usuario_id, 'cierre', $estado_anterior, 'cerrado');
                $_SESSION['mensaje'] = "✅ PQRS cerrada correctamente";
            }
            header("Location: ver.php?id=$pqrs_id"); exit();
        }
        
        // --- REABRIR PQRS ---
        elseif ($action === 'reabrir') {
            if ($pqrs['estado'] !== 'cerrado') {
                $_SESSION['error'] = "❌ Solo se pueden reabrir PQRS cerradas";
            } else {
                $stmt = $pdo->prepare("UPDATE pqrs SET estado = 'abierto', fecha_cierre = NULL, actualizado_el = NOW() WHERE id = ?");
                $stmt->execute([$pqrs_id]);
                registrarEventoSistema($pdo, $pqrs_id, $usuario_id, 'reapertura', 'cerrado', 'abierto');
                $_SESSION['mensaje'] = "✅ PQRS reabierta. Ahora está en estado Abierto.";
            }
            header("Location: ver.php?id=$pqrs_id"); exit();
        }
        
        // --- ASIGNAR PRINCIPAL ---
        elseif ($action === 'asignar_principal') {
            $nuevo_gestor_id = intval($_POST['gestor_id'] ?? 0);
            if ($nuevo_gestor_id <= 0) {
                $_SESSION['error'] = "❌ Debes seleccionar un gestor";
            } else {
                $stmt = $pdo->prepare("SELECT u.id, u.nombre_completo, u.email FROM usuarios u INNER JOIN pqrs_gestores_usuarios gu ON gu.usuario_id = u.id AND gu.activo = 1 WHERE u.id = ? AND u.activo = 1 LIMIT 1");
                $stmt->execute([$nuevo_gestor_id]);
                $nuevo_gestor = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$nuevo_gestor) {
                    $_SESSION['error'] = "❌ Usuario no válido o no es gestor";
                } else {
                    $gestor_anterior = $pqrs['gestor_principal_nombre'] ?? null;
                    $pdo->prepare("UPDATE pqrs SET gestor_principal_id = ?, fecha_asignacion = NOW(), actualizado_el = NOW() WHERE id = ?")->execute([$nuevo_gestor_id, $pqrs_id]);
                    $pdo->prepare("INSERT IGNORE INTO pqrs_gestores (pqrs_id, usuario_id, asignado_por, fecha_asignacion) VALUES (?, ?, ?, NOW())")->execute([$pqrs_id, $nuevo_gestor_id, $usuario_id]);
                    $accion_tipo = $gestor_anterior ? 'reasignacion' : 'asignacion';
                    registrarEventoSistema($pdo, $pqrs_id, $usuario_id, $accion_tipo, $gestor_anterior, $nuevo_gestor['nombre_completo']);
                    if (!empty($nuevo_gestor['email'])) {
                        enviarNotificacionAsignacionPQRS($nuevo_gestor['email'], $nuevo_gestor['nombre_completo'], $pqrs, $nombre_usuario);
                    }
                    $_SESSION['mensaje'] = "✅ Gestor asignado: " . $nuevo_gestor['nombre_completo'];
                }
            }
            header("Location: ver.php?id=$pqrs_id"); exit();
        }
        
        // --- AGREGAR COLABORADOR ---
        elseif ($action === 'agregar_gestor') {
            $nuevo_gestor_id = intval($_POST['gestor_id'] ?? 0);
            if ($nuevo_gestor_id <= 0) {
                $_SESSION['error'] = "❌ Debes seleccionar un gestor";
            } elseif ($nuevo_gestor_id == $pqrs['gestor_principal_id']) {
                $_SESSION['error'] = "❌ Ese usuario ya es el gestor principal";
            } else {
                $stmt = $pdo->prepare("SELECT u.id, u.nombre_completo, u.email FROM usuarios u INNER JOIN pqrs_gestores_usuarios gu ON gu.usuario_id = u.id AND gu.activo = 1 WHERE u.id = ? AND u.activo = 1 LIMIT 1");
                $stmt->execute([$nuevo_gestor_id]);
                $nuevo_gestor = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$nuevo_gestor) {
                    $_SESSION['error'] = "❌ Usuario no válido";
                } else {
                    $stmt = $pdo->prepare("SELECT 1 FROM pqrs_gestores WHERE pqrs_id = ? AND usuario_id = ? LIMIT 1");
                    $stmt->execute([$pqrs_id, $nuevo_gestor_id]);
                    if ($stmt->fetch()) {
                        $_SESSION['error'] = "❌ Ese gestor ya está asignado a esta PQRS";
                    } else {
                        $pdo->prepare("INSERT INTO pqrs_gestores (pqrs_id, usuario_id, asignado_por, fecha_asignacion) VALUES (?, ?, ?, NOW())")->execute([$pqrs_id, $nuevo_gestor_id, $usuario_id]);
                        registrarEventoSistema($pdo, $pqrs_id, $usuario_id, 'agregar_gestor', null, $nuevo_gestor['nombre_completo']);
                        if (!empty($nuevo_gestor['email'])) {
                            enviarNotificacionColaboradorPQRS($nuevo_gestor['email'], $nuevo_gestor['nombre_completo'], $pqrs, $nombre_usuario);
                        }
                        $_SESSION['mensaje'] = "✅ Gestor añadido: " . $nuevo_gestor['nombre_completo'];
                    }
                }
            }
            header("Location: ver.php?id=$pqrs_id"); exit();
        }
        
        // --- QUITAR COLABORADOR ---
        elseif ($action === 'quitar_gestor') {
            $gestor_a_quitar = intval($_POST['gestor_id'] ?? 0);
            if ($gestor_a_quitar <= 0) {
                $_SESSION['error'] = "❌ Gestor no válido";
            } else {
                $stmt = $pdo->prepare("SELECT u.nombre_completo FROM usuarios u WHERE u.id = ?");
                $stmt->execute([$gestor_a_quitar]);
                $gestor_info = $stmt->fetch(PDO::FETCH_ASSOC);
                $stmt = $pdo->prepare("DELETE FROM pqrs_gestores WHERE pqrs_id = ? AND usuario_id = ?");
                $stmt->execute([$pqrs_id, $gestor_a_quitar]);
                if ($stmt->rowCount() > 0) {
                    registrarEventoSistema($pdo, $pqrs_id, $usuario_id, 'quitar_gestor', $gestor_info['nombre_completo'] ?? null, null);
                    $_SESSION['mensaje'] = "✅ Gestor removido";
                } else {
                    $_SESSION['error'] = "❌ No se pudo remover el gestor";
                }
            }
            header("Location: ver.php?id=$pqrs_id"); exit();
        }
        
        // --- GUARDAR FECHA LÍMITE ---
        elseif ($action === 'guardar_fecha_limite') {
            $tipo_fecha = $_POST['tipo_fecha'] ?? 'sin_fecha';
            $fecha_anterior = $pqrs['fecha_limite'] ?? null;
            
            if ($tipo_fecha === 'sin_fecha') {
                // 🆕 Solo limpia la fecha y deja la PQRS en proceso
                $pdo->prepare("UPDATE pqrs SET fecha_limite = NULL, dias_plazo = NULL, estado = 'en_proceso', actualizado_el = NOW() WHERE id = ?")->execute([$pqrs_id]);
                
                if (!empty($fecha_anterior)) {
                    registrarEventoSistema($pdo, $pqrs_id, $usuario_id, 'fecha_limite_cancelada', $fecha_anterior, null);
                }
                $_SESSION['mensaje'] = "✅ Plazo eliminado. La PQRS sigue en proceso.";
                
            } elseif ($tipo_fecha === 'con_fecha') {
                $fechas_json = $_POST['fechas_seleccionadas'] ?? '[]';
                $fechas = json_decode($fechas_json, true);
                
                if (empty($fechas) || !is_array($fechas)) {
                    $_SESSION['error'] = "❌ Debes seleccionar al menos un día en el calendario";
                } else {
                    sort($fechas);
                    // 🆕 Guardamos la fecha a las 00:00:00 para que el conteo de días sea exacto
                    $fecha_limite = end($fechas) . ' 00:00:00';
                    $dias_plazo = count($fechas);
                    
                    $fecha_obj = DateTime::createFromFormat('Y-m-d', substr($fecha_limite, 0, 10));
                    if (!$fecha_obj || $fecha_obj < new DateTime('today')) {
                        $_SESSION['error'] = "❌ La fecha límite no puede ser anterior a hoy";
                    } else {
                        $nuevo_estado = 'en_proceso'; // Siempre en proceso al asignar plazo
                        $pdo->prepare("UPDATE pqrs SET fecha_limite = ?, dias_plazo = ?, estado = ?, actualizado_el = NOW() WHERE id = ?")->execute([$fecha_limite, $dias_plazo, $nuevo_estado, $pqrs_id]);
                        
                        $mensaje_fecha = $dias_plazo . ' día' . ($dias_plazo > 1 ? 's' : '') . ' (vence el ' . date('d/m/Y', strtotime($fecha_limite)) . ')';
                        registrarEventoSistema($pdo, $pqrs_id, $usuario_id, 'fecha_limite', $fecha_anterior, $fecha_limite);
                        $_SESSION['mensaje'] = "✅ Fecha límite guardada: $mensaje_fecha";
                    }
                }
            }
            header("Location: ver.php?id=$pqrs_id"); exit();
        }

        // --- DEVOLVER A EN PROCESO ---
        elseif ($action === 'devolver_a_proceso') {
            if ($pqrs['estado'] === 'cerrado') {
                $_SESSION['error'] = "❌ Debes reabrir la PQRS primero";
            } else {
                $tipo_fecha = $_POST['tipo_fecha'] ?? 'sin_fecha';
                $nueva_fecha = null;
                $nuevos_dias = null;
                if ($tipo_fecha === 'con_fecha') {
                    $fechas_json = $_POST['fechas_seleccionadas'] ?? '[]';
                    $fechas = json_decode($fechas_json, true);
                    if (!empty($fechas) && is_array($fechas)) {
                        sort($fechas);
                        // 🆕 Igual, guardamos a las 00:00:00
                        $nueva_fecha = end($fechas) . ' 00:00:00';
                        $nuevos_dias = count($fechas);
                    }
                }
                $pdo->prepare("UPDATE pqrs SET estado = 'en_proceso', fecha_limite = ?, dias_plazo = ?, actualizado_el = NOW() WHERE id = ?")->execute([$nueva_fecha, $nuevos_dias, $pqrs_id]);
                registrarEventoSistema($pdo, $pqrs_id, $usuario_id, 'cambio_estado', $pqrs['estado'], 'en_proceso');
                $_SESSION['mensaje'] = "✅ PQRS devuelta a En Proceso" . ($nueva_fecha ? " con nueva fecha límite" : "");
            }
            header("Location: ver.php?id=$pqrs_id"); exit();
        }
        
        // --- CAMBIAR PRIORIDAD ---
        elseif ($action === 'cambiar_prioridad') {
            $nueva_prioridad = $_POST['prioridad'] ?? '';
            if (!in_array($nueva_prioridad, ['alta', 'media', 'baja'])) {
                $_SESSION['error'] = "❌ Prioridad no válida";
            } elseif ($nueva_prioridad === $pqrs['prioridad']) {
                $_SESSION['error'] = "❌ La PQRS ya tiene esa prioridad";
            } else {
                $pdo->prepare("UPDATE pqrs SET prioridad = ?, actualizado_el = NOW() WHERE id = ?")->execute([$nueva_prioridad, $pqrs_id]);
                registrarEventoSistema($pdo, $pqrs_id, $usuario_id, 'prioridad_cambiada', $pqrs['prioridad'], $nueva_prioridad);
                $_SESSION['mensaje'] = "✅ Prioridad cambiada a " . ucfirst($nueva_prioridad);
            }
            header("Location: ver.php?id=$pqrs_id"); exit();
        }
        
        else {
            $_SESSION['error'] = "❌ Acción no reconocida";
            header("Location: ver.php?id=$pqrs_id"); exit();
        }
        
    } catch (Exception $e) {
        $_SESSION['error'] = "❌ Error: " . $e->getMessage();
        header("Location: ver.php?id=$pqrs_id"); exit();
    }
}

// ============================================
// 5. RECARGAR PQRS
// ============================================
$stmt = $pdo->prepare("SELECT p.*, u.nombre_completo AS gestor_principal_nombre, u.usuario AS gestor_principal_usuario, u.email AS gestor_principal_email, u.cargo AS gestor_principal_cargo FROM pqrs p LEFT JOIN usuarios u ON p.gestor_principal_id = u.id WHERE p.id = ? LIMIT 1");
$stmt->execute([$pqrs_id]);
$pqrs = $stmt->fetch(PDO::FETCH_ASSOC);
$ticket_cerrado = ($pqrs['estado'] === 'cerrado');

// ============================================
// 6. PERMISOS
// ============================================
$puede_ver                = true;
$puede_comentar           = !$ticket_cerrado;
$puede_adjuntar           = !$ticket_cerrado;
$puede_cambiar_estado     = !$ticket_cerrado;
$puede_cerrar             = !$ticket_cerrado;
$puede_reabrir            = $ticket_cerrado;
$puede_asignar_principal  = !$ticket_cerrado;
$puede_gestionar_gestores = !$ticket_cerrado;
$puede_ver_historial      = true;

// ============================================
// 7. CARGAR GESTORES
// ============================================
$gestores_asignados = obtenerGestoresDePQRS($pdo, $pqrs_id);

$stmt = $pdo->query("SELECT u.id, u.nombre_completo, u.usuario, u.cargo FROM usuarios u INNER JOIN pqrs_gestores_usuarios gu ON gu.usuario_id = u.id AND gu.activo = 1 WHERE u.activo = 1 ORDER BY u.nombre_completo ASC");
$gestores_disponibles = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ============================================
// 8. CARGAR MENSAJES
// ============================================
$stmt = $pdo->prepare("SELECT m.*, u.nombre_completo AS autor_nombre, u.usuario AS autor_usuario, u.cargo AS autor_cargo FROM pqrs_mensajes m LEFT JOIN usuarios u ON m.usuario_id = u.id WHERE m.pqrs_id = ? ORDER BY m.creado_el ASC");
$stmt->execute([$pqrs_id]);
$mensajes = $stmt->fetchAll(PDO::FETCH_ASSOC);

marcarMensajesLeidos($pdo, $pqrs_id, $usuario_id);

// ============================================
// 9. RECUPERAR MENSAJES FLASH
// ============================================
$mensaje = $_SESSION['mensaje'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['mensaje'], $_SESSION['error']);

// ============================================
// 10. ESTADOS Y TIPOS
// ============================================
$estados = [
    'abierto'                  => ['texto' => 'Abierto',                 'clase' => 'estado-abierto',   'icono' => 'fa-folder-open'],
    'en_proceso'               => ['texto' => 'En Proceso',              'clase' => 'estado-proceso',   'icono' => 'fa-spinner'],
    'analisis_servicio_cliente'=> ['texto' => 'Análisis Serv. Cliente',  'clase' => 'estado-analisis',  'icono' => 'fa-search'],
    'cerrado'                  => ['texto' => 'Cerrado',                 'clase' => 'estado-cerrado',   'icono' => 'fa-check-circle']
];

$tipos_solicitud = [
    'PETICION'     => 'Petición',
    'QUEJA'        => 'Queja',
    'RECLAMO'      => 'Reclamo',
    'SUGERENCIA'   => 'Sugerencia',
    'FELICITACION' => 'Felicitación'
];

$prioridades = [
    'alta'  => ['texto' => 'Alta',  'clase' => 'prio-alta',  'icono' => 'fa-exclamation-circle'],
    'media' => ['texto' => 'Media', 'clase' => 'prio-media', 'icono' => 'fa-minus-circle'],
    'baja'  => ['texto' => 'Baja',  'clase' => 'prio-baja',  'icono' => 'fa-arrow-down']
];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($pqrs['codigo']); ?> | PQRSF</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/themes/material_green.css">
    <script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
    <script src="https://cdn.jsdelivr.net/npm/flatpickr/dist/l10n/es.js"></script>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Poppins', sans-serif; background: #d3d3d3; color: #2c3e50; }
        .container { max-width: 1400px; margin: 0 auto; padding: 20px; }

        .header { background: #12232b; margin-bottom: 30px; border-bottom: 3px solid #173742; }
        .header .container { display: flex; justify-content: space-between; align-items: center; }
        .logo img { width: 130px; }
        .logo-subtitle { color: #8aa8b8; font-size: 14px; margin-top: -5px; }
        .btn-volver { background: #445960; color: white; padding: 8px 15px; text-decoration: none; border-radius: 8px; transition: all 0.3s; font-size: 14px; display: inline-flex; align-items: center; gap: 8px; }
        .btn-volver:hover { background: #ffc107; color: #12232b; transform: translateY(-2px); }

        .mensaje-exito, .mensaje-error { padding: 12px 18px; border-radius: 8px; margin-bottom: 20px; display: flex; align-items: center; gap: 10px; font-size: 14px; }
        .mensaje-exito { background: #d4edda; color: #155724; border-left: 4px solid #27ae60; }
        .mensaje-error { background: #f8d7da; color: #721c24; border-left: 4px solid #e74c3c; }

        .aviso-bloqueado { background: linear-gradient(135deg, #e8f8f5, #d5f5e3); border: 2px solid #27ae60; border-left: 6px solid #1e8449; border-radius: 12px; padding: 16px 20px; margin-bottom: 20px; display: flex; align-items: center; gap: 15px; box-shadow: 0 4px 15px rgba(39,174,96,0.15); }
        .aviso-bloqueado i { font-size: 28px; color: #1e8449; flex-shrink: 0; }
        .aviso-bloqueado strong { font-size: 15px; color: #1a7a3a; display: block; margin-bottom: 3px; }
        .aviso-bloqueado p { font-size: 13px; color: #196f3d; margin: 0; }

        .pqrs-header-card { background: white; border-radius: 16px; padding: 20px 25px; margin-bottom: 20px; box-shadow: 0 2px 15px rgba(0,0,0,0.08); display: flex; justify-content: space-between; align-items: center; gap: 20px; flex-wrap: wrap; border-left: 6px solid #e67e22; }
        .pqrs-header-card.estado-abierto { border-left-color: #f39c12; }
        .pqrs-header-card.estado-en_proceso { border-left-color: #3498db; }
        .pqrs-header-card.estado-analisis_servicio_cliente { border-left-color: #9b59b6; }
        .pqrs-header-card.estado-cerrado { border-left-color: #27ae60; }

        .pqrs-titulo h1 { font-size: 22px; color: #12232b; margin-bottom: 5px; display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
        .pqrs-titulo .codigo { font-size: 13px; background: #e8f0fe; color: #173742; padding: 3px 12px; border-radius: 10px; font-weight: 700; }
        .pqrs-titulo .asunto { font-size: 14px; color: #7f8c8d; font-weight: 400; }

        .pqrs-header-badges { display: flex; gap: 10px; flex-wrap: wrap; }

        .badge-estado { padding: 6px 15px; border-radius: 20px; font-size: 12px; font-weight: 600; display: inline-flex; align-items: center; gap: 6px; }
        .estado-abierto { background: #fef9e7; color: #7f6000; border: 1px solid #f39c12; }
        .estado-proceso { background: #d6eaf8; color: #1a5276; border: 1px solid #3498db; }
        .estado-analisis { background: #ebdef0; color: #6c3483; border: 1px solid #9b59b6; }
        .estado-cerrado { background: #d5f5e3; color: #1a7a3a; border: 1px solid #27ae60; }

        .badge-prioridad { padding: 6px 15px; border-radius: 20px; font-size: 12px; font-weight: 600; display: inline-flex; align-items: center; gap: 6px; }
        .prio-alta { background: #fadbd8; color: #922b21; border: 1px solid #e74c3c; }
        .prio-media { background: #fef9e7; color: #7f6000; border: 1px solid #f39c12; }
        .prio-baja { background: #eafaf1; color: #196f3d; border: 1px solid #27ae60; }

        .pqrs-grid { display: grid; grid-template-columns: 1fr 380px; gap: 20px; margin-bottom: 20px; }
        @media (max-width: 1024px) { .pqrs-grid { grid-template-columns: 1fr; } }

        .card { background: white; border-radius: 16px; padding: 22px; box-shadow: 0 2px 15px rgba(0,0,0,0.08); margin-bottom: 20px; }
        .card h3 { font-size: 15px; color: #12232b; margin-bottom: 15px; border-left: 3px solid #e67e22; padding-left: 12px; display: flex; align-items: center; gap: 8px; }
        .card h3 i { color: #e67e22; font-size: 14px; }

        .datos-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 12px; }
        .dato-item { padding: 10px 12px; background: #f8f9fa; border-radius: 8px; border-left: 3px solid #173742; }
        .dato-label { font-size: 10.5px; color: #7f8c8d; text-transform: uppercase; letter-spacing: 0.5px; font-weight: 600; margin-bottom: 3px; }
        .dato-valor { font-size: 13.5px; color: #12232b; font-weight: 500; word-break: break-word; }

        .descripcion-box { margin-top: 15px; padding: 15px; background: #fafafa; border-radius: 10px; border: 1px solid #f0f0f0; font-size: 13.5px; line-height: 1.6; color: #2c3e50; white-space: pre-wrap; max-height: 300px; overflow-y: auto; }

        .acciones-seccion { display: flex; flex-direction: column; gap: 12px; }
        .accion-grupo { padding: 12px; background: #f8f9fa; border-radius: 10px; border: 1px solid #e9ecef; }
        .accion-grupo label { font-size: 11px; font-weight: 600; color: #445960; text-transform: uppercase; letter-spacing: 0.3px; display: block; margin-bottom: 6px; }
        .accion-grupo select, .accion-grupo input[type="text"] { width: 100%; padding: 8px 12px; border: 2px solid #e0e0e0; border-radius: 6px; font-family: 'Poppins', sans-serif; font-size: 13px; background: white; color: #2c3e50; cursor: pointer; }
        .accion-grupo select:focus, .accion-grupo input:focus { outline: none; border-color: #173742; }

        .btn { padding: 9px 16px; border: none; border-radius: 7px; cursor: pointer; font-family: 'Poppins', sans-serif; font-weight: 600; font-size: 13px; display: inline-flex; align-items: center; justify-content: center; gap: 7px; transition: all 0.25s ease; text-decoration: none; width: 100%; }
        .btn-primary { background: linear-gradient(135deg, #173742, #1a4a55); color: white; }
        .btn-primary:hover { transform: translateY(-2px); box-shadow: 0 4px 12px rgba(23,55,66,0.3); }
        .btn-success { background: linear-gradient(135deg, #27ae60, #2ecc71); color: white; }
        .btn-success:hover { transform: translateY(-2px); box-shadow: 0 4px 12px rgba(39,174,96,0.3); }
        .btn-danger { background: linear-gradient(135deg, #c0392b, #e74c3c); color: white; }
        .btn-danger:hover { transform: translateY(-2px); box-shadow: 0 4px 12px rgba(231,76,60,0.3); }
        .btn-warning { background: linear-gradient(135deg, #d68910, #f39c12); color: white; }
        .btn-warning:hover { transform: translateY(-2px); box-shadow: 0 4px 12px rgba(243,156,18,0.3); }

        .btn-reabrir { background: linear-gradient(135deg, #1e8449, #27ae60); color: white; padding: 14px 20px; font-size: 15px; font-weight: 700; border-radius: 10px; box-shadow: 0 4px 15px rgba(39,174,96,0.4); transition: all 0.3s ease; }
        .btn-reabrir:hover { transform: translateY(-3px); box-shadow: 0 6px 20px rgba(39,174,96,0.5); }

        .gestores-lista { display: flex; flex-direction: column; gap: 8px; }
        .gestor-card { display: flex; align-items: center; gap: 10px; padding: 8px 12px; background: #f8f9fa; border-radius: 8px; border-left: 3px solid #3498db; }
        .gestor-card.principal { border-left-color: #e67e22; background: #fef9e7; }
        .gestor-avatar { width: 32px; height: 32px; border-radius: 50%; background: linear-gradient(135deg, #173742, #1a4a55); color: white; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 12px; flex-shrink: 0; }
        .gestor-card.principal .gestor-avatar { background: linear-gradient(135deg, #d68910, #f39c12); }
        .gestor-info-mini { flex: 1; min-width: 0; }
        .gestor-info-mini .nombre { font-weight: 600; font-size: 13px; color: #12232b; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .gestor-info-mini .rol { font-size: 11px; color: #7f8c8d; }
        .btn-remove-mini { background: transparent; border: none; color: #e74c3c; cursor: pointer; padding: 5px; border-radius: 5px; transition: all 0.2s; }
        .btn-remove-mini:hover { background: #fadbd8; }

        .timeline { display: flex; flex-direction: column; gap: 12px; max-height: 600px; overflow-y: auto; padding-right: 8px; }
        .timeline::-webkit-scrollbar { width: 6px; }
        .timeline::-webkit-scrollbar-thumb { background: #b0b0b0; border-radius: 3px; }

        .timeline-item { display: flex; gap: 12px; padding: 12px; border-radius: 10px; background: #f8f9fa; border-left: 3px solid #3498db; }
        .timeline-item.sistema { background: #f0f2f5; border-left-color: #7f8c8d; padding: 8px 12px; }
        .timeline-item.sistema .timeline-icono { background: #7f8c8d; }

        .timeline-icono { width: 34px; height: 34px; border-radius: 50%; background: #3498db; color: white; display: flex; align-items: center; justify-content: center; flex-shrink: 0; font-size: 13px; font-weight: 700; }
        .timeline-icono.sistema-icono { background: #7f8c8d; }
        .timeline-icono.success-icono { background: #27ae60; }
        .timeline-icono.info-icono { background: #3498db; }
        .timeline-icono.warning-icono { background: #f39c12; }
        .timeline-icono.danger-icono { background: #e74c3c; }

        .timeline-contenido { flex: 1; min-width: 0; }
        .timeline-header { display: flex; justify-content: space-between; align-items: baseline; gap: 10px; margin-bottom: 4px; flex-wrap: wrap; }
        .timeline-autor { font-weight: 600; font-size: 12.5px; color: #12232b; }
        .timeline-autor.sistema-autor { color: #7f8c8d; font-style: italic; }
        .timeline-fecha { font-size: 11px; color: #95a5a6; white-space: nowrap; }
        .timeline-mensaje { font-size: 13px; color: #2c3e50; line-height: 1.5; white-space: pre-wrap; word-break: break-word; }
        .timeline-item.sistema .timeline-mensaje { font-size: 12.5px; color: #7f8c8d; }

        .timeline-adjunto { margin-top: 8px; display: inline-block; }
        .timeline-adjunto img { max-width: 100%; max-height: 200px; border-radius: 8px; cursor: pointer; border: 1px solid #e0e0e0; transition: transform 0.2s; }
        .timeline-adjunto img:hover { transform: scale(1.02); }
        .timeline-adjunto-pdf { display: inline-flex; align-items: center; gap: 8px; padding: 8px 12px; background: white; border: 1px solid #e0e0e0; border-radius: 8px; text-decoration: none; color: #2c3e50; font-size: 12.5px; transition: all 0.2s; }
        .timeline-adjunto-pdf:hover { border-color: #e74c3c; background: #fef5f5; }
        .timeline-adjunto-pdf i { color: #e74c3c; font-size: 18px; }

        .form-respuesta { margin-top: 15px; padding: 15px; background: #f8f9fa; border-radius: 10px; border: 1px solid #e9ecef; }
        .form-respuesta textarea { width: 100%; min-height: 70px; padding: 10px 12px; border: 2px solid #e0e0e0; border-radius: 8px; font-family: 'Poppins', sans-serif; font-size: 13px; resize: vertical; color: #2c3e50; }
        .form-respuesta textarea:focus { outline: none; border-color: #173742; box-shadow: 0 0 0 3px rgba(23,55,66,0.1); }
        .form-respuesta-acciones { display: flex; justify-content: space-between; align-items: center; margin-top: 10px; gap: 10px; flex-wrap: wrap; }
        .archivo-preview { display: flex; align-items: center; gap: 8px; padding: 6px 10px; background: white; border: 1px solid #e0e0e0; border-radius: 6px; font-size: 12px; color: #2c3e50; display: none; }
        .archivo-preview.visible { display: inline-flex; }
        .archivo-preview button { background: none; border: none; color: #e74c3c; cursor: pointer; padding: 2px; }

        .btn-adjuntar { background: #ecf0f1; color: #2c3e50; padding: 8px 14px; border: none; border-radius: 7px; cursor: pointer; font-size: 13px; font-weight: 600; display: inline-flex; align-items: center; gap: 6px; transition: all 0.2s; }
        .btn-adjuntar:hover { background: #d5dbdb; }

        .empty-info { text-align: center; padding: 25px 15px; color: #7f8c8d; font-size: 13px; }
        .empty-info i { font-size: 32px; color: #d3d3d3; display: block; margin-bottom: 8px; }

        .badge-fecha { padding: 6px 12px; border-radius: 20px; font-size: 11px; font-weight: 600; display: inline-flex; align-items: center; gap: 5px; white-space: nowrap; }
        .badge-fecha.fecha-ok { background: #eafaf1; color: #196f3d; border: 1px solid #27ae60; }
        .badge-fecha.fecha-proxima { background: #fef9e7; color: #7f6000; border: 1px solid #f39c12; }
        .badge-fecha.fecha-hoy { background: #fadbd8; color: #922b21; border: 1px solid #e74c3c; animation: pulse 2s infinite; }
        .badge-fecha.fecha-vencida { background: #f5b7b1; color: #7b241c; border: 1px solid #c0392b; }

        @keyframes pulse { 0%, 100% { transform: scale(1); } 50% { transform: scale(1.05); } }

        .flatpickr-calendar.inline { box-shadow: none; border: 2px solid #e0e0e0; border-radius: 10px; }
        .dia-chip { background: #e8f0fe; color: #173742; padding: 4px 10px; border-radius: 14px; font-size: 11px; font-weight: 600; display: inline-flex; align-items: center; gap: 4px; }

        @media (max-width: 768px) {
            .header .container { flex-direction: column; gap: 15px; text-align: center; }
            .pqrs-header-card { flex-direction: column; align-items: flex-start; }
            .pqrs-header-badges { width: 100%; }
            .datos-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>

    <header class="header">
        <div class="container">
            <div class="logo">
                <img src="../../uploads/logo/30-años-blanco.webp" alt="logo intranet">
                <p class="logo-subtitle">| PQRSF · Detalle</p>
            </div>
            <a href="index.php" class="btn-volver">
                <i class="fas fa-arrow-left"></i> Volver al listado
            </a>
        </div>
    </header>

    <div class="container">

        <?php if ($mensaje): ?>
            <div class="mensaje-exito" id="mensajeExito">
                <i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($mensaje); ?>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="mensaje-error">
                <i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error); ?>
            </div>
        <?php endif; ?>

        <?php if ($ticket_cerrado): ?>
            <div class="aviso-bloqueado">
                <i class="fas fa-lock"></i>
                <div>
                    <strong>Este ticket está cerrado</strong>
                    <p>No puedes editar ni comentar. Solo puedes reabrirlo para volver a trabajar en él.</p>
                </div>
            </div>
        <?php endif; ?>

        <?php
        $estado_info = $estados[$pqrs['estado']] ?? $estados['abierto'];
        $prioridad_info = $prioridades[$pqrs['prioridad']] ?? $prioridades['media'];
        $info_limite = infoFechaFimite($pqrs['fecha_limite'] ?? null, $pqrs['dias_plazo'] ?? null);
        ?>
        <div class="pqrs-header-card estado-<?php echo $pqrs['estado']; ?>">
            <div class="pqrs-titulo">
                <h1>
                    <span class="codigo"><?php echo htmlspecialchars($pqrs['codigo']); ?></span>
                    <?php echo htmlspecialchars($pqrs['asunto']); ?>
                </h1>
                <p class="asunto">
                    <?php echo $tipos_solicitud[$pqrs['tipo_solicitud']] ?? $pqrs['tipo_solicitud']; ?>
                    · Creada el <?php echo date('d/m/Y H:i', strtotime($pqrs['marca_temporal'] ?? $pqrs['creado_el'])); ?>
                </p>
            </div>
            <div class="pqrs-header-badges">
                <span class="badge-estado <?php echo $estado_info['clase']; ?>">
                    <i class="fas <?php echo $estado_info['icono']; ?>"></i>
                    <?php echo $estado_info['texto']; ?>
                </span>
                <span class="badge-prioridad <?php echo $prioridad_info['clase']; ?>">
                    <i class="fas <?php echo $prioridad_info['icono']; ?>"></i>
                    <?php echo $prioridad_info['texto']; ?>
                </span>
                <?php if ($info_limite): ?>
                    <span class="badge-fecha <?php echo $info_limite['clase']; ?>">
                        <i class="fas fa-clock"></i>
                        <?php echo $info_limite['texto']; ?>
                    </span>
                <?php endif; ?>
            </div>
        </div>

        <div class="pqrs-grid">

            <div>
                <div class="card">
                    <h3><i class="fas fa-user"></i> Datos del cliente</h3>
                    <div class="datos-grid">
                        <div class="dato-item">
                            <div class="dato-label">Nombre</div>
                            <div class="dato-valor"><?php echo htmlspecialchars($pqrs['nombre_completo']); ?></div>
                        </div>
                        <div class="dato-item">
                            <div class="dato-label">Documento</div>
                            <div class="dato-valor">
                                <?php echo htmlspecialchars($pqrs['tipo_documento'] ?? ''); ?>
                                <?php echo htmlspecialchars($pqrs['documento'] ?? ''); ?>
                            </div>
                        </div>
                        <div class="dato-item">
                            <div class="dato-label">Celular</div>
                            <div class="dato-valor"><?php echo htmlspecialchars($pqrs['celular'] ?? '—'); ?></div>
                        </div>
                        <div class="dato-item">
                            <div class="dato-label">Email</div>
                            <div class="dato-valor"><?php echo htmlspecialchars($pqrs['email_contacto'] ?? '—'); ?></div>
                        </div>
                        <div class="dato-item">
                            <div class="dato-label">Sede de Armotor</div>
                            <div class="dato-valor"><?php echo htmlspecialchars($pqrs['ciudad_concesionario'] ?? '—'); ?></div>
                        </div>
                        <div class="dato-item">
                            <div class="dato-label">Relacionada con VH</div>
                            <div class="dato-valor"><?php echo $pqrs['relacionada_vh'] ? 'Sí' : 'No'; ?></div>
                        </div>
                        <?php if ($pqrs['relacionada_vh']): ?>
                            <div class="dato-item">
                                <div class="dato-label">Marca VH</div>
                                <div class="dato-valor"><?php echo htmlspecialchars($pqrs['marca_vh'] ?? '—'); ?></div>
                            </div>
                            <div class="dato-item">
                                <div class="dato-label">Placa</div>
                                <div class="dato-valor"><?php echo htmlspecialchars($pqrs['placa'] ?? '—'); ?></div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="card">
                    <h3><i class="fas fa-align-left"></i> Descripción del caso</h3>
                    <div class="descripcion-box"><?php echo htmlspecialchars($pqrs['descripcion'] ?? 'Sin descripción'); ?></div>
                </div>

                <div class="card">
                    <h3>
                        <i class="fas fa-comments"></i>
                        Timeline (<?php echo count($mensajes); ?>)
                    </h3>

                    <?php if (empty($mensajes)): ?>
                        <div class="empty-info">
                            <i class="fas fa-comment-slash"></i>
                            No hay actividad todavía
                        </div>
                    <?php else: ?>
                        <div class="timeline">
                            <?php foreach ($mensajes as $m): 
                                $es_sistema = ($m['tipo'] === 'sistema');
                                
                                $iniciales = '?';
                                if ($m['autor_nombre']) {
                                    $partes = explode(' ', trim($m['autor_nombre']));
                                    if (count($partes) >= 2) {
                                        $iniciales = strtoupper(substr($partes[0], 0, 1) . substr($partes[1], 0, 1));
                                    } else {
                                        $iniciales = strtoupper(substr($partes[0], 0, 2));
                                    }
                                }
                                
                                $icono_clase = 'info-icono';
                                $icono = iconoEvento($m['accion'] ?? '');
                                $color = colorEvento($m['accion'] ?? '');
                                if ($color === 'evento-success') $icono_clase = 'success-icono';
                                elseif ($color === 'evento-warning') $icono_clase = 'warning-icono';
                                elseif ($color === 'evento-danger') $icono_clase = 'danger-icono';
                            ?>
                                <div class="timeline-item <?php echo $es_sistema ? 'sistema' : ''; ?>">
                                    <div class="timeline-icono <?php echo $es_sistema ? 'sistema-icono' : $icono_clase; ?>">
                                        <?php if ($es_sistema): ?>
                                            <i class="fas <?php echo $icono; ?>"></i>
                                        <?php else: ?>
                                            <?php echo $iniciales; ?>
                                        <?php endif; ?>
                                    </div>
                                    <div class="timeline-contenido">
                                        <div class="timeline-header">
                                            <span class="timeline-autor <?php echo $es_sistema ? 'sistema-autor' : ''; ?>">
                                                <?php if ($es_sistema): ?>
                                                    Sistema
                                                <?php else: ?>
                                                    <?php echo htmlspecialchars($m['autor_nombre'] ?? 'Usuario'); ?>
                                                    <?php if (!empty($m['autor_cargo'])): ?>
                                                        · <?php echo htmlspecialchars($m['autor_cargo']); ?>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                            </span>
                                            <span class="timeline-fecha">
                                                <?php echo date('d/m/Y H:i', strtotime($m['creado_el'])); ?>
                                            </span>
                                        </div>
                                        <div class="timeline-mensaje">
                                            <?php echo htmlspecialchars($m['mensaje']); ?>
                                        </div>
                                        
                                        <?php if (!empty($m['archivo'])): ?>
                                            <?php if (strpos($m['archivo_tipo'], 'image/') === 0): ?>
                                                <a href="../../uploads/pqrs/<?php echo htmlspecialchars($m['archivo']); ?>" 
                                                    target="_blank" class="timeline-adjunto">
                                                        <img src="../../uploads/pqrs/<?php echo htmlspecialchars($m['archivo']); ?>"  
                                                         alt="<?php echo htmlspecialchars($m['archivo_nombre_original']); ?>"
                                                         loading="lazy">
                                                </a>
                                            <?php else: ?>
                                                <a href="../../uploads/pqrs/<?php echo htmlspecialchars($m['archivo']); ?>" 
                                                   target="_blank"
                                                   download="<?php echo htmlspecialchars($m['archivo_nombre_original']); ?>"
                                                   class="timeline-adjunto-pdf">
                                                    <i class="fas fa-file-pdf"></i>
                                                    <span><?php echo htmlspecialchars($m['archivo_nombre_original']); ?></span>
                                                    <i class="fas fa-download" style="font-size: 12px; color: #7f8c8d;"></i>
                                                </a>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($puede_comentar): ?>
                        <form method="POST" action="" class="form-respuesta" enctype="multipart/form-data" id="formComentario">
                            <input type="hidden" name="action" value="comentar">
                            <textarea name="mensaje" id="textareaMensaje" placeholder="Escribe un comentario o arrastra un archivo..."></textarea>
                            
                            <div class="archivo-preview" id="archivoPreview">
                                <i class="fas fa-paperclip"></i>
                                <span id="archivoNombre"></span>
                                <button type="button" id="btnQuitarArchivo" title="Quitar archivo">
                                    <i class="fas fa-times"></i>
                                </button>
                            </div>
                            
                            <input type="file" name="archivo" id="inputArchivo" 
                                   accept="image/*,application/pdf, .eml" style="display: none;">
                            
                            <div class="form-respuesta-acciones">
                                <button type="button" class="btn-adjuntar" id="btnAdjuntar">
                                    <i class="fas fa-paperclip"></i> Adjuntar archivo
                                </button>
                                <button type="submit" class="btn btn-primary" style="width: auto; padding: 9px 20px;">
                                    <i class="fas fa-paper-plane"></i> Enviar
                                </button>
                            </div>
                            <p style="font-size: 11px; color: #95a5a6; margin-top: 8px;">
                                <i class="fas fa-info-circle"></i>
                                Tip: puedes pegar capturas con <strong>Ctrl+V</strong> directamente
                            </p>
                        </form>
                    <?php else: ?>
                        <div class="form-respuesta" style="background: #f0f2f5; border-color: #d3d3d3; text-align: center; padding: 25px 15px;">
                            <i class="fas fa-lock" style="font-size: 32px; color: #95a5a6; margin-bottom: 10px; display: block;"></i>
                            <p style="color: #7f8c8d; font-size: 13px; margin: 0;">
                                <strong>Chat bloqueado</strong>
                            </p>
                            <p style="color: #95a5a6; font-size: 12px; margin-top: 5px;">
                                Este ticket está cerrado. Reábrelo para poder comentar.
                            </p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div>

                <div class="card">
                    <h3><i class="fas fa-users"></i> Gestores asignados</h3>
                    
                    <?php if (empty($gestores_asignados)): ?>
                        <div class="empty-info">
                            <i class="fas fa-user-slash"></i>
                            Sin gestor asignado
                        </div>
                    <?php else: ?>
                        <div class="gestores-lista">
                            <?php foreach ($gestores_asignados as $g): 
                                $partes = explode(' ', trim($g['nombre_completo']));
                                $iniciales = count($partes) >= 2 
                                    ? strtoupper(substr($partes[0], 0, 1) . substr($partes[1], 0, 1))
                                    : strtoupper(substr($partes[0], 0, 2));
                            ?>
                                <div class="gestor-card <?php echo $g['es_principal'] ? 'principal' : ''; ?>">
                                    <div class="gestor-avatar"><?php echo $iniciales; ?></div>
                                    <div class="gestor-info-mini">
                                        <div class="nombre"><?php echo htmlspecialchars($g['nombre_completo']); ?></div>
                                        <div class="rol">
                                            <?php echo $g['es_principal'] ? '🌟 Principal' : 'Colaborador'; ?>
                                            <?php if (!empty($g['cargo'])): ?>
                                                · <?php echo htmlspecialchars($g['cargo']); ?>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    
                                    <?php if (!$g['es_principal'] && $puede_gestionar_gestores): ?>
                                        <form method="POST" onsubmit="return confirm('¿Quitar a <?php echo htmlspecialchars(addslashes($g['nombre_completo'])); ?> como colaborador?');" style="margin: 0;">
                                            <input type="hidden" name="action" value="quitar_gestor">
                                            <input type="hidden" name="gestor_id" value="<?php echo $g['id']; ?>">
                                            <button type="submit" class="btn-remove-mini" title="Quitar gestor">
                                                <i class="fas fa-times"></i>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="card">
                    <h3><i class="fas fa-cog"></i> Acciones</h3>
                    <div class="acciones-seccion">

                        <?php if ($ticket_cerrado): ?>

                            <div class="empty-info" style="padding: 20px; background: #f0fdf4; border-radius: 10px; border: 2px solid #d5f5e3; margin-bottom: 10px;">
                                <i class="fas fa-lock" style="color: #27ae60;"></i>
                                <p style="color: #1a7a3a; font-weight: 600;">Ticket cerrado</p>
                                <p style="font-size: 12px; margin-top: 4px; color: #7f8c8d;">
                                    Para editar o comentar debes reabrirlo
                                </p>
                            </div>

                            <form method="POST" onsubmit="return confirm('¿Reabrir esta PQRS? Volverá al estado Abierto.');">
                                <input type="hidden" name="action" value="reabrir">
                                <button type="submit" class="btn btn-reabrir">
                                    <i class="fas fa-lock-open"></i> Reabrir PQRS
                                </button>
                            </form>

                        <?php else: ?>

                            <div class="accion-grupo">
                                <label>Cambiar estado</label>
                                <form method="POST" style="display: flex; gap: 6px;">
                                    <input type="hidden" name="action" value="cambiar_estado">
                                    <select name="nuevo_estado" style="flex: 1;">
                                        <?php foreach ($estados as $key => $info): ?>
                                            <option value="<?php echo $key; ?>" <?php echo $pqrs['estado'] === $key ? 'disabled' : ''; ?>>
                                                <?php echo $info['texto']; ?><?php echo $pqrs['estado'] === $key ? ' (actual)' : ''; ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="submit" class="btn btn-primary" style="width: auto; padding: 8px 12px;">
                                        <i class="fas fa-check"></i>
                                    </button>
                                </form>
                            </div>

                            <div class="accion-grupo">
                                <label>Cambiar prioridad</label>
                                <form method="POST" style="display: flex; gap: 6px;">
                                    <input type="hidden" name="action" value="cambiar_prioridad">
                                    <select name="prioridad" style="flex: 1;">
                                        <?php foreach ($prioridades as $key => $info): ?>
                                            <option value="<?php echo $key; ?>" <?php echo $pqrs['prioridad'] === $key ? 'disabled' : ''; ?>>
                                                <?php echo $info['texto']; ?><?php echo $pqrs['prioridad'] === $key ? ' (actual)' : ''; ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="submit" class="btn btn-warning" style="width: auto; padding: 8px 12px;">
                                        <i class="fas fa-check"></i>
                                    </button>
                                </form>
                            </div>

                            <div class="accion-grupo">
                                <label>Gestor principal</label>
                                <form method="POST" style="display: flex; gap: 6px;">
                                    <input type="hidden" name="action" value="asignar_principal">
                                    <select name="gestor_id" style="flex: 1;">
                                        <option value="">— Seleccionar —</option>
                                        <?php foreach ($gestores_disponibles as $gd): ?>
                                            <option value="<?php echo $gd['id']; ?>" <?php echo $pqrs['gestor_principal_id'] == $gd['id'] ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($gd['nombre_completo']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="submit" class="btn btn-primary" style="width: auto; padding: 8px 12px;">
                                        <i class="fas fa-user-check"></i>
                                    </button>
                                </form>
                            </div>

                            <?php 
                            $ids_asignados = array_column($gestores_asignados, 'id');
                            $gestores_para_agregar = array_filter($gestores_disponibles, function($g) use ($ids_asignados) {
                                return !in_array($g['id'], $ids_asignados);
                            });
                            ?>
                            <?php if (!empty($gestores_para_agregar)): ?>
                                <div class="accion-grupo">
                                    <label>Añadir colaborador</label>
                                    <form method="POST" style="display: flex; gap: 6px;">
                                        <input type="hidden" name="action" value="agregar_gestor">
                                        <select name="gestor_id" style="flex: 1;">
                                            <option value="">— Seleccionar —</option>
                                            <?php foreach ($gestores_para_agregar as $gd): ?>
                                                <option value="<?php echo $gd['id']; ?>">
                                                    <?php echo htmlspecialchars($gd['nombre_completo']); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="submit" class="btn btn-primary" style="width: auto; padding: 8px 12px;">
                                            <i class="fas fa-user-check"></i>
                                        </button>
                                    </form>
                                </div>
                            <?php endif; ?>

                            <!-- BLOQUE DE FECHA LÍMITE CON CALENDARIO MÚLTIPLE -->
                            <div class="accion-grupo">
                                <label><i class="fas fa-clock"></i> Fecha límite</label>
                                
                                <?php if ($pqrs['fecha_limite']): ?>
                                    <div style="padding: 8px 10px; background: white; border-radius: 6px; margin-bottom: 8px; font-size: 12px; color: #445960;">
                                        📅 Actual: <strong><?php echo date('d/m/Y', strtotime($pqrs['fecha_limite'])); ?></strong>
                                        <?php if (!empty($pqrs['dias_plazo'])): ?>
                                            <span style="color: #173742; margin-left: 6px;">
                                                (<?php echo $pqrs['dias_plazo']; ?> día<?php echo $pqrs['dias_plazo'] > 1 ? 's' : ''; ?>)
                                            </span>
                                        <?php endif; ?>
                                        <?php if ($info_limite): ?>
                                            <span style="color: <?php echo $info_limite['estado'] === 'verde' ? '#27ae60' : ($info_limite['estado'] === 'amarillo' ? '#f39c12' : '#e74c3c'); ?>; margin-left: 6px;">
                                                (<?php echo $info_limite['texto']; ?>)
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                                
                                <form method="POST" id="formFecha">
                                    <input type="hidden" name="action" value="guardar_fecha_limite">
                                    
                                    <div style="display: flex; flex-direction: column; gap: 8px;">
                                        
                                        <label style="display: flex; align-items: center; gap: 6px; font-size: 12px; cursor: pointer; padding: 6px 8px; background: white; border-radius: 6px; border: 2px solid #e0e0e0;">
                                            <input type="radio" name="tipo_fecha" value="sin_fecha" <?php echo empty($pqrs['fecha_limite']) ? 'checked' : ''; ?> onchange="toggleCalendario()">
                                            <span>Sin fecha límite</span>
                                        </label>
                                        
                                        <label style="display: flex; align-items: center; gap: 6px; font-size: 12px; cursor: pointer; padding: 6px 8px; background: white; border-radius: 6px; border: 2px solid #e0e0e0;">
                                            <input type="radio" name="tipo_fecha" value="con_fecha" <?php echo !empty($pqrs['fecha_limite']) ? 'checked' : ''; ?> onchange="toggleCalendario()">
                                            <span>Seleccionar días en el calendario</span>
                                        </label>
                                        
                                        <div id="contenedorCalendario" style="display: <?php echo !empty($pqrs['fecha_limite']) ? 'block' : 'none'; ?>;">
                                            <div id="calendarioInline" style="margin: 10px 0; display: flex; justify-content: center;"></div>
                                            
                                            <div style="background: linear-gradient(135deg, #173742, #1a4a55); color: white; padding: 12px 18px; border-radius: 10px; text-align: center; margin: 10px 0;">
                                                <div style="font-size: 11px; color: #8aa8b8; text-transform: uppercase; letter-spacing: 1px;">Días seleccionados</div>
                                                <div id="contadorDias" style="font-size: 32px; font-weight: 800; color: #ffc107; line-height: 1;">0</div>
                                                <div id="infoVencimiento" style="font-size: 11px; color: #8aa8b8; margin-top: 4px;">Vence: —</div>
                                            </div>
                                            
                                            <div id="listaDiasSeleccionados" style="display: none; padding: 8px; background: #f8f9fa; border-radius: 8px; margin-bottom: 10px;">
                                                <div style="font-size: 11px; color: #7f8c8d; font-weight: 600; margin-bottom: 6px;">Días escogidos:</div>
                                                <div id="diasChips" style="display: flex; flex-wrap: wrap; gap: 4px;"></div>
                                            </div>
                                        </div>

                                        <input type="hidden" name="fechas_seleccionadas" id="inputFechas" value="[]">
                                        
                                        <!-- 🆕 BOTÓN DE GUARDAR SIEMPRE VISIBLE -->
                                        <button type="submit" class="btn btn-primary" style="padding: 8px 12px; font-size: 12px; width: 100%; margin-top: 5px;">
                                            <i class="fas fa-check"></i> Guardar Fecha Límite
                                        </button>
                                        
                                    </div>
                                </form>
                            </div>

                            <?php if ($pqrs['estado'] === 'analisis_servicio_cliente' && $pqrs['fecha_limite']): ?>
                                <div class="accion-grupo" style="background: #fef9e7; border-color: #f39c12;">
                                    <label><i class="fas fa-undo"></i> Devolver a proceso</label>
                                    <form method="POST" id="formDevolver">
                                        <input type="hidden" name="action" value="devolver_a_proceso">
                                        
                                        <div style="display: flex; flex-direction: column; gap: 8px;">
                                            <label style="display: flex; align-items: center; gap: 6px; font-size: 12px; cursor: pointer; padding: 6px 8px; background: white; border-radius: 6px; border: 2px solid #e0e0e0;">
                                                <input type="radio" name="tipo_fecha" value="sin_fecha" checked onchange="toggleFechaDevolver()">
                                                <span>Sin nueva fecha</span>
                                            </label>
                                            
                                            <label style="display: flex; align-items: center; gap: 6px; font-size: 12px; cursor: pointer; padding: 6px 8px; background: white; border-radius: 6px; border: 2px solid #e0e0e0;">
                                                <input type="radio" name="tipo_fecha" value="con_fecha" onchange="toggleFechaDevolver()">
                                                <span>Con nueva fecha:</span>
                                            </label>
                                            
                                            <div id="contenedorCalendarioDevolver" style="display: none;">
                                                <div id="calendarioInlineDevolver" style="margin: 10px 0; display: flex; justify-content: center;"></div>
                                                
                                                <div style="background: linear-gradient(135deg, #d68910, #f39c12); color: white; padding: 10px 15px; border-radius: 10px; text-align: center; margin: 10px 0;">
                                                    <div style="font-size: 10px; text-transform: uppercase; letter-spacing: 1px;">Días seleccionados</div>
                                                    <div id="contadorDiasDevolver" style="font-size: 26px; font-weight: 800; line-height: 1;">0</div>
                                                </div>
                                                
                                                <input type="hidden" name="fechas_seleccionadas" id="inputFechasDevolver" value="[]">
                                            </div>
                                            
                                            <button type="submit" class="btn btn-warning" style="padding: 8px 12px; font-size: 12px;">
                                                <i class="fas fa-undo"></i> Devolver a En Proceso
                                            </button>
                                        </div>
                                    </form>
                                </div>
                            <?php endif; ?>

                            <!-- 🆕 FORMULARIO DE CERRAR PQRS (CON MODAL) -->
                            <div style="margin-top: 10px; border-top: 1px dashed #ccc; padding-top: 10px; display: flex; justify-content: center;">
                                <button type="button" class="btn btn-success" style="width: 100%; display: flex; justify-content: center; align-items: center; gap: 8px;" onclick="abrirModalCerrar()">
                                    <i class="fas fa-check-circle"></i> Cerrar PQRS definitivamente
                                </button>
                            </div>

                            <!-- MODAL DE CONFIRMACIÓN PARA CERRAR PQRS -->
                            <div class="modal-overlay" id="modalCerrar" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 1000; justify-content: center; align-items: center; backdrop-filter: blur(3px);">
                                <div class="modal-box" style="background: white; border-radius: 12px; padding: 30px; max-width: 400px; width: 90%; text-align: center; box-shadow: 0 10px 30px rgba(0,0,0,0.2); animation: slideDown 0.3s ease;">
                                    <div class="modal-icon" style="font-size: 50px; color: #e67e22; margin-bottom: 15px;"><i class="fas fa-exclamation-triangle"></i></div>
                                    <h3 style="font-size: 20px; color: #12232b; margin-bottom: 10px;">¿Cerrar esta PQRS?</h3>
                                    <p style="font-size: 14px; color: #7f8c8d; margin-bottom: 25px; line-height: 1.5;">Al cerrar el ticket, ya no podrás editarlo ni comentar en él a menos que lo reabras.</p>
                                    
                                    <form method="POST" action="">
                                        <input type="hidden" name="action" value="cerrar">
                                        <div class="modal-actions" style="display: flex; gap: 10px; justify-content: center;">
                                            <button type="button" class="btn-modal btn-cancelar" onclick="cerrarModalCerrar()" style="background: #e2e6ea; color: #2c3e50; padding: 12px 24px; border-radius: 8px; border: none; cursor: pointer; font-family: 'Poppins', sans-serif; font-weight: 600; font-size: 14px;">Cancelar</button>
                                            <button type="submit" class="btn-modal btn-confirmar" style="background: #27ae60; color: white; padding: 12px 24px; border-radius: 8px; border: none; cursor: pointer; font-family: 'Poppins', sans-serif; font-weight: 600; font-size: 14px;">Sí, cerrar</button>
                                        </div>
                                    </form>
                                </div>
                            </div>

                        <?php endif; ?>

                    </div>
                </div>

                <div class="card">
                    <h3><i class="fas fa-info-circle"></i> Información</h3>
                    <div class="datos-grid" style="grid-template-columns: 1fr;">
                        <div class="dato-item">
                            <div class="dato-label">Fecha asignación</div>
                            <div class="dato-valor">
                                <?php echo $pqrs['fecha_asignacion'] 
                                    ? date('d/m/Y H:i', strtotime($pqrs['fecha_asignacion'])) 
                                    : '—'; ?>
                            </div>
                        </div>
                        <div class="dato-item">
                            <div class="dato-label">Fecha cierre</div>
                            <div class="dato-valor">
                                <?php echo $pqrs['fecha_cierre'] 
                                    ? date('d/m/Y H:i', strtotime($pqrs['fecha_cierre'])) 
                                    : '—'; ?>
                            </div>
                        </div>
                        <div class="dato-item">
                            <div class="dato-label">Días de plazo</div>
                            <div class="dato-valor">
                                <?php echo !empty($pqrs['dias_plazo']) ? $pqrs['dias_plazo'] . ' día(s)' : '—'; ?>
                            </div>
                        </div>
                        <div class="dato-item">
                            <div class="dato-label">Última actualización</div>
                            <div class="dato-valor">
                                <?php echo date('d/m/Y H:i', strtotime($pqrs['actualizado_el'] ?? $pqrs['creado_el'])); ?>
                            </div>
                        </div>
                    </div>
                </div>

            </div>
        </div>

    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {

            const mensajeExito = document.getElementById('mensajeExito');
            if (mensajeExito) {
                setTimeout(() => {
                    mensajeExito.style.transition = 'opacity 0.5s ease';
                    mensajeExito.style.opacity = '0';
                    setTimeout(() => mensajeExito.remove(), 500);
                }, 4000);
            }

            const btnAdjuntar = document.getElementById('btnAdjuntar');
            const inputArchivo = document.getElementById('inputArchivo');
            const archivoPreview = document.getElementById('archivoPreview');
            const archivoNombre = document.getElementById('archivoNombre');
            const btnQuitarArchivo = document.getElementById('btnQuitarArchivo');
            const textareaMensaje = document.getElementById('textareaMensaje');

            if (btnAdjuntar) {
                btnAdjuntar.addEventListener('click', () => inputArchivo.click());
            }

            if (inputArchivo) {
                inputArchivo.addEventListener('change', function() {
                    if (this.files.length > 0) {
                        mostrarPreviewArchivo(this.files[0].name);
                    }
                });
            }

            if (btnQuitarArchivo) {
                btnQuitarArchivo.addEventListener('click', function() {
                    inputArchivo.value = '';
                    archivoPreview.classList.remove('visible');
                });
            }

            function mostrarPreviewArchivo(nombre) {
                archivoNombre.textContent = nombre;
                archivoPreview.classList.add('visible');
            }

            if (textareaMensaje) {
                textareaMensaje.addEventListener('paste', function(e) {
                    const items = e.clipboardData.items;
                    for (let i = 0; i < items.length; i++) {
                        if (items[i].type.indexOf('image') !== -1) {
                            e.preventDefault();
                            const blob = items[i].getAsFile();
                            
                            const dt = new DataTransfer();
                            dt.items.add(new File([blob], 'captura_' + Date.now() + '.png', { type: blob.type }));
                            
                            inputArchivo.files = dt.files;
                            mostrarPreviewArchivo('captura_' + Date.now() + '.png');
                            return;
                        }
                    }
                });
            }

            if (textareaMensaje) {
                textareaMensaje.addEventListener('dragover', function(e) {
                    e.preventDefault();
                    this.style.borderColor = '#27ae60';
                    this.style.background = '#f0fdf4';
                });
                
                textareaMensaje.addEventListener('dragleave', function(e) {
                    this.style.borderColor = '#e0e0e0';
                    this.style.background = '';
                });
                
                textareaMensaje.addEventListener('drop', function(e) {
                    e.preventDefault();
                    this.style.borderColor = '#e0e0e0';
                    this.style.background = '';
                    
                    if (e.dataTransfer.files.length > 0) {
                        inputArchivo.files = e.dataTransfer.files;
                        mostrarPreviewArchivo(e.dataTransfer.files[0].name);
                    }
                });
            }

            if (textareaMensaje) {
                textareaMensaje.keydown = null;
                textareaMensaje.addEventListener('keydown', function(e) {
                    if (e.key === 'Enter' && !e.shiftKey) {
                        e.preventDefault();
                        const form = document.getElementById('formComentario');
                        if (form) form.submit();
                    }
                });
            }

            // ============================================
            // CALENDARIO MÚLTIPLE PRINCIPAL
            // ============================================
            let fechasSeleccionadas = [];
            let flatpickrInstance = null;

            window.toggleCalendario = function() {
                const radios = document.getElementsByName('tipo_fecha');
                let tipo = 'sin_fecha';
                for (const radio of radios) {
                    if (radio.checked) { tipo = radio.value; break; }
                }
                
                const contenedor = document.getElementById('contenedorCalendario');
                if (contenedor) {
                    contenedor.style.display = tipo === 'con_fecha' ? 'block' : 'none';
                }
            };

            const contenedorCal = document.getElementById('contenedorCalendario');
            if (contenedorCal) {
                flatpickrInstance = flatpickr("#calendarioInline", {
                    inline: true,
                    mode: "multiple",
                    dateFormat: "Y-m-d",
                    minDate: "today",
                    locale: "es",
                    onChange: function(selectedDates, dateStr, instance) {
                        fechasSeleccionadas = selectedDates.map(d => {
                            const year = d.getFullYear();
                            const month = String(d.getMonth() + 1).padStart(2, '0');
                            const day = String(d.getDate()).padStart(2, '0');
                            return `${year}-${month}-${day}`;
                        });
                        actualizarContador();
                    }
                });
                
                const fechaActual = "<?php echo !empty($pqrs['fecha_limite']) ? date('Y-m-d', strtotime($pqrs['fecha_limite'])) : ''; ?>";
                if (fechaActual) {
                    flatpickrInstance.setDate(fechaActual, false);
                    fechasSeleccionadas = [fechaActual];
                    actualizarContador();
                }
            }

            function actualizarContador() {
                const contador = document.getElementById('contadorDias');
                const infoVenc = document.getElementById('infoVencimiento');
                const lista = document.getElementById('listaDiasSeleccionados');
                const chips = document.getElementById('diasChips');
                const inputFechas = document.getElementById('inputFechas');
                
                if (!contador) return;
                
                const total = fechasSeleccionadas.length;
                contador.textContent = total;
                
                if (total > 0) {
                    const ordenadas = [...fechasSeleccionadas].sort();
                    const ultima = ordenadas[ordenadas.length - 1];
                    const [y, m, d] = ultima.split('-');
                    infoVenc.textContent = 'Vence: ' + d + '/' + m + '/' + y;
                    
                    lista.style.display = 'block';
                    chips.innerHTML = ordenadas.map(f => {
                        const [y, m, d] = f.split('-');
                        return `<span class="dia-chip"><i class="fas fa-calendar-day"></i> ${d}/${m}/${y}</span>`;
                    }).join('');
                    
                    inputFechas.value = JSON.stringify(ordenadas);
                } else {
                    infoVenc.textContent = 'Vence: —';
                    lista.style.display = 'none';
                    chips.innerHTML = '';
                    inputFechas.value = '[]';
                }
            }

            // ============================================
            // CALENDARIO MÚLTIPLE PARA DEVOLVER
            // ============================================
            let fechasDevolver = [];
            let flatpickrDevolver = null;

            window.toggleFechaDevolver = function() {
                const form = document.getElementById('formDevolver');
                if (!form) return;
                const tipo = form.querySelector('input[name="tipo_fecha"]:checked');
                const contenedor = document.getElementById('contenedorCalendarioDevolver');
                if (contenedor && tipo) {
                    contenedor.style.display = tipo.value === 'con_fecha' ? 'block' : 'none';
                }
            };

            const contenedorDev = document.getElementById('contenedorCalendarioDevolver');
            if (contenedorDev) {
                flatpickrDevolver = flatpickr("#calendarioInlineDevolver", {
                    inline: true,
                    mode: "multiple",
                    dateFormat: "Y-m-d",
                    minDate: "today",
                    locale: "es",
                    onChange: function(selectedDates, dateStr, instance) {
                        fechasDevolver = selectedDates.map(d => {
                            const year = d.getFullYear();
                            const month = String(d.getMonth() + 1).padStart(2, '0');
                            const day = String(d.getDate()).padStart(2, '0');
                            return `${year}-${month}-${day}`;
                        });
                        
                        const contadorDev = document.getElementById('contadorDiasDevolver');
                        if (contadorDev) contadorDev.textContent = fechasDevolver.length;
                        
                        const inputFechasDev = document.getElementById('inputFechasDevolver');
                        if (inputFechasDev) {
                            const ordenadas = [...fechasDevolver].sort();
                            inputFechasDev.value = JSON.stringify(ordenadas);
                        }
                    }
                });
            }
            
            // ============================================
            // 🆕 MODAL PARA CERRAR PQRS
            // ============================================
            window.abrirModalCerrar = function() {
                document.getElementById('modalCerrar').style.display = 'flex';
            };

            window.cerrarModalCerrar = function() {
                document.getElementById('modalCerrar').style.display = 'none';
            };

            // Cerrar el modal si se hace clic fuera de la caja
            const modalCerrar = document.getElementById('modalCerrar');
            if (modalCerrar) {
                modalCerrar.addEventListener('click', function(e) {
                    if (e.target === this) {
                        cerrarModalCerrar();
                    }
                });
            }

        });
    </script>

</body>
</html>