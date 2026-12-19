{{-- Estilo de las páginas de cuenta (verificar, restablecer): los colores de la marca, como los correos. --}}
<style>
 :root {
  --indigo: #1b1464; --indigo-hover: #2a1fa0; --texto: #15172a; --texto-medio: #3d4051; --texto-suave: #5b5e6b;
  --lila: #eeebff; --lila-tenue: #f5f4ff; --lila-borde: #e4e2f5; --coral: #ff6b4a; --coral-fondo: #ffe3db;
  --coral-texto: #9a3412; --exito: #12a26b; --exito-texto: #0b7a50; --exito-fondo: #e3f6ec;
 }
 * { box-sizing: border-box; }
 body {
  margin: 0; min-height: 100vh; padding: 32px 16px 24px;
  font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
  color: var(--texto-medio);
  background: radial-gradient(1200px 520px at 50% -160px, #e8e4ff 0%, var(--lila-tenue) 55%) var(--lila-tenue);
  display: flex; flex-direction: column; align-items: center;
 }
 .tarjeta {
  width: 100%; max-width: 460px; background: #fff; border-radius: 22px; overflow: hidden;
  box-shadow: 0 24px 60px -24px rgba(27, 20, 100, .35), 0 2px 6px rgba(27, 20, 100, .06);
 }
 .banda { background: var(--indigo); padding: 26px 24px 22px; text-align: center; border-bottom: 4px solid var(--coral); }
 .banda img { height: 46px; width: auto; display: inline-block; }
 .cuerpo { padding: 32px 30px 30px; text-align: center; }
 .icono { display: flex; justify-content: center; margin: 0 0 14px; }
 .icono span { width: 64px; height: 64px; border-radius: 50%; display: flex; align-items: center; justify-content: center; }
 .icono svg { width: 30px; height: 30px; }
 .icono-exito span { background: var(--exito-fondo); color: var(--exito-texto); }
 .icono-error span { background: var(--coral-fondo); color: var(--coral-texto); }
 .icono-correo span { background: var(--lila); color: var(--indigo); }
 .etiqueta {
  display: inline-block; margin-bottom: 12px; padding: 4px 12px; border-radius: 999px;
  font-size: 12px; font-weight: 700; letter-spacing: .02em; background: var(--lila); color: var(--indigo);
 }
 h1 { margin: 0 0 10px; color: var(--texto); font-size: 25px; line-height: 1.25; font-weight: 800; }
 p { margin: 0 0 16px; font-size: 15.5px; line-height: 1.6; }
 p strong { color: var(--texto); }
 .nota {
  margin: 20px 0 4px; padding: 14px 16px; border-radius: 14px; text-align: left;
  background: var(--lila-tenue); border: 1px solid var(--lila-borde); font-size: 14px; line-height: 1.55;
 }
 .boton {
  display: block; width: 100%; margin-top: 22px; padding: 15px 22px; border: 0; border-radius: 14px;
  background: var(--indigo); color: #fff; font: inherit; font-size: 16.5px; font-weight: 700;
  text-align: center; text-decoration: none; cursor: pointer; transition: background .15s ease, transform .15s ease;
 }
 .boton:hover { background: var(--indigo-hover); }
 .boton:active { transform: scale(.98); }
 .boton:focus-visible, input:focus-visible, .secundario:focus-visible { outline: 3px solid #6c5ce7; outline-offset: 2px; }
 .secundario {
  display: inline-block; margin-top: 14px; padding: 6px 10px; color: var(--indigo);
  font-size: 14.5px; font-weight: 700; text-decoration: none; border-radius: 8px;
 }
 .secundario:hover { text-decoration: underline; }
 form { text-align: left; margin-top: 8px; }
 label { display: block; margin: 16px 0 6px; color: var(--texto); font-size: 14.5px; font-weight: 700; }
 input[type=email], input[type=password] {
  width: 100%; padding: 13px 14px; font: inherit; font-size: 16px; color: var(--texto);
  border: 1.5px solid var(--lila-borde); border-radius: 12px; background: #fff;
 }
 input:focus { border-color: var(--indigo); outline: none; }
 .error { margin: 6px 0 0; color: #b91c1c; font-size: 14px; text-align: left; }
 .pie { margin-top: 22px; font-size: 12.5px; color: var(--texto-suave); text-align: center; }
 .pie a { color: var(--texto-suave); }
 @media (max-width: 420px) { .cuerpo { padding: 28px 22px 24px; } h1 { font-size: 22px; } }
 @media (prefers-reduced-motion: reduce) { .boton { transition: none; } }
</style>
