{{-- Estilo de las páginas de cuenta (verificar, restablecer): los colores de la marca, como los correos. --}}
<style>
 :root {
  --indigo: #1b1464; --indigo-hover: #2a1fa0; --texto: #15172a; --texto-medio: #3d4051; --texto-suave: #5b5e6b;
  --lila: #eeebff; --lila-tenue: #f5f4ff; --lila-borde: #e4e2f5; --calido: #F59E0B; --calido-fondo: #FEF3C7; --coral-fondo: #FEE2E2;
  --coral-texto: #B91C1C; --exito: #12a26b; --exito-texto: #0b7a50; --exito-fondo: #e3f6ec;
 }
 * { box-sizing: border-box; }
 body {
  margin: 0; min-height: 100vh; padding: 32px 16px 24px;
  font-family: 'Nunito', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
  color: var(--texto-medio);
  background: radial-gradient(1200px 520px at 50% -160px, #e8e4ff 0%, var(--lila-tenue) 55%) var(--lila-tenue);
  display: flex; flex-direction: column; align-items: center;
 }
 .tarjeta {
  width: 100%; max-width: 460px; background: #fff; border-radius: 22px; overflow: hidden;
  box-shadow: 0 24px 60px -24px rgba(27, 20, 100, .35), 0 2px 6px rgba(27, 20, 100, .06);
 }
 .banda {
  position: relative; background: var(--indigo); padding: 22px 24px 0; text-align: center; min-height: 64px;
  background-image: radial-gradient(420px 220px at 50% 120%, #2a1f86 0%, rgba(27, 20, 100, 0) 70%);
 }
 .banda .logo { position: absolute; top: 18px; left: 20px; height: 30px; width: auto; }
 .banda .figura { display: block; margin: 26px auto 0; width: 168px; height: auto; }
 .banda:not(:has(.figura)) { padding-bottom: 24px; }
 .cuerpo { padding: 32px 30px 30px; text-align: center; }
 .icono { display: flex; justify-content: center; margin: 0 0 14px; }
 .icono span { width: 64px; height: 64px; border-radius: 50%; display: flex; align-items: center; justify-content: center; }
 .icono svg { width: 30px; height: 30px; }
 .icono-exito span { background: var(--exito-fondo); color: var(--exito-texto); }
 .icono-error span { background: var(--coral-fondo); color: var(--coral-texto); }
 .icono-correo span { background: var(--lila); color: var(--indigo); }
 .etiqueta {
  display: block; margin-bottom: 8px; font-size: 12px; font-weight: 800; letter-spacing: .14em;
  text-transform: uppercase; color: #B45309;
 }
 h1 { margin: 0 0 10px; color: var(--texto); font-size: 27px; line-height: 1.2; font-weight: 900; }
 p { margin: 0 0 16px; font-size: 15.5px; line-height: 1.6; }
 p strong { color: var(--texto); }
 .nota {
  margin: 20px 0 4px; padding: 14px 16px; border-radius: 14px; text-align: left;
  background: var(--lila-tenue); border: 1px solid var(--lila-borde); font-size: 14px; line-height: 1.55;
 }
 .boton {
  display: block; width: 100%; margin-top: 22px; padding: 15px 22px; border: 0; border-radius: 14px;
  background: var(--calido); color: var(--indigo); font: inherit; font-size: 16.5px; font-weight: 900;
  text-align: center; text-decoration: none; cursor: pointer; transition: background .15s ease, transform .15s ease;
 }
 .boton:hover { background: #E08E06; }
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
