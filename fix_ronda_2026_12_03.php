<?php
// One-time fix (2026-12-03): STAMP_f0aeb84dc68ce was a friend's payment for
// Ronda DeVold's tour, entered under the wrong holder, tour and date. This
// moves it onto Ronda (a new holder record with her details; date and travelers from her
// refunded booking STAMP_ffabc538f4657), sets it to Custom Invoice, and marks
// STAMP_ffabc538f4657 as refunded. Wo Shing Chang's customer record is not changed.
//
// Open it while logged into /login.php: it shows a preview first and changes
// nothing until you press the button. DELETE THIS FILE from the server afterwards.

require __DIR__ . '/admin/_auth.php';
require __DIR__ . '/../db_config.php';

const FIX_NEW_REF = 'STAMP_f0aeb84dc68ce';
const FIX_OLD_REF = 'STAMP_ffabc538f4657';

if (empty($_SESSION['fix_csrf']) || !is_string($_SESSION['fix_csrf'])) {
    $_SESSION['fix_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['fix_csrf'];

function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

function fix_load(mysqli $conn, string $ref): ?array
{
    $stmt = $conn->prepare("SELECT r.*, t.nombre, t.apellido, t.email, t.telefono, e.nombre_publico AS experiencia
                              FROM reservas r
                              LEFT JOIN titulares t    ON t.id_titular = r.id_titular
                              LEFT JOIN experiencias e ON e.id_experiencia = r.id_experiencia
                             WHERE r.reference_id = ?");
    $stmt->bind_param('s', $ref);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return count($rows) === 1 ? $rows[0] : null;
}

$errors = [];
$new = fix_load($conn, FIX_NEW_REF);
$old = fix_load($conn, FIX_OLD_REF);
if (!$new) $errors[] = FIX_NEW_REF . ' not found (or found more than once).';
if (!$old) $errors[] = FIX_OLD_REF . ' not found (or found more than once).';

$ci = $conn->query("SELECT id_experiencia FROM experiencias WHERE nombre_publico = 'Custom Invoice'")->fetch_all(MYSQLI_ASSOC);
if (count($ci) !== 1) $errors[] = "Expected exactly one 'Custom Invoice' experience, found " . count($ci) . '.';
$customInvoiceId = $ci ? (int)$ci[0]['id_experiencia'] : 0;

$done = false;
if (!$errors && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        $errors[] = 'Session expired. Reload the page and try again.';
    } else {
        $conn->begin_transaction();
        try {
            // Cada reserva lleva su propio titular: copia los datos de Ronda en un titular nuevo.
            $stmt = $conn->prepare("INSERT INTO titulares (nombre, apellido, area_code, telefono, email)
                                    SELECT nombre, apellido, area_code, telefono, email FROM titulares WHERE id_titular = ?");
            $stmt->bind_param('i', $old['id_titular']);
            $stmt->execute();
            $newTitular = (int)$conn->insert_id;
            $stmt->close();
            if ($newTitular <= 0) {
                throw new RuntimeException('No se pudo crear el titular nuevo.');
            }

            $stmt = $conn->prepare("UPDATE reservas
                                       SET id_titular = ?, id_experiencia = ?, fecha_actividad = ?,
                                           adultos = ?, ninos = ?, infantes = ?,
                                           id_hotel = ?, hotel_manual = ?, airport_pickup = ?, airport_dropoff = ?
                                     WHERE reference_id = ?");
            $ref = FIX_NEW_REF;
            $stmt->bind_param('iisiiiisiis',
                $newTitular, $customInvoiceId, $old['fecha_actividad'],
                $old['adultos'], $old['ninos'], $old['infantes'],
                $old['id_hotel'], $old['hotel_manual'], $old['airport_pickup'], $old['airport_dropoff'],
                $ref);
            $stmt->execute();
            $stmt->close();

            $stmt = $conn->prepare("UPDATE reservas SET estado = 'refund' WHERE reference_id = ? AND estado = 'realizado'");
            $ref = FIX_OLD_REF;
            $stmt->bind_param('s', $ref);
            $stmt->execute();
            $stmt->close();

            $conn->commit();
            $done = true;
            $new = fix_load($conn, FIX_NEW_REF);
            $old = fix_load($conn, FIX_OLD_REF);
        } catch (Throwable $e) {
            $conn->rollback();
            $errors[] = 'Nothing was changed: ' . $e->getMessage();
        }
    }
}

$fields = ['nombre' => 'Nombre', 'apellido' => 'Apellido', 'email' => 'Email', 'telefono' => 'Teléfono',
           'experiencia' => 'Experiencia', 'fecha_actividad' => 'Actividad', 'adultos' => 'Adultos', 'ninos' => 'Niños',
           'infantes' => 'Infantes', 'id_hotel' => 'Hotel ID', 'hotel_manual' => 'Hotel manual',
           'airport_pickup' => 'Pickup', 'airport_dropoff' => 'Dropoff', 'total_venta' => 'Total', 'estado' => 'Estado'];
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Fix reserva Ronda DeVold</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-body-tertiary">
<div class="container py-4">
  <h1 class="h4 mb-3">Reserva Ronda DeVold</h1>

  <?php foreach ($errors as $err): ?><div class="alert alert-danger"><?= h($err) ?></div><?php endforeach; ?>
  <?php if ($done): ?>
    <div class="alert alert-success">Listo. <?= h(FIX_NEW_REF) ?> ahora está a nombre de Ronda DeVold. <b>Borra este archivo del servidor.</b></div>
  <?php elseif (!$errors): ?>
    <div class="alert alert-info">Vista previa: todavía no se ha cambiado nada.</div>
  <?php endif; ?>

  <?php if ($new && $old): ?>
  <table class="table table-bordered bg-white">
    <thead class="table-dark"><tr><th></th><th><?= h(FIX_NEW_REF) ?><?= $done ? '' : ' (ahora)' ?></th><th><?= h(FIX_OLD_REF) ?> (Ronda)</th></tr></thead>
    <tbody>
    <?php foreach ($fields as $k => $label): ?>
      <tr><th><?= h($label) ?></th><td><?= h($new[$k] ?? '') ?></td><td><?= h($old[$k] ?? '') ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>

  <?php if (!$done && !$errors): ?>
    <p><?= h(FIX_NEW_REF) ?> quedará con un titular nuevo con los datos de Ronda, y con la fecha, pasajeros y hotel de la columna derecha, experiencia
       <b>Custom Invoice</b>, y el mismo total y pago. <?= h(FIX_OLD_REF) ?> quedará como <b>refund</b>.</p>
    <form method="post" onsubmit="return confirm('¿Aplicar el cambio?');">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <button class="btn btn-primary">Aplicar cambio</button>
    </form>
  <?php endif; ?>
  <?php endif; ?>
</div>
</body>
</html>
