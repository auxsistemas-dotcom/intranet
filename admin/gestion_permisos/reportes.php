<?php
// admin/gestion_permisos/reportes.php - Generar reporte Excel de solicitudes de permisos
require_once '../../includes/config.php';
require_once '../../includes/auth_check.php';
require_once '../../vendor/autoload.php'; // 🆕 PhpSpreadsheet

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Border;

if (!isset($_SESSION['usuario_id'])) {
    header('Location: ../login.php');
    exit();
}

$usuario_actual = obtenerUsuario();
$usuario_id = $usuario_actual['id'];
$rol_usuario = $usuario_actual['rol'];

if ($rol_usuario != 1 && $rol_usuario != 2) {
    $_SESSION['error'] = "❌ No tienes permiso para acceder a los reportes";
    header('Location: ../../index.php');
    exit();
}

// ============================================
// ✅ VERIFICAR ACCESO: SOLO emails autorizados
// ============================================
$stmt_email = $pdo->prepare("SELECT email FROM usuarios WHERE id = ?");
$stmt_email->execute([$usuario_id]);
$email_usuario = $stmt_email->fetchColumn() ?: '';

$emails_autorizados = [
    'sistemas@armotor.com',
    'auxsistemas@armotor.com',
    'auxiliar.sistemas@armotor.com'
];

if (!in_array($email_usuario, $emails_autorizados)) {
    $_SESSION['error'] = "❌ No tienes permiso para ver los reportes.";
    header('Location: index.php');
    exit();
}

$mensaje = '';
$error = '';

if (isset($_SESSION['mensaje'])) {
    $mensaje = $_SESSION['mensaje'];
    unset($_SESSION['mensaje']);
}
if (isset($_SESSION['error'])) {
    $error = $_SESSION['error'];
    unset($_SESSION['error']);
}

// ============================================
// TIPOS DE PERMISOS Y ESTADOS
// ============================================
$tipos_permisos = [
    'Acudiente de Obligaciones Escolares' => 'Acudiente de Obligaciones Escolares',
    'Cita Medica' => 'Cita Médica',
    'Cita Medica Urgencias' => 'Cita Médica Urgencias',
    'Cita con Especialista' => 'Cita con Especialista',
    'Cumpleaños' => 'Cumpleaños',
    'Compensatorio' => 'Compensatorio',
    'Permiso para Atender Situaciones Judiciales o Administrativas' => 'Permiso para Atender Situaciones Judiciales o Administrativas',
    'Permiso Remunerado' => 'Permiso Remunerado',
    'Permiso Menos a 4 Horas' => 'Permiso Menos a 4 Horas',
    'Permiso Por Calamidad Domestica' => 'Permiso Por Calamidad Domestica',
    'Permiso por Votacion' => 'Permiso por Votación',
    'Jurado de Votacion' => 'Jurado de Votación',
    'Jornada Flexible' => 'Jornada Flexible'
];

$estados = [
    'pendiente' => 'Pendiente',
    'aprobado' => 'Aprobado',
    'rechazado' => 'Rechazado'
];

$estados_colores = [
    'pendiente' => 'FFF39C12', // Naranja
    'aprobado'  => 'FF27AE60', // Verde
    'rechazado' => 'FFE74C3C', // Rojo
];

