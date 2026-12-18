<?php
// aplicaciones/otros/sistemas/crear.php - Formulario para crear Ticket
require_once '../../../includes/config.php';
require_once '../../../includes/auth_check.php';
require_once '../../../includes/email_config.php';

if (!isset($_SESSION['usuario_id'])) {
    header('Location: ../../../login.php');
    exit();
}

$usuario_id = $_SESSION['usuario_id'];
$error = '';

// ============================================
// 1. OBTENER DATOS POR DEFECTO DEL USUARIO
// ============================================
$stmt_user = $pdo->prepare("SELECT nombre_completo, email, telefono, sede FROM usuarios WHERE id = ?");
$stmt_user->execute([$usuario_id]);
$datos_usuario = $stmt_user->fetch(PDO::FETCH_ASSOC);

$solicitante_nombre = $datos_usuario['nombre_completo'] ?? 'Usuario';
$correo_defecto     = $datos_usuario['email'] ?? '';
$celular_defecto    = $datos_usuario['telefono'] ?? '';
$sede_defecto       = $datos_usuario['sede'] ?? 'No asignada';

// ============================================
// 2. PROCESAR EL FORMULARIO
// ============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $categoria_id = (int)($_POST['categoria_id'] ?? 0);
    $descripcion  = trim($_POST['descripcion'] ?? '');
    $correo       = trim($_POST['correo_contacto'] ?? '');
    $celular      = trim($_POST['celular'] ?? '');
    $anydesk      = trim($_POST['anydesk'] ?? '');
    $sede         = $sede_defecto;

    if (empty($categoria_id) || empty($descripcion) || empty($correo) || empty($celular)) {
        $error = "❌ Todos los campos obligatorios (*) deben ser llenados.";
    } else {
        try {
            // 🔥 LÓGICA PARA EL SLA
            $stmt_cat_time = $pdo->prepare("SELECT nombre, urgencia, tiempo_ticket FROM ticket_categorias WHERE id = ?");
            $stmt_cat_time->execute([$categoria_id]);
            $datos_categoria = $stmt_cat_time->fetch(PDO::FETCH_ASSOC);
            
            $categoria_nombre = $datos_categoria['nombre'] ?? 'General';
            $urgencia         = $datos_categoria['urgencia'] ?? 'medio';
            $minutos_sla      = (int)($datos_categoria['tiempo_ticket'] ?? 50);

            $fecha_limite = date('Y-m-d H:i:s', strtotime("+$minutos_sla minutes"));

            // Insertar el Ticket
            $sql = "INSERT INTO tickets (usuario_id, categoria_id, urgencia, fecha_limite, descripcion, correo_contacto, celular, anydesk, sede) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                $usuario_id, 
                $categoria_id, 
                $urgencia, 
                $fecha_limite, 
                $descripcion, 
                $correo, 
                $celular, 
                $anydesk,
                $sede
            ]);

            $ticket_id = $pdo->lastInsertId();
            $codigo_ticket = "TK-" . str_pad($ticket_id, 4, "0", STR_PAD_LEFT);
            
            $stmt_update = $pdo->prepare("UPDATE tickets SET codigo = ? WHERE id = ?");
            $stmt_update->execute([$codigo_ticket, $ticket_id]);

            // ============================================
            // 🔄 ASIGNACIÓN ROTATIVA (round-robin) - POR EMAIL
            // ============================================
            // Buscar los IDs reales de los 3 técnicos por email (funciona en cualquier entorno)
            // Orden: sistemas → auxiliar.sistemas → auxsistemas
            $stmt_gestores = $pdo->prepare("
                SELECT id FROM usuarios 
                WHERE email IN ('sistemas@armotor.com', 'auxiliar.sistemas@armotor.com', 'auxsistemas@armotor.com')
                ORDER BY FIELD(email, 'sistemas@armotor.com', 'auxiliar.sistemas@armotor.com', 'auxsistemas@armotor.com')
            ");
            $stmt_gestores->execute();
            $gestores_rotacion = $stmt_gestores->fetchAll(PDO::FETCH_COLUMN);

            // Fallback: si faltan técnicos (ej. en local), el ticket se crea sin asignar
            if (count($gestores_rotacion) < 3) {
                error_log("⚠️ No se encontraron los 3 gestores para la rotación de tickets. Encontrados: " . count($gestores_rotacion));
                $email_asignado = null;
                // El ticket queda sin asignar (gestor_id = NULL)
            } else {
                // Obtener el último ID (instantáneo, usa la PK)
                $stmt = $pdo->query("SELECT MAX(id) FROM tickets");
                $ultimo_id = (int)$stmt->fetchColumn();
                
                // Calcular el siguiente en la rotación
                $siguiente = ($ultimo_id - 1) % count($gestores_rotacion);
                $gestor_asignado_id = $gestores_rotacion[$siguiente];
                
                // Actualizar el ticket con el gestor asignado
                $stmt = $pdo->prepare("UPDATE tickets SET gestor_id = ? WHERE id = ?");
                $stmt->execute([$gestor_asignado_id, $ticket_id]);
                
                // Obtener el email del gestor asignado (para el correo)
                $stmt = $pdo->prepare("SELECT email, nombre_completo FROM usuarios WHERE id = ?");
                $stmt->execute([$gestor_asignado_id]);
                $gestor_asignado = $stmt->fetch(PDO::FETCH_ASSOC);
                $email_asignado = $gestor_asignado['email'] ?? null;
            }

            // Procesar archivos adjuntos (Opcionales)
            if (!empty($_FILES['archivos']['name'][0])) {
                $directorio_destino = "../../../uploads/tickets/" . $ticket_id . "/";
                if (!is_dir($directorio_destino)) mkdir($directorio_destino, 0777, true);

                $total_archivos = count($_FILES['archivos']['name']);
                $max_size = 5 * 1024 * 1024; // 5 MB

                for ($i = 0; $i < $total_archivos; $i++) {
                    if ($_FILES['archivos']['error'][$i] === UPLOAD_ERR_OK && $_FILES['archivos']['size'][$i] <= $max_size) {
                        $ext = pathinfo($_FILES['archivos']['name'][$i], PATHINFO_EXTENSION);
                        $nombre_nuevo = uniqid('file_') . '.' . $ext;
                        $ruta_completa = $directorio_destino . $nombre_nuevo;

                        if (move_uploaded_file($_FILES['archivos']['tmp_name'][$i], $ruta_completa)) {
                            $tipo = (strpos($_FILES['archivos']['type'][$i], 'image') !== false) ? 'imagen' : 'video';
                            $ruta_bd = "uploads/tickets/" . $ticket_id . "/" . $nombre_nuevo;
                            $stmt_adj = $pdo->prepare("INSERT INTO ticket_adjuntos (ticket_id, ruta_archivo, tipo_archivo) VALUES (?, ?, ?)");
                            $stmt_adj->execute([$ticket_id, $ruta_bd, $tipo]);
                        }
                    }
                }
            }

            // ============================================
            // 📧 ENVIAR NOTIFICACIÓN SOLO AL ASIGNADO
            // ============================================
            if (!empty($email_asignado)) {
                try {
                    enviarNotificacionNuevoTicket(
                        [
                            'id'              => $ticket_id,
                            'codigo'          => $codigo_ticket,
                            'categoria'       => $categoria_nombre,
                            'urgencia'        => $urgencia,
                            'descripcion'     => $descripcion,
                            'correo_contacto' => $correo,
                            'celular'         => $celular,
                            'anydesk'         => $anydesk,
                            'fecha_limite'    => $fecha_limite
                        ],
                        $sede,
                        $solicitante_nombre,
                        $email_asignado
                    );
                } catch (Exception $e) {
                    error_log("⚠️ Error al enviar notificación de ticket: " . $e->getMessage());
                }
            }

            $_SESSION['mensaje'] = "✅ ¡Ticket <strong>$codigo_ticket</strong> creado exitosamente! El equipo de Sistemas lo revisará a la brevedad.";
            header('Location: index.php');
            exit();

        } catch (Exception $e) {
            $error = "❌ Error al crear el ticket: " . $e->getMessage();
        }
    }
}

