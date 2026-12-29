<?php
require_once '../includes/db.php';
session_start();

header('Content-Type: application/json');

if (!isset($_SESSION['rol']) || $_SESSION['rol'] !== 'hostes' || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Acceso no autorizado o método incorrecto.']);
    exit;
}

$id_reserva = isset($_POST['id_reserva']) ? intval($_POST['id_reserva']) : 0;
$mesa = trim(preg_replace('/\s+/', ' ', (string)($_POST['mesa'] ?? '')));

if ($id_reserva > 0 && $mesa === '') {
    echo json_encode(['success' => false, 'message' => 'Escribe la mesa a la que se asigna la reserva.']);
} elseif ($id_reserva > 0 && (function_exists('mb_strlen') ? mb_strlen($mesa) : strlen($mesa)) > 50) {
    echo json_encode(['success' => false, 'message' => 'El nombre de la mesa es demasiado largo (máximo 50 caracteres).']);
} elseif ($id_reserva > 0) {
    try {
        $pdo->beginTransaction();
        
        $stmt_check = $pdo->prepare("SELECT estado FROM reservas WHERE id = :id FOR UPDATE");
        $stmt_check->execute([':id' => $id_reserva]);
        $reserva = $stmt_check->fetch();

        if ($reserva && $reserva['estado'] === 'nueva') {
            $sql = "UPDATE reservas 
                    SET estado = 'iniciada', fecha_llegada = NOW(), mesa = :mesa
                    WHERE id = :id";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([':id' => $id_reserva, ':mesa' => $mesa]);
            
            $pdo->commit();
            echo json_encode(['success' => true, 'mesa' => $mesa]);
        } else {
            $pdo->rollBack();
            echo json_encode(['success' => false, 'message' => 'La reserva no se puede iniciar (ya fue iniciada o cancelada).']);
        }
    } catch (Exception $e) {
        $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
} else {
    echo json_encode(['success' => false, 'message' => 'ID de reserva no válido.']);
}
?>