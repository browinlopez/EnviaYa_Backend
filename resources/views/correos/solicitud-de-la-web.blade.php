{{-- Texto plano a propósito: lo lee el equipo para decidir si llamar, no un cliente. --}}
Radicado:  {{ $solicitud->code }}
Qué pide:  {{ $etiqueta }}
Quién:     {{ $solicitud->name ?: 'sin nombre' }}
Contacto:  {{ $solicitud->contact ?: 'sin contacto' }}
@if ($solicitud->neighborhood)
Barrio:    {{ $solicitud->neighborhood }}
@endif
@if ($solicitud->due_at)

PLAZO: {{ $solicitud->due_at->format('d/m/Y') }} — prometido por escrito en la web.
@endif
@if ($solicitud->message)

Mensaje:
{{ \Illuminate\Support\Str::limit((string) $solicitud->message, 600) }}
@endif
@if ($panel !== '')

En el panel: {{ $panel }}/solicitudes
@endif