$stmt_cat = $pdo->query("SELECT id, nombre FROM ticket_categorias WHERE activo = 1 ORDER BY nombre ASC");
$categorias = $stmt_cat->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Crear Ticket | Soporte Técnico</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Poppins', sans-serif; background: #d3d3d3; color: #2c3e50; padding-bottom: 40px; }
        .container { max-width: 800px; margin: 0 auto; padding: 20px; }
        .header { background: #12232b; margin-bottom: 30px; border-bottom: 3px solid #173742; }
        .header .container { display: flex; justify-content: space-between; align-items: center; max-width: 1200px; }
        .logo h1 { color: white; font-size: 24px; font-weight: 700; margin: 0; }
        .logo small { color: #8aa8b8; font-size: 14px; font-weight: 300; }
        .btn-volver { background: #445960; color: white; padding: 10px 20px; text-decoration: none; border-radius: 8px; transition: all 0.3s ease; font-size: 14px; display: inline-flex; align-items: center; gap: 8px; }
        .btn-volver:hover { background: #ffc107; color: #12232b; transform: translateY(-2px); }
        
        .mensaje-error { background: #f8d7da; color: #721c24; padding: 15px; border-radius: 8px; margin-bottom: 20px; border: 1px solid #f5c6cb; font-size: 14px; }
        
        .card { background: white; border-radius: 12px; padding: 30px; box-shadow: 0 4px 15px rgba(0,0,0,0.1); }
        .card h2 { margin-bottom: 25px; border-left: 4px solid #173742; padding-left: 15px; font-size: 20px; color: #12232b; }
        
        .form-group { margin-bottom: 20px; }
        .form-group label { display: block; font-size: 13px; font-weight: 600; color: #445960; margin-bottom: 8px; }
        .form-control { width: 100%; padding: 12px; border: 1px solid #ccc; border-radius: 6px; font-family: 'Poppins', sans-serif; font-size: 14px; transition: 0.3s; }
        .form-control:focus { border-color: #173742; outline: none; box-shadow: 0 0 0 3px rgba(23,55,66,0.1); }
        textarea.form-control { resize: vertical; min-height: 120px; }
        
        .form-control[readonly] {
            background-color: #e9ecef;
            cursor: not-allowed;
            color: #6c757d;
            font-weight: 600;
        }
        
        .row { display: flex; gap: 20px; }
        .col-6 { flex: 1; }
        
        .file-drop-area {
            border: 2px dashed #b0b8bc;
            background: #f8f9fa;
            padding: 20px;
            border-radius: 8px;
            text-align: center;
            transition: 0.3s;
            cursor: pointer;
            position: relative;
        }
        .file-drop-area:hover { border-color: #173742; background: #eef2f5; }
        .file-drop-area i { font-size: 30px; color: #173742; margin-bottom: 10px; }
        .file-drop-area p { font-size: 13px; color: #7f8c8d; margin: 0; }
        .file-drop-area input[type="file"] { position: absolute; width: 100%; height: 100%; top: 0; left: 0; opacity: 0; cursor: pointer; }

        .archivos-seleccionados { margin-top: 15px; display: flex; flex-direction: column; gap: 8px; }
        .archivo-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: white;
            border: 1px solid #ddd;
            padding: 10px 15px;
            border-radius: 6px;
            font-size: 13px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.05);
        }
        .archivo-info { display: flex; align-items: center; gap: 10px; overflow: hidden; }
        .archivo-info span { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 300px; }
        .btn-eliminar {
            background: #e74c3c;
            color: white;
            border: none;
            width: 24px;
            height: 24px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: 0.2s;
            flex-shrink: 0;
        }
        .btn-eliminar:hover { background: #c0392b; transform: scale(1.1); }
        
        .btn-submit { background: #173742; color: white; border: none; padding: 15px 30px; border-radius: 8px; cursor: pointer; font-family: 'Poppins', sans-serif; font-weight: 600; font-size: 15px; width: 100%; transition: 0.3s; display: flex; align-items: center; justify-content: center; gap: 10px; margin-top: 10px; }
        .btn-submit:hover { background: #445960; transform: translateY(-2px); }
        
        @media (max-width: 600px) { .header .container { flex-direction: column; gap: 15px; text-align: center; } .row { flex-direction: column; gap: 0; } }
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
        <?php if ($error): ?><div class="mensaje-error"><i class="fas fa-exclamation-circle"></i> <?php echo $error; ?></div><?php endif; ?>

        <div class="card">
            <h2><i class="fas fa-plus-circle"></i> Crear Nuevo Ticket</h2>
            <form method="POST" action="" enctype="multipart/form-data" id="formTicket">
                
                <div class="row">
                    <div class="form-group col-6">
                        <label for="sede">Sede del Solicitante</label>
                        <input type="text" name="sede" id="sede" class="form-control" 
                               value="<?php echo htmlspecialchars($sede_defecto); ?>" readonly>
                    </div>
                    <div class="form-group col-6">
                        <label for="categoria">Categoría del problema *</label>
                        <select name="categoria_id" id="categoria" class="form-control" required>
                            <option value="">Seleccione una categoría...</option>
                            <?php foreach ($categorias as $cat): ?>
                                <option value="<?php echo $cat['id']; ?>" <?php echo (isset($_POST['categoria_id']) && $_POST['categoria_id'] == $cat['id']) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($cat['nombre']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="form-group">
                    <label for="descripcion">Descripción del problema *</label>
                    <textarea name="descripcion" id="descripcion" class="form-control" placeholder="Describa detalladamente qué está sucediendo..." required><?php echo htmlspecialchars($_POST['descripcion'] ?? ''); ?></textarea>
                </div>

                <div class="row">
                    <div class="form-group col-6">
                        <label for="correo">Correo de contacto *</label>
                        <input type="email" name="correo_contacto" id="correo" class="form-control" 
                               value="<?php echo htmlspecialchars($_POST['correo_contacto'] ?? $correo_defecto); ?>" 
                               placeholder="correo@empresa.com" required>
                    </div>
                    <div class="form-group col-6">
                        <label for="celular">Celular *</label>
                        <input type="text" name="celular" id="celular" class="form-control" 
                               value="<?php echo htmlspecialchars($_POST['celular'] ?? $celular_defecto); ?>" 
                               placeholder="3001234567" required>
                    </div>
                </div>

                <div class="form-group">
                    <label for="anydesk">Código AnyDesk (Opcional)</label>
                    <input type="text" name="anydesk" id="anydesk" class="form-control" 
                           value="<?php echo htmlspecialchars($_POST['anydesk'] ?? ''); ?>" 
                           placeholder="Ej: 123 456 789">
                </div>

                <div class="form-group">
                    <label>Evidencias (Imágenes o Videos) - Opcional</label>
                    
                    <div class="file-drop-area">
                        <i class="fas fa-cloud-upload-alt"></i>
                        <p>Haz clic aquí para seleccionar archivos (o arrástralos)</p>
                        <input type="file" name="archivos[]" id="archivos" multiple accept="image/*,video/mp4">
                    </div>
                    
                    <div class="archivos-seleccionados" id="lista-archivos"></div>
                </div>

                <button type="submit" class="btn-submit"><i class="fas fa-paper-plane"></i> Enviar Ticket</button>
            </form>
        </div>
    </div>

    <script>
        const inputArchivos = document.getElementById('archivos');
        const listaArchivos = document.getElementById('lista-archivos');
        let dt = new DataTransfer(); 

        inputArchivos.addEventListener('change', function(e) {
            const nuevosArchivos = Array.from(e.target.files);
            const maxSize = 5 * 1024 * 1024;

            nuevosArchivos.forEach(file => {
                const existe = Array.from(dt.files).some(f => f.name === file.name && f.size === file.size);
                
                if (!existe) {
                    if (file.size <= maxSize) {
                        dt.items.add(file);
                    } else {
                        alert(`El archivo "${file.name}" supera los 5MB y no será añadido.`);
                    }
                }
            });

            inputArchivos.files = dt.files;
            renderizarLista();
        });

        function renderizarLista() {
            listaArchivos.innerHTML = '';
            const archivos = Array.from(dt.files);

            archivos.forEach((file, index) => {
                const sizeMB = (file.size / (1024 * 1024)).toFixed(2);
                const item = document.createElement('div');
                item.className = 'archivo-item';
                
                let icono = 'fa-file';
                if (file.type.startsWith('image/')) icono = 'fa-file-image';
                if (file.type.startsWith('video/')) icono = 'fa-file-video';

                item.innerHTML = `
                    <div class="archivo-info">
                        <i class="fas ${icono}" style="color: #173742;"></i>
                        <span title="${file.name}">${file.name} <strong style="color: #7f8c8d; font-weight: 400; font-size: 11px;">(${sizeMB} MB)</strong></span>
                    </div>
                    <button type="button" class="btn-eliminar" onclick="eliminarArchivo(${index})" title="Quitar archivo">
                        <i class="fas fa-times"></i>
                    </button>
                `;
                listaArchivos.appendChild(item);
            });
        }

        function eliminarArchivo(index) {
            const nuevoDt = new DataTransfer();
            const archivos = Array.from(dt.files);
            
            archivos.forEach((file, i) => {
                if (i !== index) {
                    nuevoDt.items.add(file);
                }
            });

            dt = nuevoDt;
            inputArchivos.files = dt.files;
            renderizarLista();
        }
    </script>
</body>
</html>