<?php
session_start();
require_once("../conexion.php");

if (!isset($_SESSION['id_usuario']) || $_SESSION['rol'] !== 'usuario') {
    header('Location: ../login.php');
    exit;
}

$id_usuario = $_SESSION['id_usuario'];
$id_carpeta = isset($_POST['id_carpeta']) ? (int)$_POST['id_carpeta'] : 0;

if (!$id_carpeta) {
    $_SESSION['error_modulo'] = 'Datos incompletos.';
    header("Location: carpetas.php");
    exit;
}

// ── Verificar intentos en el momento exacto del POST (doble validación server-side) ──
$MAX_INTENTOS = 3;

$stmtChk = $pdo->prepare("SELECT COUNT(DISTINCT intento), COALESCE(MAX(intento), 0) FROM respuestas_modulo WHERE id_usuario = ? AND id_carpeta = ?");
$stmtChk->execute([$id_usuario, $id_carpeta]);
$rowChk             = $stmtChk->fetch(PDO::FETCH_NUM);
$intentos_usados    = (int)$rowChk[0]; // intentos reales
$numero_intento     = (int)$rowChk[1] + 1; // número del siguiente intento

if ($intentos_usados >= $MAX_INTENTOS) {
    header("Location: cuestionario_modulo_usuario.php?id=$id_carpeta");
    exit;
}

// ── Obtener preguntas del módulo ──
$stmtQ = $pdo->prepare("SELECT * FROM cuestionario_modulo WHERE id_carpeta = ? ORDER BY orden ASC");
$stmtQ->execute([$id_carpeta]);
$preguntas = $stmtQ->fetchAll(PDO::FETCH_ASSOC);

if (empty($preguntas)) {
    $_SESSION['error_modulo'] = 'No se encontraron preguntas para este módulo.';
    header("Location: cuestionario_modulo_usuario.php?id=$id_carpeta");
    exit;
}

// ── Procesar respuestas ──
$correctas     = 0;
$total_incisos = 0;
$tieneArchivo  = false;
$errores       = [];

try {
    $pdo->beginTransaction();

    foreach ($preguntas as $p) {
        $idPregunta = $p['id_cuestionario_modulo'];

        if ($p['tipo_pregunta'] === 'incisos') {
            $total_incisos++;
            $respuesta  = trim($_POST['resp'][$idPregunta] ?? '');
            $esCorrecta = (strtoupper($respuesta) === strtoupper(trim($p['respuesta_correcta']))) ? 1 : 0;
            if ($esCorrecta) $correctas++;

            $stmtIns = $pdo->prepare("
                INSERT INTO respuestas_modulo
                    (id_usuario, id_carpeta, id_cuestionario_modulo, respuesta, correcta, intento)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stmtIns->execute([$id_usuario, $id_carpeta, $idPregunta, $respuesta, $esCorrecta, $numero_intento]);

        } elseif ($p['tipo_pregunta'] === 'archivo') {
            $tieneArchivo = true;

            if (
                isset($_FILES['archivo_modulo']['error'][$idPregunta]) &&
                $_FILES['archivo_modulo']['error'][$idPregunta] === UPLOAD_ERR_OK
            ) {
                $uploadDir = '../uploads/respuestas_modulo/';
                if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

                $ext           = strtolower(pathinfo($_FILES['archivo_modulo']['name'][$idPregunta], PATHINFO_EXTENSION));
                $nombreArchivo = "modulo_{$id_carpeta}_usuario_{$id_usuario}_preg_{$idPregunta}_" . time() . ".$ext";
                $rutaDestino   = $uploadDir . $nombreArchivo;
                $rutaDB        = 'uploads/respuestas_modulo/' . $nombreArchivo;

                if (move_uploaded_file($_FILES['archivo_modulo']['tmp_name'][$idPregunta], $rutaDestino)) {
                    $stmtArch = $pdo->prepare("
                        INSERT INTO respuestas_archivo_modulo
                            (id_usuario, id_carpeta, id_cuestionario_modulo, ruta_archivo)
                        VALUES (?, ?, ?, ?)
                        ON DUPLICATE KEY UPDATE ruta_archivo = VALUES(ruta_archivo), fecha_subida = NOW()
                    ");
                    $stmtArch->execute([$id_usuario, $id_carpeta, $idPregunta, $rutaDB]);
                } else {
                    $errores[] = 'Error al subir el archivo de la pregunta ' . ($p['orden'] + 1) . '.';
                }
            } else {
                $errores[] = 'No se recibió el archivo de la pregunta ' . ($p['orden'] + 1) . '.';
            }
        }
    }

    if (!empty($errores)) {
        $pdo->rollBack();
        $_SESSION['error_modulo'] = implode('<br>', $errores);
        header("Location: cuestionario_modulo_usuario.php?id=$id_carpeta");
        exit;
    }

    $pdo->commit();

    // ── Guardar resultado en sesión ──
    if ($total_incisos > 0) {
        $porcentaje = round(($correctas / $total_incisos) * 100);
        $_SESSION['resultado_modulo'] = [
            'tipo'      => $tieneArchivo ? 'mixto' : 'incisos',
            'correctas' => $correctas,
            'total'     => $total_incisos,
            'porcentaje'=> $porcentaje,
        ];
    } else {
        $_SESSION['resultado_modulo'] = ['tipo' => 'archivo'];
    }

    header("Location: cuestionario_modulo_usuario.php?id=$id_carpeta&enviado=1");
    exit;

} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    // Mostrar error técnico real para diagnóstico
    $_SESSION['error_modulo'] = 'Error técnico: ' . $e->getMessage() . ' (Línea ' . $e->getLine() . ')';
    header("Location: cuestionario_modulo_usuario.php?id=$id_carpeta");
    exit;
}
?>
