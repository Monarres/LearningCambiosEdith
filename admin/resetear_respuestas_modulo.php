<?php
session_start();
require_once("../conexion.php");
header('Content-Type: application/json');

if (!isset($_SESSION['id_usuario']) || $_SESSION['rol'] !== 'admin') {
    echo json_encode(['error' => 'No autorizado']); exit;
}

$id_usuario = (int)($_POST['id_usuario'] ?? 0);
$id_modulo  = (int)($_POST['id_modulo']  ?? 0);
$tipo       = $_POST['tipo'] ?? 'video';

if (!$id_usuario || !$id_modulo) {
    echo json_encode(['error' => 'Datos incompletos']); exit;
}

try {
    $pdo->beginTransaction();
    $total_eliminadas = 0;

    if ($tipo === 'modulo') {
        $stmt = $pdo->prepare("DELETE FROM respuestas_modulo WHERE id_usuario = ? AND id_carpeta = ?");
        $stmt->execute([$id_usuario, $id_modulo]);
        $total_eliminadas += $stmt->rowCount();

    } else {
        $stmt = $pdo->prepare("SELECT id_video FROM videos WHERE id_carpeta = ?");
        $stmt->execute([$id_modulo]);
        $videos = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if (!empty($videos)) {
            $placeholders = implode(',', array_fill(0, count($videos), '?'));
            $params = array_merge([$id_usuario], $videos);

            $stmt = $pdo->prepare("SELECT ra.ruta_archivo FROM respuestas_archivo ra
                JOIN cuestionarios q ON ra.id_cuestionario = q.id_cuestionario
                WHERE ra.id_usuario = ? AND q.id_video IN ($placeholders)");
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $ruta) {
                if (file_exists('../' . $ruta)) unlink('../' . $ruta);
                if (file_exists($ruta)) unlink($ruta);
            }

            $stmt = $pdo->prepare("DELETE ra FROM respuestas_archivo ra
                JOIN cuestionarios q ON ra.id_cuestionario = q.id_cuestionario
                WHERE ra.id_usuario = ? AND q.id_video IN ($placeholders)");
            $stmt->execute($params);
            $total_eliminadas += $stmt->rowCount();

            $stmt = $pdo->prepare("DELETE ru FROM respuestas_usuario ru
                JOIN cuestionarios q ON ru.id_cuestionario = q.id_cuestionario
                WHERE ru.id_usuario = ? AND q.id_video IN ($placeholders)");
            $stmt->execute($params);
            $total_eliminadas += $stmt->rowCount();

            $stmt = $pdo->prepare("DELETE FROM videos_vistos WHERE id_usuario = ? AND id_video IN ($placeholders)");
            $stmt->execute($params);
            $total_eliminadas += $stmt->rowCount();
        }
    }

    $pdo->commit();
    echo json_encode(['success' => true, 'total_eliminadas' => $total_eliminadas]);

} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
