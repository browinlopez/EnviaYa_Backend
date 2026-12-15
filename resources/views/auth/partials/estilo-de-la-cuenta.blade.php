{{-- Los mismos colores y medidas que la página de «¡Correo verificado!». --}}
<style>
 body {
 font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
 background-color: #f3f4f6;
 margin: 0;
 padding: 0;
 }
 .container {
 max-width: 480px;
 margin: 80px auto;
 background: #ffffff;
 border-radius: 12px;
 padding: 40px 30px;
 text-align: center;
 box-shadow: 0 10px 25px rgba(0,0,0,0.08);
 }
 .logo { margin-bottom: 20px; }
 .logo img { width: 120px; }
 h1 { color: #2563eb; font-size: 26px; margin-bottom: 10px; }
 p { color: #4b5563; font-size: 16px; line-height: 1.5; margin-bottom: 25px; }
 form { text-align: left; }
 label { display: block; color: #374151; font-size: 16px; font-weight: 600; margin: 18px 0 6px; }
 input[type=email], input[type=password] {
 box-sizing: border-box;
 width: 100%;
 font-size: 18px;
 padding: 12px 14px;
 border: 1px solid #d1d5db;
 border-radius: 8px;
 }
 input:focus { outline: 3px solid #93c5fd; border-color: #2563eb; }
 .error { color: #b91c1c; font-size: 15px; margin: 6px 0 0; }
 .button {
 display: block;
 width: 100%;
 margin-top: 28px;
 background-color: #2563eb;
 color: #ffffff;
 border: 0;
 padding: 14px 22px;
 border-radius: 8px;
 font-size: 18px;
 font-weight: 600;
 cursor: pointer;
 }
 .button:hover { background-color: #1e40af; }
 .success-icon {
 width: 64px;
 height: 64px;
 margin: 0 auto 16px;
 border-radius: 50%;
 background: #dcfce7;
 position: relative;
 }
 .success-icon::after {
 content: '';
 position: absolute;
 left: 23px;
 top: 15px;
 width: 14px;
 height: 26px;
 border: solid #16a34a;
 border-width: 0 4px 4px 0;
 border-radius: 2px;
 transform: rotate(45deg);
 }
 .footer { margin-top: 30px; font-size: 13px; color: #9ca3af; text-align: center; }
</style>
