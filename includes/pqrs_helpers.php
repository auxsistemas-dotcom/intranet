<?php
/**
 * pqrs_helpers.php
 * Funciones auxiliares para el sistema de PQRS
 */

// ============================================
// 1. REGISTRAR EVENTO DEL SISTEMA
// ============================================
function registrarEventoSistema($pdo, $pqrs_id, $usuario_id, $accion, $valor_anterior = null, $valor_nuevo = null, $detalle_extra = null) {
    try {
        $texto = textoEvento($accion, $valor_anterior, $valor_nuevo, $detalle_extra);

        $stmt = $pdo->prepare("
            INSERT INTO pqrs_mensajes 
                (pqrs_id, usuario_id, mensaje, tipo, accion, valor_anterior, valor_nuevo, leido, creado_el)
            VALUES 
                (?, ?, ?, 'sistema', ?, ?, ?, 1, NOW())
        ");
        
        return $stmt->execute([
            $pqrs_id,
            $usuario_id,
            $texto,
            $accion,
            $valor_anterior,
            $valor_nuevo
        ]);
        
    } catch (PDOException $e) {
        error_log("Error al registrar evento PQRS: " . $e->getMessage());
        return false;
    }
}

// ============================================
// 2. GENERAR TEXTO LEGIBLE DEL EVENTO
// ============================================
function textoEvento($accion, $va = null, $vn = null, $extra = null) {
    switch ($accion) {
        case 'creacion':
            return '📝 PQRS creada desde Google Forms';
        
        case 'asignacion':
            return "👤 Asignada a " . ($vn ?? 'un gestor');
        
        case 'reasignacion':
            return "🔄 Gestor cambiado: " . ($va ?? '—') . " → " . ($vn ?? '—');
        
        case 'cambio_estado':
            $estado_va = estadoLegible($va);
            $estado_vn = estadoLegible($vn);
            return "🔄 Estado: {$estado_va} → {$estado_vn}";
        
        case 'agregar_gestor':
            return "➕ Añadido gestor: " . ($vn ?? '—');
        
        case 'quitar_gestor':
            return "➖ Removido gestor: " . ($va ?? '—');
        
        case 'correo_enviado':
            return "📧 Correo enviado al cliente";
        
        case 'correo_error':
            return "❌ Error al enviar correo" . ($extra ? ": {$extra}" : '');
        
        case 'adjunto_subido':
            return "📎 Archivo adjuntado: " . ($vn ?? '—');
        
        case 'adjunto_eliminado':
            return "🗑️ Archivo eliminado: " . ($va ?? '—');
        
        case 'cierre':
            return "✅ PQRS cerrada";
        
        case 'reapertura':
            return "🔓 PQRS reabierta";

        case 'fecha_limite':
            $fecha_legible = $vn ? date('d/m/Y', strtotime($vn)) : '—';
            return "⏰ Fecha límite: {$fecha_legible}";
        
        case 'fecha_limite_cambiada':
            $va_legible = $va ? date('d/m/Y', strtotime($va)) : '—';
            $vn_legible = $vn ? date('d/m/Y', strtotime($vn)) : '—';
            return "⏰ Fecha límite cambiada: {$va_legible} → {$vn_legible}";
        
        case 'fecha_limite_cancelada':
            return "⏰ Fecha límite cancelada";
        
        case 'vencimiento':
            return $extra ?? '⏰ Plazo vencido';
        
        case 'reactivacion':
            $fecha_legible = $vn ? date('d/m/Y', strtotime($vn)) : '—';
            return "🔓 Reactivado hasta el {$fecha_legible}";
        
        case 'prioridad_cambiada':
            return "⚡ Prioridad cambiada: " . ucfirst($va ?? '—') . " → " . ucfirst($vn ?? '—');
        
        default:
            return $extra ?? "Evento: {$accion}";
    }
}

// ============================================
// 3. ICONO PARA CADA TIPO DE EVENTO
// ============================================
function iconoEvento($accion) {
    $iconos = [
        'creacion'          => 'fa-file-alt',
        'asignacion'        => 'fa-user-check',
        'reasignacion'      => 'fa-exchange-alt',
        'cambio_estado'     => 'fa-sync-alt',
        'agregar_gestor'    => 'fa-user-plus',
        'quitar_gestor'     => 'fa-user-minus',
        'correo_enviado'    => 'fa-envelope',
        'correo_error'      => 'fa-exclamation-triangle',
        'adjunto_subido'    => 'fa-paperclip',
        'adjunto_eliminado' => 'fa-trash',
        'cierre'            => 'fa-check-circle',
        'reapertura'        => 'fa-lock-open',
        'fecha_limite'           => 'fa-clock',
        'fecha_limite_cambiada'  => 'fa-clock',
        'fecha_limite_cancelada' => 'fa-clock',
        'vencimiento'            => 'fa-hourglass-end',
        'reactivacion'           => 'fa-lock-open',
        'prioridad_cambiada'=> 'fa-bolt',
    ];
    
    return $iconos[$accion] ?? 'fa-info-circle';
}

// ============================================
// 4. COLOR PARA CADA TIPO DE EVENTO
// ============================================
function colorEvento($accion) {
    $colores = [
        'creacion'          => 'evento-info',
        'asignacion'        => 'evento-success',
        'reasignacion'      => 'evento-info',
        'cambio_estado'     => 'evento-info',
        'agregar_gestor'    => 'evento-success',
        'quitar_gestor'     => 'evento-warning',
        'correo_enviado'    => 'evento-success',
        'correo_error'      => 'evento-danger',
        'adjunto_subido'    => 'evento-info',
        'adjunto_eliminado' => 'evento-warning',
        'cierre'            => 'evento-success',
        'reapertura'        => 'evento-info',
        'fecha_limite'      => 'evento-info',
        'prioridad_cambiada'=> 'evento-warning',
    ];
    
    return $colores[$accion] ?? 'evento-info';
}

// ============================================
// 5. CONVERTIR ESTADO A TEXTO LEGIBLE
// ============================================
function estadoLegible($estado) {
    if (empty($estado)) return '—';
    
    $estados = [
        'abierto'                    => 'Abierto',
        'en_proceso'                 => 'En Proceso',
        'analisis_servicio_cliente'  => 'Análisis Serv. Cliente',
        'cerrado'                    => 'Cerrado',
    ];
    
    return $estados[$estado] ?? ucfirst(str_replace('_', ' ', $estado));
}

// ============================================
// 6. VERIFICAR SI UN USUARIO ES GESTOR DE UNA PQRS
// ============================================
function esGestorDePQRS($pdo, $pqrs_id, $usuario_id) {
    $stmt = $pdo->prepare("
        SELECT 1 FROM pqrs_gestores 
        WHERE pqrs_id = ? AND usuario_id = ?
        LIMIT 1
    ");
    $stmt->execute([$pqrs_id, $usuario_id]);
    if ($stmt->fetch()) return true;
    
    $stmt = $pdo->prepare("
        SELECT 1 FROM pqrs 
        WHERE id = ? AND gestor_principal_id = ?
        LIMIT 1
    ");
    $stmt->execute([$pqrs_id, $usuario_id]);
    return (bool) $stmt->fetch();
}

// ============================================
// 7. OBTENER GESTORES DE UNA PQRS
// ============================================
function obtenerGestoresDePQRS($pdo, $pqrs_id) {
    $stmt = $pdo->prepare("
        SELECT 
            u.id,
            u.nombre_completo,
            u.usuario,
            u.email,
            u.cargo,
            1 AS es_principal,
            p.fecha_asignacion,
            NULL AS asignado_por,
            NULL AS asignado_por_nombre,
            NULL AS asignado_por_usuario
        FROM pqrs p
        INNER JOIN usuarios u ON p.gestor_principal_id = u.id
        WHERE p.id = ?
    ");
    $stmt->execute([$pqrs_id]);
    $principal = $stmt->fetch(PDO::FETCH_ASSOC);
    
    $stmt = $pdo->prepare("
        SELECT 
            u.id,
            u.nombre_completo,
            u.usuario,
            u.email,
            u.cargo,
            0 AS es_principal,
            pg.fecha_asignacion,
            pg.asignado_por,
            u2.nombre_completo AS asignado_por_nombre,
            u2.usuario          AS asignado_por_usuario
        FROM pqrs_gestores pg
        INNER JOIN usuarios u ON pg.usuario_id = u.id
        LEFT JOIN usuarios u2 ON pg.asignado_por = u2.id
        WHERE pg.pqrs_id = ?
          AND u.id != (SELECT gestor_principal_id FROM pqrs WHERE id = ?)
        ORDER BY pg.fecha_asignacion ASC
    ");
    $stmt->execute([$pqrs_id, $pqrs_id]);
    $secundarios = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $resultado = [];
    if ($principal) $resultado[] = $principal;
    foreach ($secundarios as $s) $resultado[] = $s;
    
    return $resultado;
}

// ============================================
// 8. MARCAR MENSAJES COMO LEÍDOS
// ============================================
function marcarMensajesLeidos($pdo, $pqrs_id, $usuario_id) {
    $stmt = $pdo->prepare("
        UPDATE pqrs_mensajes 
        SET leido = 1 
        WHERE pqrs_id = ? 
          AND usuario_id != ?
          AND leido = 0
    ");
    $stmt->execute([$pqrs_id, $usuario_id]);
    return $stmt->rowCount();
}

// ============================================
// 9. PROCESAR ARCHIVO SUBIDO (ACTUALIZADO CON .EML)
// ============================================
/**
 * Procesa la subida de un archivo (imagen, PDF o EML).
 * Guarda en: uploads/pqrs/{AÑO}/{CODIGO_PQRS}/{archivo_unico}
 *
 * @param array  $file        $_FILES['archivo']
 * @param string $codigo_pqrs Código de la PQRS (ej: PQRS-2026-00047)
 * @return array
 */
function procesarArchivoSubido($file, $codigo_pqrs) {
    
    // Verificar errores de subida
    if ($file['error'] !== UPLOAD_ERR_OK) {
        $errores = [
            UPLOAD_ERR_INI_SIZE   => 'El archivo es demasiado grande',
            UPLOAD_ERR_FORM_SIZE  => 'El archivo supera el límite del formulario',
            UPLOAD_ERR_PARTIAL    => 'La subida se interrumpió',
            UPLOAD_ERR_NO_FILE    => 'No se subió ningún archivo',
            UPLOAD_ERR_NO_TMP_DIR => 'No hay carpeta temporal',
            UPLOAD_ERR_CANT_WRITE => 'No se pudo escribir el archivo',
        ];
        return ['error' => $errores[$file['error']] ?? 'Error desconocido al subir'];
    }
    
    // Tamaño máximo: 10 MB
    $tamaño_maximo = 10 * 1024 * 1024;
    if ($file['size'] > $tamaño_maximo) {
        return ['error' => 'El archivo supera los 10 MB'];
    }
    
    // ============================================
    // 📌 VALIDAR EXTENSIÓN PRIMERO
    // ============================================
    $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $extension = preg_replace('/[^a-z0-9]/', '', $extension);
    
    $extensiones_permitidas = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'eml'];
    
    if (!in_array($extension, $extensiones_permitidas)) {
        return ['error' => 'Tipo de archivo no permitido. Solo imágenes, PDF y archivos .eml.'];
    }
    
    // ============================================
    // 📌 VALIDAR MIME SEGÚN EXTENSIÓN
    // ============================================
    
    if ($extension === 'eml') {
        // ✅ VALIDACIÓN ESPECIAL PARA .EML
        // Leer primeros bytes para verificar que sea un email real
        $primeros_bytes = file_get_contents($file['tmp_name'], false, null, 0, 2000);
        
        $es_eml_valido = (
            stripos($primeros_bytes, 'From:') !== false ||
            stripos($primeros_bytes, 'Return-Path:') !== false ||
            stripos($primeros_bytes, 'Received:') !== false ||
            stripos($primeros_bytes, 'Subject:') !== false ||
            stripos($primeros_bytes, 'MIME-Version:') !== false ||
            stripos($primeros_bytes, 'Date:') !== false
        );
        
        if (!$es_eml_valido) {
            return ['error' => 'El archivo .eml no es válido o no corresponde a un correo.'];
        }
        
        $mime_real = 'message/rfc822';
        
    } else {
        // ✅ VALIDACIÓN NORMAL PARA IMÁGENES Y PDF
        $tipos_permitidos = [
            'image/jpeg', 'image/jpg', 'image/png', 'image/gif', 'image/webp',
            'application/pdf'
        ];
        
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime_real = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);
        
        if (!in_array($mime_real, $tipos_permitidos)) {
            return ['error' => 'Tipo de archivo no permitido. Solo imágenes y PDF.'];
        }
    }
    
    // ============================================
    // 📁 CONSTRUIR RUTA: uploads/pqrs/{AÑO}/{CODIGO}/
    // ============================================
    
    $año = date('Y');
    $codigo_limpio = preg_replace('/[^A-Za-z0-9\-_]/', '_', $codigo_pqrs);
    
    $ruta_base = __DIR__ . '/../uploads/pqrs/';
    
    $ruta_año = $ruta_base . $año . '/';
    if (!is_dir($ruta_año)) {
        if (!mkdir($ruta_año, 0755, true)) {
            return ['error' => 'No se pudo crear la carpeta del año'];
        }
    }
    
    $ruta_pqrs = $ruta_año . $codigo_limpio . '/';
    if (!is_dir($ruta_pqrs)) {
        if (!mkdir($ruta_pqrs, 0755, true)) {
            return ['error' => 'No se pudo crear la carpeta de la PQRS'];
        }
    }
    
    // ============================================
    // 📄 GENERAR NOMBRE ÚNICO
    // ============================================
    
    $nombre_unico = uniqid('', true) . '_' . time() . '.' . $extension;
    $ruta_completa = $ruta_pqrs . $nombre_unico;
    
    // ============================================
    // 💾 MOVER ARCHIVO
    // ============================================
    
    if (!move_uploaded_file($file['tmp_name'], $ruta_completa)) {
        return ['error' => 'No se pudo guardar el archivo en el servidor'];
    }
    
    // Retornar ruta relativa para guardar en BD: 2026/PQRS-2026-00047/archivo.pdf
    $ruta_relativa = $año . '/' . $codigo_limpio . '/' . $nombre_unico;
    
    return [
        'archivo'                 => $ruta_relativa,
        'archivo_tipo'            => $mime_real,
        'archivo_nombre_original' => $file['name'],
    ];
}

// ============================================
// 10. VERIFICAR Y APLICAR VENCIMIENTO DE PQRS
// ============================================
function verificarVencimientoPQRS($pdo, $pqrs_id) {
    try {
        $stmt = $pdo->prepare("
            SELECT id, estado, fecha_limite, codigo
            FROM pqrs
            WHERE id = ?
            LIMIT 1
        ");
        $stmt->execute([$pqrs_id]);
        $p = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$p) return false;
        if (empty($p['fecha_limite'])) return false;
        if ($p['estado'] === 'cerrado') return false;
        if ($p['estado'] === 'analisis_servicio_cliente') return false;
        
        $fecha_solo_dia = substr($p['fecha_limite'], 0, 10);
        $fecha_limite_ts = strtotime($fecha_solo_dia . ' 00:00:00') + 86400;
        $ahora = time();
        
        if ($ahora >= $fecha_limite_ts) {
            $pdo->prepare("
                UPDATE pqrs 
                SET estado = 'analisis_servicio_cliente', actualizado_el = NOW() 
                WHERE id = ?
            ")->execute([$pqrs_id]);
            
            $fecha_legible = date('d/m/Y', strtotime($p['fecha_limite']));
            registrarEventoSistema(
                $pdo,
                $pqrs_id,
                0,
                'vencimiento',
                $p['estado'],
                'analisis_servicio_cliente',
                "⏰ Venció el {$fecha_legible}"
            );
            
            return true;
        }
        
        return false;
        
    } catch (Exception $e) {
        error_log("Error al verificar vencimiento PQRS: " . $e->getMessage());
        return false;
    }
}

// ============================================
// 11. APLICAR VENCIMIENTOS EN LOTE
// ============================================
function aplicarVencimientosPendientes($pdo) {
    try {
        $stmt = $pdo->query("
            SELECT id 
            FROM pqrs
            WHERE fecha_limite IS NOT NULL
              AND DATE(fecha_limite) < CURDATE()
              AND estado NOT IN ('cerrado', 'analisis_servicio_cliente')
        ");
        $vencidas = $stmt->fetchAll(PDO::FETCH_COLUMN);
        
        $actualizadas = 0;
        foreach ($vencidas as $id) {
            if (verificarVencimientoPQRS($pdo, $id)) {
                $actualizadas++;
            }
        }
        return $actualizadas;
        
    } catch (Exception $e) {
        error_log("Error al aplicar vencimientos: " . $e->getMessage());
        return 0;
    }
}

// ============================================
// 12. CALCULAR DÍAS RESTANTES PARA UNA PQRS
// ============================================
function infoFechaFimite($fecha_limite, $dias_plazo = null) {
    if (empty($fecha_limite)) return null;
    
    $hoy = new DateTime('today');
    $limite = new DateTime($fecha_limite);
    $diff = $hoy->diff($limite);
    $dias_calendario = (int) $diff->format('%r%a');
    
    // 🆕 Usamos el dias_plazo que seleccionó el admin si existe
    $dias_mostrar = ($dias_plazo !== null && $dias_plazo > 0) 
        ? (int)$dias_plazo 
        : $dias_calendario;
    
    // El color lo sacamos de los días calendario reales (para el semáforo)
    if ($dias_calendario < 0) {
        return [
            'dias'   => $dias_mostrar,
            'estado' => 'vencido',
            'texto'  => 'Vencida hace ' . abs($dias_calendario) . ' día' . (abs($dias_calendario) != 1 ? 's' : ''),
            'clase'  => 'fecha-vencida'
        ];
    } elseif ($dias_calendario == 0) {
        return [
            'dias'   => $dias_mostrar,
            'estado' => 'rojo',
            'texto'  => 'Vence hoy',
            'clase'  => 'fecha-hoy'
        ];
    } elseif ($dias_calendario == 1) {
        return [
            'dias'   => $dias_mostrar,
            'estado' => 'amarillo',
            'texto'  => "Plazo: {$dias_mostrar} día" . ($dias_mostrar != 1 ? 's' : '') . " · Vence mañana",
            'clase'  => 'fecha-proxima'
        ];
    } elseif ($dias_calendario <= 2) {
        return [
            'dias'   => $dias_mostrar,
            'estado' => 'amarillo',
            'texto'  => "Plazo: {$dias_mostrar} día" . ($dias_mostrar != 1 ? 's' : ''),
            'clase'  => 'fecha-proxima'
        ];
    } else {
        return [
            'dias'   => $dias_mostrar,
            'estado' => 'verde',
            'texto'  => "Plazo: {$dias_mostrar} día" . ($dias_mostrar != 1 ? 's' : ''),
            'clase'  => 'fecha-ok'
        ];
    }
}