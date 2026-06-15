<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Recuperar contraseña</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
  <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
  <style>
    * { margin:0; padding:0; box-sizing:border-box; }
    body {
      min-height: 100vh;
      background: linear-gradient(135deg, #f5c6d9, #e8b4d4);
      font-family: 'Poppins', sans-serif;
      display: flex; align-items: center; justify-content: center;
    }
    .card {
      background: white; border-radius: 24px; padding: 40px 36px;
      box-shadow: 0 8px 40px rgba(155,124,184,0.2); width: 100%; max-width: 420px;
    }
    .card-header-custom {
      text-align: center; margin-bottom: 30px;
    }
    .card-header-custom .icon {
      background: linear-gradient(135deg, #9b7cb8, #b893cc);
      width: 65px; height: 65px; border-radius: 50%;
      display: flex; align-items: center; justify-content: center;
      margin: 0 auto 16px;
      font-size: 1.6rem; color: white;
    }
    .card-header-custom h4 { color: #7c5a9e; font-weight: 700; margin-bottom: 6px; }
    .card-header-custom p  { color: #999; font-size: 0.88rem; }
    .form-control {
      border: 2px solid #f0e4f3; border-radius: 12px;
      padding: 12px 16px; font-size: 0.95rem;
      transition: border-color 0.2s;
    }
    .form-control:focus { border-color: #9b7cb8; box-shadow: none; outline: none; }
    .btn-primary-custom {
      background: linear-gradient(135deg, #f5a3c7, #9b7cb8);
      color: white; border: none; border-radius: 12px;
      padding: 13px; font-weight: 600; font-size: 1rem;
      width: 100%; cursor: pointer; transition: all 0.3s;
    }
    .btn-primary-custom:hover { transform: translateY(-2px); box-shadow: 0 5px 20px rgba(155,124,184,0.4); }
    .link-volver { color: #9b7cb8; font-size: 0.88rem; text-decoration: none; font-weight: 500; }
    .link-volver:hover { color: #7c5a9e; }
  </style>
</head>
<body>
<div class="card">
  <div class="card-header-custom">
    <div class="icon"><i class="fa-solid fa-envelope"></i></div>
    <h4>Recuperar contraseña</h4>
    <p>Ingresa tu correo y te enviaremos un enlace para restablecer tu contraseña.</p>
  </div>

  <form id="formRecuperar">
    <div class="mb-3">
      <label class="form-label" style="font-weight:600;color:#555;">Correo electrónico</label>
      <input type="email" name="email" id="email" class="form-control"
             placeholder="tucorreo@ejemplo.com" required>
    </div>
    <button type="submit" class="btn-primary-custom">
      <i class="fa-solid fa-paper-plane"></i> Enviar enlace de recuperación
    </button>
  </form>

  <div class="text-center mt-3">
    <a href="index.php" class="link-volver">
      <i class="fa-solid fa-angle-left"></i> Volver al inicio de sesión
    </a>
  </div>
</div>

<script>
document.getElementById('formRecuperar').addEventListener('submit', async function(e) {
  e.preventDefault();
  const email = document.getElementById('email').value.trim();

  Swal.fire({ title: 'Enviando...', allowOutsideClick: false, showConfirmButton: false, didOpen: () => Swal.showLoading() });

  try {
    const res  = await fetch('enviar_reset.php', {
      method: 'POST',
      body: new URLSearchParams({ email })
    });
    const data = await res.json();

    if (data.success) {
      // En localhost el correo no funciona — el backend devuelve _debug_url con el link directo
      if (data._debug_url) {
        Swal.fire({
          title: '⚙️ Modo desarrollo',
          html: `El correo no se pudo enviar en localhost.<br><br>
                 <a href="${data._debug_url}" style="color:#9b7cb8;font-weight:600;word-break:break-all;">
                   👉 Haz clic aquí para restablecer tu contraseña
                 </a>`,
          icon: 'info',
          confirmButtonText: 'OK',
          confirmButtonColor: '#9b7cb8'
        });
      } else {
        Swal.fire({
          title: '¡Correo enviado!',
          text: 'Revisa tu bandeja de entrada (y spam) para continuar.',
          icon: 'success',
          confirmButtonText: 'OK'
        }).then(() => window.location.href = 'index.php');
      }
    } else {
      Swal.fire({ title: 'Error', text: data.message, icon: 'error', confirmButtonText: 'Entendido' });
    }
  } catch (err) {
    Swal.fire({ title: 'Error', text: 'No se pudo conectar. Intenta más tarde.', icon: 'error' });
  }
});
</script>
</body>
</html>
