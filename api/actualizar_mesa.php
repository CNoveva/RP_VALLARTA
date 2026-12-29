<?php
// Hostess cambia la mesa de una reserva ya iniciada (se movieron de mesa o se capturó mal).
require_once '../includes/db.php';
session_start();

header('Content-Type: application/json');

if (!isset($_SESSION['rol']) || $_SESSION['rol'] !== 'hostes' || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Acceso no autorizado o método incorrecto.']);
    exit;
}

$id_reserva = intval($_POST['id_reserva'] ?? 0);
$mesa = trim(preg_replace('/\s+/', ' ', (string)($_POST['mesa'] ?? '')));

if ($id_reserva <= 0 || $mesa === '' || (function_exists('mb_strlen') ? mb_strlen($mesa) : strlen($mesa)) > 50) {
    echo json_encode(['success' => false, 'message' => 'Escribe el nombre de la mesa (máximo 50 caracteres).']);
    exit;
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("SELECT estado, mesa FROM reservas WHERE id = :id FOR UPDATE");
    $stmt->execute(['id' => $id_reserva]);
    $reserva = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$reserva) {
        $pdo->rollBack();
        echo json_encode(['success' => false, 'message' => 'Reserva no encontrada.']);
        exit;
    }
    if ($reserva['estado'] !== 'iniciada') {
        $pdo->rollBack();
        echo json_encode(['success' => false, 'message' => 'Solo se puede cambiar la mesa de reservas iniciadas.']);
        exit;
    }

    $pdo->prepare("UPDATE reservas SET mesa = :mesa WHERE id = :id")
        ->execute(['mesa' => $mesa, 'id' => $id_reserva]);
    $pdo->commit();

    echo json_encode(['success' => true, 'mesa' => $mesa, 'anterior' => $reserva['mesa']]);
} catch (Exception $e) {
    $pdo->rollBack();
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
