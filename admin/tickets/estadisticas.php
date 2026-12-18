<?php
// admin/tickets/estadisticas.php - Panel de Estadísticas de Tickets
require_once '../../includes/config.php';
require_once '../../includes/auth_check.php';

if (!isset($_SESSION['usuario_id'])) {
    header('Location: ../../login.php');
    exit();
}

$rol_usuario = (int)($_SESSION['rol'] ?? 3);
$usuario_id  = (int)($_SESSION['usuario_id']);

// ============================================
// ✅ VERIFICAR ACCESO: SOLO admin (rol 1) o autorizados (por email)
// ============================================
$stmt_email = $pdo->prepare("SELECT email FROM usuarios WHERE id = ?");
$stmt_email->execute([$usuario_id]);
$email_usuario = $stmt_email->fetchColumn() ?: '';

$es_admin = ($rol_usuario === 1);

// 🆕 Lista de emails autorizados para ver estadísticas
$emails_autorizados = [
    'sistemas@armotor.com',
];

$es_autorizado = in_array($email_usuario, $emails_autorizados);
$puede_ver_estadisticas = $es_admin || $es_autorizado;

if (!$puede_ver_estadisticas) {
    $_SESSION['error'] = "❌ No tienes permiso para ver las estadísticas.";
    header('Location: index.php');
    exit();
}

