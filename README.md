# Panel Cindy

Menú principal de herramientas del equipo (estilo menú de Odoo). PHP + SQLite, sin dependencias.

- Producción: https://panel.bagsstore.com.ar (Ferozo, `public_html/panel`)
- Prueba local: `docker compose up -d --build` y abrir http://localhost:8082 (usa PHP 8.4, igual que el hosting desde el 22/10/2026)
- Deploy: cada `git push` a `main` dispara el webhook de Ferozo. Si no se actualiza, Ferozo → Mi Sitio Web → GIT → "Desplegar".
- La base `data/panel.sqlite` no se versiona; `data/.htaccess` bloquea el acceso web.
- La primera visita a un sitio nuevo pide crear el administrador.

## Recuperar la contraseña de un administrador (sin perder datos)
No hay "olvidé mi contraseña" ni mails. Con acceso al Administrador de archivos de Ferozo:
1. Crear `public_html/panel/data/reset-password.txt` con dos líneas: el usuario y la contraseña nueva (mínimo 8 caracteres). Si hay un solo administrador activo, alcanza con una línea con la contraseña.
2. Abrir cualquier página del panel: la próxima petición aplica el cambio y **borra el archivo sola**.
3. Entrar con la contraseña nueva. Si no funcionó, mirar el log de errores de PHP (el motivo queda registrado, sin la contraseña).
`data/` está bloqueado por `data/.htaccess`: el archivo solo se puede crear con acceso al servidor.
