<?php
session_start();
require_once("../conexion.php");

// Verificar que sea admin
if (!isset($_SESSION['id_usuario']) || $_SESSION['rol'] !== 'admin') {
    http_response_code(403);
    echo json_encode(['error' => 'No autorizado']);
    exit;
}

$id_usuario = $_GET['id_usuario'] ?? null;

if (!$id_usuario) {
    http_response_code(400);
    echo json_encode(['error' => 'ID de usuario no proporcionado']);
    exit;
}

try {
    $tipo = $_GET['tipo'] ?? 'todos'; // 'video', 'modulo', o 'todos'

    $sql = "SELECT DISTINCT 
                c.id_carpeta, c.nombre,
                (SELECT COUNT(*) FROM respuestas_usuario ru
                 JOIN cuestionarios q ON ru.id_cuestionario = q.id_cuestionario
                 JOIN videos v ON q.id_video = v.id_video
                 WHERE ru.id_usuario = ? AND v.id_carpeta = c.id_carpeta) as total_incisos,
                (SELECT COUNT(*) FROM respuestas_archivo ra
                 JOIN cuestionarios q ON ra.id_cuestionario = q.id_cuestionario
                 JOIN videos v ON q.id_video = v.id_video
                 WHERE ra.id_usuario = ? AND v.id_carpeta = c.id_carpeta) as total_archivos,
                (SELECT COUNT(*) FROM videos_vistos vv
                 JOIN videos v ON vv.id_video = v.id_video
                 WHERE vv.id_usuario = ? AND v.id_carpeta = c.id_carpeta) as total_vistos,
                (SELECT COALESCE(MAX(intento),0) FROM respuestas_usuario ru2
                 JOIN cuestionarios q2 ON ru2.id_cuestionario = q2.id_cuestionario
                 JOIN videos v2 ON q2.id_video = v2.id_video
                 WHERE ru2.id_usuario = ? AND v2.id_carpeta = c.id_carpeta) as intentos_video,
                (SELECT COUNT(*) FROM respuestas_modulo rm
                 WHERE rm.id_usuario = ? AND rm.id_carpeta = c.id_carpeta) as total_modulo,
                (SELECT COALESCE(MAX(intento),0) FROM respuestas_modulo rm2
                 WHERE rm2.id_usuario = ? AND rm2.id_carpeta = c.id_carpeta) as intentos_modulo
            FROM carpetas c
            WHERE c.id_padre IS NOT NULL
            HAVING " . ($tipo === 'video'
                ? "(total_incisos > 0 OR total_archivos > 0 OR total_vistos > 0)"
                : ($tipo === 'modulo'
                    ? "total_modulo > 0"
                    : "(total_incisos > 0 OR total_archivos > 0 OR total_modulo > 0 OR total_vistos > 0)")) . "
            ORDER BY c.nombre ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$id_usuario, $id_usuario, $id_usuario, $id_usuario, $id_usuario, $id_usuario]);
    $modulos = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($modulos as &$m) {
        $m['total_respuestas'] = $m['total_incisos'] + $m['total_archivos'] + $m['total_modulo'];
    }
    
    header('Content-Type: application/json');
    echo json_encode([
        'success' => true,
        'modulos' => $modulos
    ]);
    
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Error en la base de datos: ' . $e->getMessage()]);
}
?>