// ============================================
// PROCESAR GENERACIÓN DE EXCEL (POST)
// ============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fecha_inicio = $_POST['fecha_inicio'] ?? '';
    $fecha_fin = $_POST['fecha_fin'] ?? '';
    $filtro_estado = $_POST['estado'] ?? '';
    
    if (empty($fecha_inicio) || empty($fecha_fin)) {
        $_SESSION['error'] = "❌ Debes seleccionar fecha de inicio y fecha de fin.";
        header('Location: reportes.php');
        exit();
    }
    
    if ($fecha_inicio > $fecha_fin) {
        $_SESSION['error'] = "❌ La fecha de inicio no puede ser mayor que la fecha de fin.";
        header('Location: reportes.php');
        exit();
    }
    
    // Construir la consulta
    $where = ["DATE(sp.solicitado_el) >= ?", "DATE(sp.solicitado_el) <= ?"];
    $params = [$fecha_inicio, $fecha_fin];
    
    if (!empty($filtro_estado) && in_array($filtro_estado, ['pendiente', 'aprobado', 'rechazado'])) {
        $where[] = "sp.estado = ?";
        $params[] = $filtro_estado;
    }
    
    $where_clause = "WHERE " . implode(" AND ", $where);
    
    $sql = "SELECT sp.*, 
                   u.nombre_completo as solicitante_nombre,
                   u.usuario as solicitante_usuario,
                   u.email as solicitante_email,
                   j.nombre_completo as jefe_nombre
            FROM solicitudes_permisos sp
            LEFT JOIN usuarios u ON sp.usuario_id = u.id
            LEFT JOIN usuarios j ON sp.jefe_inmediato = j.id
            $where_clause
            ORDER BY sp.solicitado_el DESC";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $solicitudes = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    if (empty($solicitudes)) {
        $_SESSION['error'] = "❌ No hay solicitudes en el rango de fechas seleccionado.";
        header('Location: reportes.php');
        exit();
    }
    
    // ============================================
    // CREAR EL EXCEL CON PHPSPREADSHEET
    // ============================================
    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Reporte de Permisos');
    
    // Título principal
    $sheet->setCellValue('A1', 'REPORTE DE SOLICITUDES DE PERMISOS');
    $sheet->mergeCells('A1:H1');
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
    $sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    $sheet->getStyle('A1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF173742');
    $sheet->getStyle('A1')->getFont()->getColor()->setARGB('FFFFFFFF');
    
    // Subtítulo con rango de fechas
    $sheet->setCellValue('A2', "Del $fecha_inicio al $fecha_fin");
    $sheet->mergeCells('A2:H2');
    $sheet->getStyle('A2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    $sheet->getStyle('A2')->getFont()->setItalic(true);
    
    // Encabezados
    $encabezados = ['ID', 'Usuario', 'Descripción', 'Fecha Inicio', 'Fecha Fin', 'Días', 'Estado', 'Fecha Solicitud'];
    $sheet->fromArray($encabezados, null, 'A4');
    
    // Estilo de encabezados
    $headerStyle = [
        'font' => [
            'bold' => true,
            'color' => ['rgb' => 'FFFFFF'],
            'size' => 11,
        ],
        'fill' => [
            'fillType' => Fill::FILL_SOLID,
            'startColor' => ['rgb' => '173742'],
        ],
        'alignment' => [
            'horizontal' => Alignment::HORIZONTAL_CENTER,
            'vertical' => Alignment::VERTICAL_CENTER,
        ],
        'borders' => [
            'allBorders' => [
                'borderStyle' => Border::BORDER_THIN,
                'color' => ['rgb' => '000000'],
            ],
        ],
    ];
    $sheet->getStyle('A4:H4')->applyFromArray($headerStyle);
    
    // Datos
    $fila = 5;
    foreach ($solicitudes as $s) {
        $inicio = new DateTime($s['fecha_inicio']);
        $fin = new DateTime($s['fecha_fin']);
        $dias = $inicio->diff($fin)->days;
        
        $sheet->setCellValue('A' . $fila, $s['id']);
        $sheet->setCellValue('B' . $fila, $s['solicitante_nombre'] ?? '');
        $sheet->setCellValue('C' . $fila, $s['descripcion'] ?? '');
        $sheet->setCellValue('D' . $fila, date('d/m/Y H:i', strtotime($s['fecha_inicio'])));
        $sheet->setCellValue('E' . $fila, date('d/m/Y H:i', strtotime($s['fecha_fin'])));
        $sheet->setCellValue('F' . $fila, $dias);
        $sheet->setCellValue('G' . $fila, $estados[$s['estado']] ?? $s['estado']);
        $sheet->setCellValue('H' . $fila, date('d/m/Y H:i', strtotime($s['solicitado_el'])));
        
        // Color según estado
        $color_estado = $estados_colores[$s['estado']] ?? 'FF7F8C8D';
        $sheet->getStyle('G' . $fila)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($color_estado);
        $sheet->getStyle('G' . $fila)->getFont()->getColor()->setARGB('FFFFFFFF');
        $sheet->getStyle('G' . $fila)->getFont()->setBold(true);
        
        // Bordes
        $sheet->getStyle('A' . $fila . ':H' . $fila)->applyFromArray([
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => 'CCCCCC'],
                ],
            ],
        ]);
        
        $fila++;
    }
    
    // Fila de totales
    $fila_total = $fila + 1;
    $sheet->setCellValue('A' . $fila_total, 'TOTAL');
    $sheet->mergeCells('A' . $fila_total . ':B' . $fila_total);
    $sheet->getStyle('A' . $fila_total)->getFont()->setBold(true);
    $sheet->getStyle('A' . $fila_total)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
    
    $sheet->setCellValue('C' . $fila_total, count($solicitudes) . ' solicitudes');
    $sheet->getStyle('C' . $fila_total)->getFont()->setBold(true);
    
    // Anchos de columna
    $sheet->getColumnDimension('A')->setWidth(8);
    $sheet->getColumnDimension('B')->setWidth(30);
    $sheet->getColumnDimension('C')->setWidth(45);
    $sheet->getColumnDimension('D')->setWidth(18);
    $sheet->getColumnDimension('E')->setWidth(18);
    $sheet->getColumnDimension('F')->setWidth(10);
    $sheet->getColumnDimension('G')->setWidth(15);
    $sheet->getColumnDimension('H')->setWidth(18);
    
    // Altura de filas
    $sheet->getRowDimension(1)->setRowHeight(28);
    $sheet->getRowDimension(4)->setRowHeight(22);
    
    // Ajustar texto en descripción
    $sheet->getStyle('C5:C' . ($fila - 1))->getAlignment()->setWrapText(true);
    
    // Guardar y descargar
    $nombre_archivo = 'reporte_permisos_' . $fecha_inicio . '_a_' . $fecha_fin . '.xlsx';
    
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $nombre_archivo . '"');
    header('Cache-Control: max-age=0');
    
    $writer = new Xlsx($spreadsheet);
    $writer->save('php://output');
    
    // Liberar memoria
    $spreadsheet->disconnectWorksheets();
    unset($spreadsheet);
    exit();
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reportes de Permisos | INTRANET</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Poppins', sans-serif; background: #d3d3d3; color: #2c3e50; }
        .container { max-width: 800px; margin: 0 auto; padding: 20px; }

        .header {
            background: #12232b;
            margin-bottom: 30px;
            border-bottom: 3px solid #173742;
        }
        .header .container { display: flex; justify-content: space-between; align-items: center; }
        .logo img { width: 130px; }
        .logo small { color: #8aa8b8; font-size: 14px; }
        .btn-volver {
            background: #445960;
            color: white;
            padding: 10px 20px;
            text-decoration: none;
            border-radius: 8px;
            transition: all 0.3s ease;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }
        .btn-volver:hover {
            background: #ffc107;
            color: #12232b;
            transform: translateY(-2px);
        }

        .card {
            background: white;
            border-radius: 12px;
            padding: 30px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        .card h2 {
            margin-bottom: 25px;
            border-left: 4px solid #173742;
            padding-left: 15px;
            font-size: 20px;
        }

        .form-group { margin-bottom: 20px; }
        .form-group label {
            display: block;
            font-weight: 600;
            color: #445960;
            margin-bottom: 8px;
            font-size: 13px;
        }
        .form-group input, .form-group select {
            width: 100%;
            padding: 12px 15px;
            border: 1px solid #d3d3d3;
            border-radius: 8px;
            font-family: 'Poppins', sans-serif;
            font-size: 14px;
            transition: all 0.3s ease;
        }
        .form-group input:focus, .form-group select:focus {
            outline: none;
            border-color: #173742;
            box-shadow: 0 0 0 3px rgba(23,55,66,0.1);
        }

        .btn-generar {
            background: linear-gradient(135deg, #27ae60, #2ecc71);
            color: white;
            border: none;
            padding: 15px 30px;
            border-radius: 8px;
            cursor: pointer;
            font-family: 'Poppins', sans-serif;
            font-weight: 600;
            font-size: 15px;
            transition: all 0.3s ease;
            display: inline-flex;
            align-items: center;
            gap: 10px;
            width: 100%;
            justify-content: center;
        }
        .btn-generar:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 15px rgba(39,174,96,0.3);
        }

        .info-box {
            background: #e8f4f8;
            border-left: 4px solid #3498db;
            padding: 15px;
            border-radius: 8px;
            margin-bottom: 20px;
            font-size: 13px;
            color: #1a5276;
        }
        .info-box i { color: #3498db; margin-right: 8px; }

        .mensaje-exito {
            background: #d4edda;
            color: #155724;
            padding: 12px 18px;
            border-radius: 8px;
            margin-bottom: 20px;
            border: 1px solid #c3e6cb;
        }
        .mensaje-error {
            background: #f8d7da;
            color: #721c24;
            padding: 12px 18px;
            border-radius: 8px;
            margin-bottom: 20px;
            border: 1px solid #f5c6cb;
        }

        @media (max-width: 768px) {
            .header .container { flex-direction: column; gap: 15px; text-align: center; }
        }
    </style>
</head>
<body>
    <header class="header">
        <div class="container">
            <div class="logo">
                <img src="../../uploads/logo/30-años-blanco.webp" alt="logo intranet" style="display: flex; width: 130px;">
                <small style="color: #8aa8b8;">| Generador de reportes</small>
            </div>
            <a href="index.php" class="btn-volver">
                <i class="fas fa-arrow-left"></i> Volver
            </a>
        </div>
    </header>

    <div class="container">
        <?php if ($mensaje): ?>
            <div class="mensaje-exito" id="mensajeExito"><i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($mensaje); ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="mensaje-error" id="mensajeError"><i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <div class="card">
            <h2><i class="fas fa-file-excel"></i> Generar Reporte Excel</h2>

            <div class="info-box">
                <i class="fas fa-info-circle"></i>
                Selecciona el rango de fechas para generar el reporte. Se incluirán todas las solicitudes de permisos realizadas en ese período.
            </div>

            <form method="POST" action="">
                <div class="form-group">
                    <label for="fecha_inicio">
                        <i class="fas fa-calendar-alt"></i> Fecha de Inicio
                    </label>
                    <input type="date" name="fecha_inicio" id="fecha_inicio" required 
                           value="<?php echo $_POST['fecha_inicio'] ?? date('Y-m-01'); ?>">
                </div>

                <div class="form-group">
                    <label for="fecha_fin">
                        <i class="fas fa-calendar-alt"></i> Fecha de Fin
                    </label>
                    <input type="date" name="fecha_fin" id="fecha_fin" required 
                           value="<?php echo $_POST['fecha_fin'] ?? date('Y-m-d'); ?>">
                </div>

                <div class="form-group">
                    <label for="estado">
                        <i class="fas fa-tag"></i> Estado (opcional)
                    </label>
                    <select name="estado" id="estado">
                        <option value="">Todos los estados</option>
                        <option value="pendiente" <?php echo ($_POST['estado'] ?? '') === 'pendiente' ? 'selected' : ''; ?>>⏳ Pendiente</option>
                        <option value="aprobado" <?php echo ($_POST['estado'] ?? '') === 'aprobado' ? 'selected' : ''; ?>>✅ Aprobado</option>
                        <option value="rechazado" <?php echo ($_POST['estado'] ?? '') === 'rechazado' ? 'selected' : ''; ?>>❌ Rechazado</option>
                    </select>
                </div>

                <button type="submit" class="btn-generar">
                    <i class="fas fa-file-excel"></i> Generar Reporte Excel
                </button>
            </form>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const mensajeExito = document.getElementById('mensajeExito');
            if (mensajeExito) {
                setTimeout(function() {
                    mensajeExito.style.transition = 'opacity 0.5s ease';
                    mensajeExito.style.opacity = '0';
                    setTimeout(function() {
                        mensajeExito.style.display = 'none';
                    }, 500);
                }, 2000);
            }

            const mensajeError = document.getElementById('mensajeError');
            if (mensajeError) {
                setTimeout(function() {
                    mensajeError.style.transition = 'opacity 0.5s ease';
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