{{-- Texto plano, como el de las solicitudes de la web: lo lee el equipo para atenderlo. --}}
Radicado:  {{ $caso->code }}
Tipo:      {{ ucfirst((string) $caso->type) }}
Prioridad: {{ $caso->priority }}
@if ($caso->due_at)
Vence:     {{ $caso->due_at->format('d/m/Y') }}
@endif
Quién:     {{ $caso->contact_name ?: 'sin nombre' }}
Correo:    {{ $caso->contact_email ?: 'sin correo' }}
@if ($caso->contact_phone)
Teléfono:  {{ $caso->contact_phone }}
@endif
@if ($caso->order_id)
Pedido:    #{{ $caso->order_id }}
@endif

Asunto: {{ $caso->subject }}

{{ \Illuminate\Support\Str::limit((string) $caso->description, 600) }}
@if ($panel !== '')

En el panel: {{ $panel }}/pqrs
@endif
