<?php

declare(strict_types=1);

it('dice que corre sobre la v3 para que el panel y la app enciendan lo suyo', function () {
    $this->getJson('/v1/app/config')
        ->assertOk()
        ->assertJsonPath('base', 'v3');
});
