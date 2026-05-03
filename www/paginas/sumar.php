<?php
require_once "conexion.php";
session_start();

// Incluir alertas de mantenimiento
require_once "../includes/alertas_mantenimiento.php";

$datosVenta = null;
$mostrarTicketFinal = false; 

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    // Verificación de seguridad CSRF
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $_SESSION['mensaje'] = ['tipo' => 'danger', 'texto' => "Error de seguridad: Token inválido."];
        header("Location: ../index.php");
        exit;
    }

    // --- LÓGICA: CANCELAR COMPRA ---
    if (isset($_POST['cancelar_compra'])) {
        $id_compra = $_POST['id_compra'];
        try {
            $stmtDel = $conn->prepare("DELETE FROM compras WHERE id_compra = ?");
            $stmtDel->execute([$id_compra]);

            $_SESSION['mensaje'] = ['tipo' => 'warning', 'texto' => "La venta ha sido cancelada y eliminada del sistema."];
            header("Location: ../index.php");
            exit;
        } catch (PDOException $e) {
            $_SESSION['mensaje'] = ['tipo' => 'danger', 'texto' => "Error al cancelar: " . $e->getMessage()];
            header("Location: ../index.php");
            exit;
        }
    }

    // --- LÓGICA PASO 1: Registro inicial de la venta ---
    if (isset($_POST['cantidad']) && !isset($_POST['pago_cliente_final'])) {
        $codigo_cliente = $_POST['codigo_cliente'];
        $cantidad = (int)$_POST['cantidad']; 
        $precio_base = 15; 
        $total_bruto = $cantidad * $precio_base;

        try {
            $conn->beginTransaction();

            $query = "INSERT INTO compras (codigo_cliente, cantidad_garrafones, total_compra, descuento_aplicado, total_final, pago_cliente, cambio, fecha_compra) 
                      VALUES (:codigo, :cant, :total, 0, :total, 0, 0, NOW())";
            
            $stmt = $conn->prepare($query);
            $stmt->execute([
                ':codigo' => $codigo_cliente,
                ':cant'   => $cantidad,
                ':total'  => $total_bruto
            ]);

            $id_reciente = $conn->lastInsertId();

            $stmtResumen = $conn->prepare("
                SELECT c.*, cl.nombre_cliente 
                FROM compras c 
                JOIN clientes cl ON c.codigo_cliente = cl.codigo_cliente 
                WHERE c.id_compra = ?
            ");
            $stmtResumen->execute([$id_reciente]);
            $datosVenta = $stmtResumen->fetch(PDO::FETCH_ASSOC);

            $conn->commit();
            $mostrarTicketFinal = false;

        } catch (PDOException $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            $_SESSION['mensaje'] = ['tipo' => 'danger', 'texto' => "Error: " . $e->getMessage()];
            header("Location: ../index.php");
            exit;
        }
    } 
    // --- LÓGICA PASO 2: Procesar el pago ---
    else if (isset($_POST['pago_cliente_final'])) {
        $id_compra = $_POST['id_compra'];
        $pago_recibido = (float)$_POST['pago_cliente_final'];

        try {
            $stmtCheck = $conn->prepare("SELECT total_final FROM compras WHERE id_compra = ?");
            $stmtCheck->execute([$id_compra]);
            $total_a_pagar = $stmtCheck->fetchColumn();

            if ($pago_recibido < $total_a_pagar) {
                $_SESSION['error_pago'] = "El pago es insuficiente. Faltan $" . number_format($total_a_pagar - $pago_recibido, 2);
                
                $stmtResumen = $conn->prepare("
                    SELECT c.*, cl.nombre_cliente 
                    FROM compras c 
                    JOIN clientes cl ON c.codigo_cliente = cl.codigo_cliente 
                    WHERE c.id_compra = ?
                ");
                $stmtResumen->execute([$id_compra]);
                $datosVenta = $stmtResumen->fetch(PDO::FETCH_ASSOC);
                $mostrarTicketFinal = false;
            } else {
                $sqlActualizar = "UPDATE compras SET pago_cliente = ?, cambio = ? - total_final WHERE id_compra = ?";
                $stmtAct = $conn->prepare($sqlActualizar);
                $stmtAct->execute([$pago_recibido, $pago_recibido, $id_compra]);

                $stmtResumen = $conn->prepare("
                    SELECT c.*, cl.nombre_cliente 
                    FROM compras c 
                    JOIN clientes cl ON c.codigo_cliente = cl.codigo_cliente 
                    WHERE c.id_compra = ?
                ");
                $stmtResumen->execute([$id_compra]);
                $datosVenta = $stmtResumen->fetch(PDO::FETCH_ASSOC);

                $mostrarTicketFinal = true;
                unset($_SESSION['error_pago']);
            }
        } catch (PDOException $e) {
            $_SESSION['mensaje'] = ['tipo' => 'danger', 'texto' => "Error al procesar: " . $e->getMessage()];
            header("Location: ../index.php");
            exit;
        }
    }
}
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Resumen de Venta - Puritronic</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    <style>
        body { background-color: #f4f7f6; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
        .ticket { max-width: 450px; margin: 50px auto; background: #ffffff; border-radius: 15px; overflow: hidden; border: none; }
        .ticket-header { background: linear-gradient(135deg, #007bff, #0056b3); color: white; padding: 30px 20px; text-align: center; }
        .ticket-header.bg-error { background: linear-gradient(135deg, #dc3545, #a71d2a); }
        .ticket-body { padding: 30px; position: relative; }
        .item-row { display: flex; justify-content: space-between; margin-bottom: 12px; font-size: 0.95rem; }
        .item-label { color: #6c757d; }
        .item-value { font-weight: 600; color: #343a40; }
        .total-section { border-top: 2px dashed #dee2e6; margin-top: 20px; padding-top: 20px; }
        .pago-detalle { background-color: #f8f9fa; border-radius: 10px; padding: 15px; margin-top: 15px; border: 1px solid #eee; }
    </style>
</head>
<body>
    <?php render_alertas_mantenimiento(); ?>

<div class="container">
    <div class="ticket shadow-lg">
        <div class="ticket-header <?= (isset($_SESSION['error_pago'])) ? 'bg-error' : '' ?>">
            <i class="bi <?= $mostrarTicketFinal ? 'bi-check-circle-fill' : 'bi-cash-coin' ?> display-4"></i>
            <h4 class="mt-2 mb-0"><?= $mostrarTicketFinal ? '¡Venta Exitosa!' : 'Cálculo de Pago' ?></h4>
            <small class="opacity-75">ID Transacción: #<?= str_pad($datosVenta['id_compra'] ?? 0, 5, "0", STR_PAD_LEFT) ?></small>
        </div>

        <div class="ticket-body">
            <?php if ($datosVenta): ?>
                
                <?php if (isset($_SESSION['error_pago'])): ?>
                    <div class="alert alert-danger py-2 small text-center mb-3">
                        <i class="bi bi-exclamation-octagon-fill me-2"></i><?= $_SESSION['error_pago'] ?>
                    </div>
                <?php endif; ?>

                <div class="item-row">
                    <span class="item-label">Cliente:</span>
                    <span class="item-value fw-bold text-uppercase"><?= htmlspecialchars($datosVenta['nombre_cliente']) ?></span>
                </div>
                <div class="item-row border-bottom pb-2">
                    <span class="item-label">Fecha:</span>
                    <span class="item-value small"><?= date("d/m/Y H:i", strtotime($datosVenta['fecha_compra'])) ?></span>
                </div>

                <div class="mt-3">
                    <div class="item-row">
                        <span><?= $datosVenta['cantidad_garrafones'] ?> Garrafones x $15.00</span>
                        <span class="item-value">$<?= number_format($datosVenta['total_compra'], 2) ?></span>
                    </div>

                    <?php if ($datosVenta['descuento_aplicado'] > 0): ?>
                        <div class="item-row text-success">
                            <span><i class="bi bi-tag-fill me-1"></i> Descuento Promoción:</span>
                            <span class="fw-bold">- $<?= number_format($datosVenta['descuento_aplicado'], 2) ?></span>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="total-section text-center">
                    <p class="text-muted mb-0">Total a pagar</p>
                    <h2 class="display-6 fw-bold text-primary mb-0">$<?= number_format($datosVenta['total_final'], 2) ?></h2>
                </div>

                <?php if (!$mostrarTicketFinal): ?>
                    <form action="sumar.php" method="POST" class="mt-4">
                        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                        <input type="hidden" name="id_compra" value="<?= $datosVenta['id_compra'] ?>">
                        
                        <div class="pago-detalle">
                            <label class="small fw-bold text-secondary mb-2 text-center d-block">¿Cuánto entregó el cliente?</label>
                            <div class="input-group">
                                <span class="input-group-text bg-white">$</span>
                                <input type="number" step="0.01" name="pago_cliente_final" class="form-control form-control-lg fw-bold" placeholder="0.00" required autofocus>
                            </div>
                        </div>
                        
                        <button type="submit" class="btn btn-success btn-lg w-100 mt-3 shadow-sm rounded-pill">
                            Siguiente <i class="bi bi-arrow-right-short"></i>
                        </button>

                        <button type="submit" name="cancelar_compra" formnovalidate class="btn btn-link btn-sm w-100 mt-4 text-danger text-decoration-none" onclick="return confirmarCancelacion();">
                            <i class="bi bi-x-circle me-1"></i> Cancelar y volver
                        </button>
                    </form>

                <?php else: ?>
                    <div class="pago-detalle border-success" style="border-width: 2px;">
                        <div class="item-row">
                            <span class="item-label text-dark">Efectivo recibido:</span>
                            <span class="item-value">$<?= number_format($datosVenta['pago_cliente'], 2) ?></span>
                        </div>
                        <div class="item-row mb-0">
                            <span class="item-label fw-bold text-dark">Su cambio:</span>
                            <span class="item-value fw-bold text-danger" style="font-size: 1.3rem;">$<?= number_format($datosVenta['cambio'], 2) ?></span>
                        </div>
                    </div>

                    <div class="mt-4 pt-3 border-top">
                        <a href="../index.php?busqueda=<?= urlencode($datosVenta['codigo_cliente']) ?>" class="btn btn-primary btn-lg w-100 shadow-sm rounded-pill">
                            <i class="bi bi-check-circle me-2"></i>Finalizar
                        </a>
                        <p class="text-muted text-center small mt-3" id="contador">Redirigiendo en 60 segundos...</p>
                    </div>
                <?php endif; ?>

            <?php endif; ?>
        </div>
    </div>
</div>

<script>
    function confirmarCancelacion() {
        return confirm("¿Estás seguro de que deseas cancelar esta compra? Se eliminará el registro actual.");
    }

    <?php if ($mostrarTicketFinal): ?>
        let segundos = 60;
        const texto = document.getElementById('contador');
        const interval = setInterval(() => {
            segundos--;
            if(texto) texto.innerHTML = `Redirigiendo en <b>${segundos}</b> segundos...`;
            if (segundos <= 0) {
                window.location.href = "../index.php?busqueda=<?= urlencode($datosVenta['codigo_cliente']) ?>";
            }
        }, 1000);
    <?php endif; ?>
</script>

</body>
</html>