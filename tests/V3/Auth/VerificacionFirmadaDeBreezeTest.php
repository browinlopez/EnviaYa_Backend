<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Tests\V3\Identidad\Personas;

// La ruta de Breeze sigue viva en `routes/auth.php` junto al enlace por token propio.
function sinVerificarParaBreeze(): User
{
    $persona = Personas::con(1);
    DB::table('users')->where('id', $persona->getKey())->update(['email_verified_at' => null]);

    return $persona->fresh();
}

function enlaceFirmadoDeBreeze(User $persona, string $huella): string
{
    return URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
        'id' => $persona->getKey(), 'hash' => $huella,
    ]);
}

it('el aviso de verificación dice si el correo ya está verificado', function () {
    $persona = sinVerificarParaBreeze();

    $this->actingAs($persona, 'web')->get('/laravel-verify-email')
        ->assertOk()
        ->assertJson(['verified' => false]);
});

it('el enlace firmado verifica el correo, avisa y lleva al panel', function () {
    $persona = sinVerificarParaBreeze();
    Event::fake([Verified::class]);

    $this->actingAs($persona, 'web')
        ->get(enlaceFirmadoDeBreeze($persona, sha1($persona->email)))
        ->assertRedirect(route('dashboard', absolute: false).'?verified=1');

    Event::assertDispatched(Verified::class);
    expect($persona->fresh()->hasVerifiedEmail())->toBeTrue();
});

it('con la huella de otro correo no verifica', function () {
    $persona = sinVerificarParaBreeze();

    $this->actingAs($persona, 'web')
        ->get(enlaceFirmadoDeBreeze($persona, sha1('otro-correo@vecipaya.test')))
        ->assertForbidden();

    expect($persona->fresh()->hasVerifiedEmail())->toBeFalse();
});
