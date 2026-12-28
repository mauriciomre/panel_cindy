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

## Cuenta Cindy (Clerk)
La pantalla de ingreso ofrece "Entrar con cuenta Cindy" (la misma cuenta de rótulos, Compras, Minorista y las demás) además del usuario propio del panel, que sigue igual.
- El navegador manda el token de sesión de Clerk y `clerk.php` lo valida en el servidor (firma RS256 con el JWKS de Clerk, vencimiento, emisor y origen). El JWKS se guarda 6 h en `data/clerk-jwks.json`.
- La primera vez que alguien entra con su cuenta Cindy se crea su usuario del panel con rol **Salón**, activo y sin contraseña. Un administrador le cambia el rol o lo desactiva en Usuarios. Si su usuario ya existe en el panel, la cuenta Cindy queda aparte con el sufijo `-cindy`.
- Roles: Administrador > Usuario > Salón. Cada herramienta del equipo se muestra a "Todos, incluido salón", a "Usuarios y administradores (sin salón)" (lo que antes era "Todo el equipo") o a "Solo administradores". Salón solo ve las marcadas "incluido salón".
- Salir con cuenta Cindy cierra también la sesión de Clerk en ese navegador, para que en una PC compartida no entre el siguiente con la cuenta anterior.
- Configuración en `clerk.php`: `CLERK_PUBLISHABLE_KEY` (pública; hoy la instancia Development) y `CLERK_ORIGENES`. Al pasar Clerk a Production, cambiar la clave a `pk_live_...`. Dejarla vacía apaga el botón.
- El hosting necesita las extensiones `openssl` y `curl` de PHP (o `allow_url_fopen`).
