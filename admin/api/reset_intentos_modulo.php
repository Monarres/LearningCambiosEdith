<?php
session_start();
require_once("../../conexion.php");
header('Content-Type: application/json');

if (!isset($_SESSION['id_usuario']) || $_SESSION['rol'] !== 'admin') {
    echo json_encode(['success' => false, 'message' => 'No autorizado']);
    exit;
}

$action     = $_POST['action']     ?? $_GET['action']     ?? '';
$id_usuario = (int)($_POST['id_usuario'] ?? $_GET['id_usuario'] ?? 0);
$id_carpeta = (int)($_POST['id_carpeta'] ?? $_GET['id_carpeta'] ?? 0);

if ($action === 'reset_intentos') {
    if (!$id_usuario) { echo json_encode(['success' => false, 'message' => 'Datos incompletos']); exit; }
    try {
        if ($id_carpeta) {
            // Reset cuestionario de módulo
            $pdo->prepare("DELETE FROM respuestas_modulo WHERE id_usuario = ? AND id_carpeta = ?")->execute([$id_usuario, $id_carpeta]);
        } else if ($id_video = (int)($_POST['id_video'] ?? 0)) {
            // Reset cuestionario de video
            $pdo->prepare("DELETE ru FROM respuestas_usuario ru JOIN cuestionarios q ON ru.id_cuestionario = q.id_cuestionario WHERE ru.id_usuario = ? AND q.id_video = ?")->execute([$id_usuario, $id_video]);
        }
        echo json_encode(['success' => true, 'message' => 'Intentos reseteados correctamente']);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

if ($action === 'listar') {
    // Cuestionarios de MÓDULO con intentos
    $stmtM = $pdo->query("
        SELECT 'modulo' as tipo,
            u.id_usuario, u.nombre, u.email,
            c.id_carpeta, c.nombre AS modulo_nombre,
            NULL as id_video, NULL as video_nombre,
            COUNT(DISTINCT rm.intento) AS intentos,
            SUM(CASE WHEN rm.correcta = 1 THEN 1 ELSE 0 END) AS correctas,
            COUNT(DISTINCT rm.id_cuestionario_modulo) AS total_preguntas
        FROM respuestas_modulo rm
        JOIN usuarios u ON rm.id_usuario = u.id_usuario
        JOIN carpetas c ON rm.id_carpeta = c.id_carpeta
        GROUP BY rm.id_usuario, rm.id_carpeta
        HAVING intentos >= 1
    ");
    $modulos = $stmtM->fetchAll();

    // Cuestionarios de VIDEO con intentos
    $stmtV = $pdo->query("
        SELECT 'video' as tipo,
            u.id_usuario, u.nombre, u.email,
            c.id_carpeta, c.nombre AS modulo_nombre,
            v.id_video, v.titulo AS video_nombre,
            COUNT(DISTINCT ru.intento) AS intentos,
            SUM(CASE WHEN ru.correcta = 1 THEN 1 ELSE 0 END) AS correctas,
            COUNT(DISTINCT ru.id_cuestionario) AS total_preguntas
        FROM respuestas_usuario ru
        JOIN cuestionarios q ON ru.id_cuestionario = q.id_cuestionario
        JOIN videos v ON q.id_video = v.id_video
        JOIN carpetas c ON v.id_carpeta = c.id_carpeta
        JOIN usuarios u ON ru.id_usuario = u.id_usuario
        WHERE ru.intento IS NOT NULL
        GROUP BY ru.id_usuario, v.id_video
        HAVING intentos >= 1
    ");
    $videos = $stmtV->fetchAll();

    echo json_encode(['success' => true, 'data' => array_merge($modulos, $videos)]);
    exit;
}

echo json_encode(['success' => false, 'message' => 'Acción no válida']);