// ============================================
// 1. DATOS PARA EL GRÁFICO DE DONA (Estados)
// ============================================
$stmt_estados = $pdo->query("
    SELECT 
        SUM(CASE WHEN estado = 'abierto' THEN 1 ELSE 0 END) as abiertos,
        SUM(CASE WHEN estado = 'en_proceso' THEN 1 ELSE 0 END) as en_proceso,
        SUM(CASE WHEN estado = 'cerrado' THEN 1 ELSE 0 END) as cerrados
    FROM tickets
");
$estados = $stmt_estados->fetch(PDO::FETCH_ASSOC);
$total_tickets = ($estados['abiertos'] ?? 0) + ($estados['en_proceso'] ?? 0) + ($estados['cerrados'] ?? 0);

// ============================================
// 2. DATOS PARA EL GRÁFICO DE BARRAS (Rendimiento por Gestor)
// ============================================
$stmt_gestores = $pdo->query("
    SELECT 
        u.nombre_completo,
        COUNT(t.id) as total_asignados,
        SUM(CASE WHEN t.estado = 'cerrado' THEN 1 ELSE 0 END) as cerrados,
        SUM(CASE WHEN t.estado != 'cerrado' THEN 1 ELSE 0 END) as activos
    FROM usuarios u
    INNER JOIN ticket_gestores tg ON tg.usuario_id = u.id
    LEFT JOIN tickets t ON t.gestor_id = u.id
    WHERE tg.activo = 1
    GROUP BY u.id, u.nombre_completo
    ORDER BY total_asignados DESC
");
$gestores_stats = $stmt_gestores->fetchAll(PDO::FETCH_ASSOC);

// Preparamos los arrays para Chart.js
$nombres_gestores = [];
$tickets_cerrados_gestor = [];
$tickets_activos_gestor = [];

foreach ($gestores_stats as $g) {
    $nombres_gestores[] = $g['nombre_completo'];
    $tickets_cerrados_gestor[] = (int)$g['cerrados'];
    $tickets_activos_gestor[] = (int)$g['activos'];
}

// ============================================
// 3. DATOS EXTRA (Tiempos y Tendencias)
// ============================================
// Ticket más antiguo sin cerrar
$stmt_antiguo = $pdo->query("SELECT codigo, creado_el FROM tickets WHERE estado != 'cerrado' ORDER BY creado_el ASC LIMIT 1");
$ticket_antiguo = $stmt_antiguo->fetch(PDO::FETCH_ASSOC);

// Tickets creados este mes
$stmt_mes = $pdo->query("SELECT COUNT(*) as total FROM tickets WHERE YEAR(creado_el) = YEAR(CURDATE()) AND MONTH(creado_el) = MONTH(CURDATE())");
$tickets_mes = $stmt_mes->fetch(PDO::FETCH_ASSOC)['total'];

// Tickets sin asignar
$stmt_sin_asignar = $pdo->query("SELECT COUNT(*) as total FROM tickets WHERE gestor_id IS NULL AND estado != 'cerrado'");
$sin_asignar = $stmt_sin_asignar->fetch(PDO::FETCH_ASSOC)['total'];
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Estadísticas de Tickets | INTRANET</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <!-- Chart.js -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Poppins', sans-serif; background: #d3d3d3; color: #2c3e50; padding-bottom: 40px; }
        .container { max-width: 1300px; margin: 0 auto; padding: 20px; }

        /* HEADER */
        .header { background: #12232b; margin-bottom: 30px; border-bottom: 3px solid #173742; }
        .header .container { display: flex; justify-content: space-between; align-items: center; }
        .logo h1 { color: white; font-size: 24px; font-weight: 700; margin: 0; }
        .logo small { color: #8aa8b8; font-size: 14px; font-weight: 300; }
        
        .header-actions { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
        .btn-volver { background: #445960; color: white; padding: 10px 20px; text-decoration: none; border-radius: 8px; transition: all 0.3s ease; font-size: 14px; display: inline-flex; align-items: center; gap: 8px; border: none; cursor: pointer; }
        .btn-volver:hover { background: #ffc107; color: #12232b; transform: translateY(-2px); }

        /* KPI CARDS EXTRA */
        .kpi-extra-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 20px; margin-bottom: 30px; }
        .kpi-extra { background: white; border-radius: 12px; padding: 20px; box-shadow: 0 2px 10px rgba(0,0,0,0.08); display: flex; align-items: center; gap: 15px; border-left: 5px solid #173742; }
        .kpi-extra .icon-box { width: 50px; height: 50px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 22px; flex-shrink: 0; }
        .kpi-extra .info h4 { font-size: 12px; color: #7f8c8d; text-transform: uppercase; font-weight: 600; margin-bottom: 3px; }
        .kpi-extra .info p { font-size: 20px; font-weight: 700; color: #12232b; }
        
        .kpi-extra.azul { border-left-color: #3498db; } .kpi-extra.azul .icon-box { background: #d6eaf8; color: #2980b9; }
        .kpi-extra.naranja { border-left-color: #f39c12; } .kpi-extra.naranja .icon-box { background: #fff3cd; color: #f39c12; }
        .kpi-extra.rojo { border-left-color: #e74c3c; } .kpi-extra.rojo .icon-box { background: #fadbd8; color: #e74c3c; }

        /* CHARTS GRID */
        .charts-grid { display: grid; grid-template-columns: 1fr 2fr; gap: 25px; margin-bottom: 30px; }
        @media (max-width: 900px) { .charts-grid { grid-template-columns: 1fr; } }

        .card { background: white; border-radius: 12px; padding: 25px; box-shadow: 0 2px 10px rgba(0,0,0,0.08); }
        .card h2 { font-size: 16px; color: #12232b; margin-bottom: 20px; border-left: 4px solid #173742; padding-left: 12px; }
        
        .chart-container { position: relative; height: 300px; width: 100%; display: flex; justify-content: center; }

        /* TABLA RENDIMIENTO */
        .table-responsive { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 12px 15px; text-align: left; border-bottom: 1px solid #f0f0f0; font-size: 13px; }
        th { background: #f8f9fa; color: #445960; font-weight: 600; text-transform: uppercase; font-size: 11px; }
        tr:hover { background: #f8f9fa; }
        
        .badge-total { background: #e8f0fe; color: #173742; padding: 4px 10px; border-radius: 12px; font-weight: 600; }
        .badge-cerrado { background: #d5f5e3; color: #1a7a3a; padding: 4px 10px; border-radius: 12px; font-weight: 600; }
        .badge-activo { background: #fef9e7; color: #7f6000; padding: 4px 10px; border-radius: 12px; font-weight: 600; }

        @media (max-width: 768px) {
            .header .container { flex-direction: column; gap: 15px; text-align: center; }
            .header-actions { justify-content: center; width: 100%; }
        }
    </style>
</head>
<body>
    <header class="header">
        <div class="container">
            <div class="logo">
                <img src="../../uploads/logo/30-años-blanco.webp" alt="logo intranet" style="display: flex; width: 130px;">
                <small style="color: #8aa8b8;">| Estadísticas</small>
            </div>
            <div class="header-actions">
                <a href="index.php" class="btn-volver">
                    <i class="fas fa-arrow-left"></i> Volver a Tickets
                </a>
            </div>
        </div>
    </header>

    <div class="container">
        
        <!-- TARJETAS EXTRA (KPIs de información rápida) -->
        <div class="kpi-extra-grid">
            <div class="kpi-extra azul">
                <div class="icon-box"><i class="fas fa-calendar-check"></i></div>
                <div class="info">
                    <h4>Tickets este mes</h4>
                    <p><?php echo $tickets_mes; ?></p>
                </div>
            </div>
            <div class="kpi-extra naranja">
                <div class="icon-box"><i class="fas fa-user-clock"></i></div>
                <div class="info">
                    <h4>Sin asignar (Activos)</h4>
                    <p><?php echo $sin_asignar; ?></p>
                </div>
            </div>
            <div class="kpi-extra rojo">
                <div class="icon-box"><i class="fas fa-hourglass-half"></i></div>
                <div class="info">
                    <h4>Más antiguo sin cerrar</h4>
                    <p style="font-size: 14px; font-weight: 600; color: #2c3e50;">
                        <?php echo $ticket_antiguo ? htmlspecialchars($ticket_antiguo['codigo']) : 'Ninguno'; ?>
                    </p>
                </div>
            </div>
        </div>

        <!-- GRÁFICOS -->
        <div class="charts-grid">
            
            <!-- Gráfico de Dona: Estados -->
            <div class="card">
                <h2><i class="fas fa-chart-pie" style="color: #3498db;"></i> Distribución de Estados</h2>
                <div class="chart-container">
                    <canvas id="graficoEstados"></canvas>
                </div>
                <p style="text-align: center; margin-top: 15px; font-size: 13px; color: #7f8c8d;">
                    Total Histórico: <strong><?php echo $total_tickets; ?> tickets</strong>
                </p>
            </div>

            <!-- Gráfico de Barras: Rendimiento por Gestor -->
            <div class="card">
                <h2><i class="fas fa-chart-bar" style="color: #27ae60;"></i> Rendimiento por Gestor</h2>
                <div class="chart-container">
                    <canvas id="graficoGestores"></canvas>
                </div>
            </div>

        </div>

        <!-- TABLA DETALLADA DE GESTORES -->
        <div class="card">
            <h2><i class="fas fa-table" style="color: #173742;"></i> Detalle de Carga Laboral</h2>
            <div class="table-responsive">
                <table>
                    <thead>
                        <tr>
                            <th>Gestor</th>
                            <th style="text-align: center;">Total Asignados</th>
                            <th style="text-align: center;">Cerrados (Resueltos)</th>
                            <th style="text-align: center;">Activos (Pendientes)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($gestores_stats)): ?>
                            <tr><td colspan="4" style="text-align: center; color: #7f8c8d; padding: 20px;">No hay gestores registrados aún.</td></tr>
                        <?php else: ?>
                            <?php foreach ($gestores_stats as $g): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($g['nombre_completo']); ?></strong></td>
                                    <td style="text-align: center;"><span class="badge-total"><?php echo $g['total_asignados']; ?></span></td>
                                    <td style="text-align: center;"><span class="badge-cerrado"><?php echo $g['cerrados']; ?></span></td>
                                    <td style="text-align: center;"><span class="badge-activo"><?php echo $g['activos']; ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    </div>

    <!-- SCRIPTS DE CHART.JS -->
    <script>
        // ============================================
        // 1. GRÁFICO DE DONA (Estados)
        // ============================================
        const ctxEstados = document.getElementById('graficoEstados').getContext('2d');
        new Chart(ctxEstados, {
            type: 'doughnut',
            data: {
                labels: ['Abiertos', 'En Proceso', 'Cerrados'],
                datasets: [{
                    data: [
                        <?php echo $estados['abiertos'] ?? 0; ?>, 
                        <?php echo $estados['en_proceso'] ?? 0; ?>, 
                        <?php echo $estados['cerrados'] ?? 0; ?>
                    ],
                    backgroundColor: [
                        '#f39c12', // Naranja (Abierto)
                        '#3498db', // Azul (En Proceso)
                        '#27ae60'  // Verde (Cerrado)
                    ],
                    borderWidth: 2,
                    borderColor: '#ffffff'
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { position: 'bottom' }
                }
            }
        });

        // ============================================
        // 2. GRÁFICO DE BARRAS (Gestores)
        // ============================================
        const ctxGestores = document.getElementById('graficoGestores').getContext('2d');
        new Chart(ctxGestores, {
            type: 'bar',
            data: {
                labels: <?php echo json_encode($nombres_gestores); ?>,
                datasets: [
                    {
                        label: 'Cerrados (Resueltos)',
                        data: <?php echo json_encode($tickets_cerrados_gestor); ?>,
                        backgroundColor: '#27ae60',
                        borderRadius: 4
                    },
                    {
                        label: 'Activos (Pendientes)',
                        data: <?php echo json_encode($tickets_activos_gestor); ?>,
                        backgroundColor: '#f39c12',
                        borderRadius: 4
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: {
                    x: { stacked: true },
                    y: { stacked: true, beginAtZero: true }
                },
                plugins: {
                    legend: { position: 'bottom' }
                }
            }
        });
    </script>
</body>
</html>