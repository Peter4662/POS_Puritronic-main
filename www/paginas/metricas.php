<?php
session_start();

// Verificación de sesión
if (!isset($_SESSION['usuario'])) {
    header("Location: ../login_purificadora.php");
    exit;
}

if (isset($_GET['logout'])) {
    session_destroy();
    header("Location: ../login_purificadora.php");
    exit;
}

require_once "conexion.php";
require_once "../includes/alertas_mantenimiento.php";

$meses = [1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril', 5 => 'Mayo', 6 => 'Junio', 7 => 'Julio', 8 => 'Agosto', 9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre'];
$diasSemanaNombres = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];
$topClientes = [];
$comprasPorMes = [];
$ventasSemana = [];
$maxPromedioSemana = 0;
$diaMaxPromedio = null;
$prediccionGarrafones = null;
$crecimientoPromedio = null;
$mesSiguiente = null;
$mantenimientosProximos = [];
$error = null;

try {
    $sqlTop = "SELECT c.codigo_cliente, c.nombre_cliente,
                       COUNT(co.id_compra) AS total_compras,
                       COALESCE(SUM(co.cantidad_garrafones), 0) AS garrafones_totales,
                       COALESCE(SUM(co.total_final), 0) AS ingresos_totales
                FROM clientes c
                LEFT JOIN compras co ON c.codigo_cliente = co.codigo_cliente
                GROUP BY c.codigo_cliente, c.nombre_cliente
                ORDER BY garrafones_totales DESC
                LIMIT 10";

    $stmtTop = $conn->query($sqlTop);
    $topClientes = $stmtTop->fetchAll(PDO::FETCH_ASSOC);

    $sqlMeses = "SELECT YEAR(fecha_compra) AS year, MONTH(fecha_compra) AS month,
                         COUNT(*) AS ventas,
                         SUM(cantidad_garrafones) AS garrafones,
                         SUM(total_final) AS ingresos
                  FROM compras
                  GROUP BY year, month
                  ORDER BY year DESC, month DESC
                  LIMIT 12";

    $stmtMeses = $conn->query($sqlMeses);
    $comprasPorMes = $stmtMeses->fetchAll(PDO::FETCH_ASSOC);

    $sqlSemana = "SELECT DAYOFWEEK(fecha_compra) AS dow,
                         COUNT(*) AS ventas,
                         AVG(cantidad_garrafones) AS promedio_garrafones
                  FROM compras
                  GROUP BY dow
                  ORDER BY dow";

    $stmtSemana = $conn->query($sqlSemana);
    $ventasSemanaRaw = $stmtSemana->fetchAll(PDO::FETCH_ASSOC);
    foreach ($ventasSemanaRaw as $fila) {
        $dia = $diasSemanaNombres[(int)$fila['dow'] - 1];
        $promedio = round((float)$fila['promedio_garrafones'], 1);
        $ventasSemana[$dia] = [
            'ventas' => (int)$fila['ventas'],
            'promedio' => $promedio,
        ];

        if ($promedio > $maxPromedioSemana) {
            $maxPromedioSemana = $promedio;
            $diaMaxPromedio = $dia;
        }
    }

    if (count($comprasPorMes) >= 2) {
        $mesesOrdenados = array_reverse($comprasPorMes);
        $ultimos = array_slice($mesesOrdenados, max(0, count($mesesOrdenados) - 6));
        $diferencias = [];

        for ($i = 1; $i < count($ultimos); $i++) {
            $diferencias[] = $ultimos[$i]['garrafones'] - $ultimos[$i - 1]['garrafones'];
        }

        if (count($diferencias) > 0) {
            $promedioCambio = array_sum($diferencias) / count($diferencias);
            $ultimoMes = end($ultimos);
            $prediccionGarrafones = max(0, (int)round($ultimoMes['garrafones'] + $promedioCambio));
            $crecimientoPromedio = $ultimoMes['garrafones'] > 0 ? round(($promedioCambio / $ultimoMes['garrafones']) * 100, 1) : null;
            $mesProximo = $ultimoMes['month'] + 1;
            $anoProximo = $ultimoMes['year'];
            if ($mesProximo > 12) {
                $mesProximo = 1;
                $anoProximo++;
            }
            $mesSiguiente = $meses[$mesProximo] . ' ' . $anoProximo;
        }
    }

    // Consulta para mantenimientos próximos (próximos 30 días)
    $sqlMantenimientos = "SELECT tipo_mantenimiento, proxima_fecha, ultima_fecha,
                                 DATEDIFF(proxima_fecha, CURDATE()) AS dias_restantes
                          FROM mantenimientos
                          WHERE proxima_fecha BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)
                          ORDER BY proxima_fecha ASC";

    $stmtMantenimientos = $conn->query($sqlMantenimientos);
    $mantenimientosProximos = $stmtMantenimientos->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    $error = "Error al cargar las métricas: " . $e->getMessage();
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8" />
    <title>Métricas - Purificadora</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    <?php require_once "purifIcon.php"; ?>
    <link href="../css/variables.css" rel="stylesheet">
    <link href="../css/assets.css" rel="stylesheet">
    <link href="../css/components.css" rel="stylesheet">
    <style>
        .metric-card { min-height: 180px; }
        .metric-label { font-size: 0.85rem; letter-spacing: 0.06em; text-transform: uppercase; color: #6c757d; }
        .metric-value { font-size: 2.5rem; font-weight: 700; }
        .progress-small { height: 10px; border-radius: 999px; }
        .table-smaller td, .table-smaller th { padding: 0.7rem 0.75rem; }
        .weekday-chart { display: grid; grid-template-columns: repeat(7, 1fr); gap: 0.75rem; align-items: end; }
        .weekday-bar { border-radius: 0.75rem 0.75rem 0 0; background: #dbeafe; position: relative; display: flex; flex-direction: column; justify-content: flex-end; }
        .weekday-bar.highlight { background: linear-gradient(180deg, #0d6efd 0%, #0b5ed7 100%); }
        .weekday-bar span { display: block; text-align: center; padding: 0.35rem 0.25rem; font-size: 0.75rem; color: #0f172a; }
        .weekday-bar.highlight span { color: #fff; }
        .weekday-bar-fill { width: 100%; border-radius: 0.75rem 0.75rem 0 0; background: #7dd3fc; transition: height 0.4s ease; }
        .weekday-bar.highlight .weekday-bar-fill { background: #79a9f2; opacity: 0.96; }
        .weekday-label { font-size: 0.8rem; font-weight: 600; text-align: center; margin-top: 0.5rem; }
    </style>
</head>
<body class="bg-light">
    <?php render_alertas_mantenimiento(); ?>

<nav class="navbar navbar-expand-lg navbar-dark bg-primary shadow-sm mb-4">
    <div class="container">
        <a class="navbar-brand" href="../index.php">
            <img src="https://www.puritronic.com.mx/wp-content/uploads/2023/04/LOGO-350-PX.png" width="200" height="45" alt="Puritronic">
        </a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="navbarNav">
            <ul class="navbar-nav ms-auto">
                <li class="nav-item"><a class="nav-link" href="filtrar_clientes.php">Filtrar Clientes</a></li>
                <li class="nav-item"><a class="nav-link" href="compras.php">Historial</a></li>
                <li class="nav-item"><a class="nav-link active" href="metricas.php">Métricas</a></li>
                <li class="nav-item"><a class="nav-link text-warning" href="?logout=1">Cerrar sesión</a></li>
            </ul>
        </div>
    </div>
</nav>

<main class="container py-4">
    <div class="text-center mb-4">
        <h1 class="fw-bold">Dashboard de Métricas</h1>
    </div>

    <?php if ($error): ?>
        <div class="alert alert-danger shadow-sm"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <div class="row g-4 mb-4">
        <div class="col-12 col-md-6 col-xl-4">
            <div class="card shadow-sm metric-card">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-start mb-3">
                        <div>
                            <div class="metric-label">Predicción</div>
                            <div class="metric-value text-primary"><?= $prediccionGarrafones !== null ? number_format($prediccionGarrafones) : '---' ?></div>
                        </div>
                        <div class="text-end">
                            <span class="badge bg-info">Próx. mes</span>
                        </div>
                    </div>
                    <p class="mb-2 text-muted">Proyección de garrafones esperados para <strong><?= $mesSiguiente ?: 'N/A' ?></strong>.</p>
                    <?php if ($prediccionGarrafones !== null): ?>
                        <div class="mb-2">
                            <small class="text-muted">Cambio promedio mensual</small>
                            <div class="fw-bold <?= $crecimientoPromedio >= 0 ? 'text-success' : 'text-danger' ?>"><?= $crecimientoPromedio >= 0 ? '+' : '' ?><?= $crecimientoPromedio ?? 0 ?>%</div>
                        </div>
                        <div class="progress progress-small mb-1">
                            <div class="progress-bar bg-success" role="progressbar" style="width: <?= max(5, min(100, 50 + ($crecimientoPromedio ?? 0) / 2)) ?>%"></div>
                        </div>
                    <?php else: ?>
                        <div class="alert alert-secondary mb-0">Necesitas al menos dos meses de datos para generar una proyección.</div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="col-12 col-xl-4">
            <div class="card shadow-sm metric-card">
                <div class="card-body">
                    <div class="metric-label">Meses disponibles</div>
                    <div class="metric-value text-warning"><?= count($comprasPorMes) ?></div>
                    <p class="text-muted mb-0">Últimos 12 meses con datos registrados en el sistema.</p>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-4 mb-4">
        <div class="col-12">
            <div class="card shadow-sm">
                <div class="card-header bg-white">
                    <h2 class="h5 mb-0">Mantenimientos Próximos</h2>
                    <p class="text-muted mb-0">Alertas de mantenimientos programados en los próximos 30 días.</p>
                </div>
                <div class="card-body">
                    <?php if (empty($mantenimientosProximos)): ?>
                        <div class="alert alert-success mb-0">No hay mantenimientos programados en los próximos 30 días.</div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover align-middle mb-0">
                                <thead class="table-light small text-uppercase">
                                    <tr>
                                        <th>Mantenimiento</th>
                                        <th class="text-center">Próxima Fecha</th>
                                        <th class="text-center">Días Restantes</th>
                                        <th class="text-center">Estado</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($mantenimientosProximos as $mantenimiento): ?>
                                        <tr>
                                            <td>
                                                <div class="fw-bold"><?= htmlspecialchars($mantenimiento['tipo_mantenimiento']) ?></div>
                                            </td>
                                            <td class="text-center">
                                                <span class="badge bg-primary"><?= date('d/m/Y', strtotime($mantenimiento['proxima_fecha'])) ?></span>
                                            </td>
                                            <td class="text-center">
                                                <span class="fw-bold <?= $mantenimiento['dias_restantes'] <= 3 ? 'text-danger' : ($mantenimiento['dias_restantes'] <= 7 ? 'text-warning' : 'text-success') ?>">
                                                    <?= $mantenimiento['dias_restantes'] ?> días
                                                </span>
                                            </td>
                                            <td class="text-center">
                                                <?php if ($mantenimiento['dias_restantes'] <= 3): ?>
                                                    <span class="badge bg-danger">Urgente</span>
                                                <?php elseif ($mantenimiento['dias_restantes'] <= 7): ?>
                                                    <span class="badge bg-warning">Próximo</span>
                                                <?php else: ?>
                                                    <span class="badge bg-success">Programado</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <div class="card shadow-sm mb-4">
        <div class="card-header bg-white">
            <h2 class="h5 mb-0">Ventas promedio por día de la semana</h2>
            <p class="text-muted mb-0">La barra resaltada muestra el día con el mayor promedio de garrafones vendidos.</p>
        </div>
        <div class="card-body">
            <?php if (empty($ventasSemana)): ?>
                <div class="alert alert-secondary mb-0">No hay datos suficientes para generar la gráfica semanal.</div>
            <?php else: ?>
                <?php
                    $maxPromedio = max(array_column($ventasSemana, 'promedio'));
                ?>
                <div class="weekday-chart">
                    <?php foreach (['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo'] as $diaSemana):
                        $valor = $ventasSemana[$diaSemana]['promedio'] ?? 0;
                        $altura = $maxPromedio > 0 ? max(8, ($valor / $maxPromedio) * 100) : 8;
                        $highlight = $diaSemana === $diaMaxPromedio;
                    ?>
                        <div class="text-center">
                            <div class="weekday-bar<?= $highlight ? ' highlight' : '' ?>" style="height: 250px;">
                                <div class="weekday-bar-fill" style="height: <?= $altura ?>%;"></div>
                                <span><?= $valor ?> garrafones</span>
                            </div>
                            <div class="weekday-label<?= $highlight ? ' text-primary' : '' ?>"><?= $diaSemana ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="row g-4">
        <div class="col-12 col-xl-7">
            <div class="card shadow-sm">
                <div class="card-header bg-white">
                    <h2 class="h5 mb-0">Top 10 Clientes por garrafones</h2>
                </div>
                <div class="card-body p-0">
                    <?php if (empty($topClientes)): ?>
                        <div class="alert alert-secondary m-4">No hay información de compras para mostrar clientes.</div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover align-middle mb-0">
                                <thead class="table-light small text-uppercase">
                                    <tr>
                                        <th>Cliente</th>
                                        <th class="text-center">Compras</th>
                                        <th class="text-center">Garrafones</th>
                                        <th class="text-end">Ingresos</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($topClientes as $cliente): ?>
                                        <tr>
                                            <td>
                                                <div class="fw-bold"><?= htmlspecialchars($cliente['nombre_cliente']) ?></div>
                                                <div class="text-muted small"><?= htmlspecialchars($cliente['codigo_cliente']) ?></div>
                                            </td>
                                            <td class="text-center"><?= (int)$cliente['total_compras'] ?></td>
                                            <td class="text-center"><?= (int)$cliente['garrafones_totales'] ?></td>
                                            <td class="text-end">$<?= number_format($cliente['ingresos_totales'], 2) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="col-12 col-xl-5">
            <div class="card shadow-sm">
                <div class="card-header bg-white">
                    <h2 class="h5 mb-0">Compras por mes</h2>
                </div>
                <div class="card-body p-0">
                    <?php if (empty($comprasPorMes)): ?>
                        <div class="alert alert-secondary m-4">No hay registros de compras para mostrar métricas mensuales.</div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover align-middle mb-0 table-smaller">
                                <thead class="table-light small text-uppercase">
                                    <tr>
                                        <th>Mes</th>
                                        <th class="text-center">Ventas</th>
                                        <th class="text-center">Garrafones</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($comprasPorMes as $fila): ?>
                                        <tr>
                                            <td><?= htmlspecialchars($meses[$fila['month']]) ?> <?= htmlspecialchars($fila['year']) ?></td>
                                            <td class="text-center"><?= (int)$fila['ventas'] ?></td>
                                            <td class="text-center"><?= (int)$fila['garrafones'] ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</main>

<?php require_once "footer.php"; ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
