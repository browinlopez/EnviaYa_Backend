{{-- Correo del informe del panel: tablas y estilos en línea porque Gmail y Outlook ignoran el CSS moderno. --}}
@php
    use App\Services\Reportes\InformeDelPanel;
    $colores = ['bien' => '#1F7A4D', 'mal' => '#B23A2B', 'ojo' => '#B7791F', 'info' => '#4A4867'];
    $signos = ['bien' => '▲', 'mal' => '▼', 'ojo' => '!', 'info' => '•'];
@endphp
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $d['titulo'] }}</title>
</head>
<body style="margin:0;padding:0;background:#f4f5f9;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1f2333;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f5f9;padding:24px 12px;">
<tr><td align="center">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;border:1px solid #e3e6f0;border-radius:12px;overflow:hidden;">
        <tr>
            <td style="background:#1B1464;padding:20px 24px;color:#ffffff;">
                <div style="font-size:12px;letter-spacing:.06em;text-transform:uppercase;opacity:.8;font-weight:700;">VeciPa'Ya</div>
                <div style="font-size:20px;font-weight:700;margin-top:4px;">{{ $d['titulo'] }}</div>
                <div style="font-size:13px;margin-top:4px;opacity:.85;">{{ $alcance }}</div>
            </td>
        </tr>
        <tr>
            <td style="padding:20px 24px 4px;font-size:14px;line-height:1.55;">
                {{ $remitente }} te envía este informe desde el panel. El archivo va adjunto.
                @if ($nota)
                    <div style="margin-top:12px;padding:12px 14px;background:#F6F5FD;border:1px solid #e3e6f0;border-radius:8px;">«{{ $nota }}»</div>
                @endif
            </td>
        </tr>
        @foreach ($d['secciones'] as $clave => $r)
            @if (count($r['lectura']))
                <tr>
                    <td style="padding:16px 24px 4px;">
                        <div style="font-size:12px;letter-spacing:.06em;text-transform:uppercase;color:#8a90a6;font-weight:700;margin-bottom:8px;">
                            {{ InformeDelPanel::SECCIONES[$clave] }} · lo que dicen las cifras
                        </div>
                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F6F5FD;border:1px solid #e3e6f0;border-radius:10px;">
                            @foreach ($r['lectura'] as $f)
                                <tr>
                                    <td width="22" valign="top" style="padding:8px 0 8px 14px;font-weight:700;color:{{ $colores[$f['tono']] ?? '#4A4867' }};">{{ $signos[$f['tono']] ?? '•' }}</td>
                                    <td style="padding:8px 14px 8px 4px;font-size:14px;line-height:1.5;">{{ $f['texto'] }}</td>
                                </tr>
                            @endforeach
                        </table>
                    </td>
                </tr>
            @endif
        @endforeach
        <tr>
            <td style="padding:20px 24px 24px;font-size:12px;color:#8a90a6;line-height:1.5;">
                Uso interno del equipo de VeciPa'Ya. Si no esperabas este correo, avísale a quien te lo mandó.
            </td>
        </tr>
    </table>
</td></tr>
</table>
</body>
</html>
