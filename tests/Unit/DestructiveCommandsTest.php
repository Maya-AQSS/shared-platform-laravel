<?php

declare(strict_types=1);

use Illuminate\Database\Console\Migrations\FreshCommand;
use Illuminate\Database\Console\WipeCommand;
use Illuminate\Support\Facades\Schema;
use Maya\Platform\Providers\SharedPlatformServiceProvider;

afterEach(function () {
    FreshCommand::prohibit(false);
    WipeCommand::prohibit(false);
});

it('no vacía la base en producción, ni siquiera con --force', function (string $command) {
    Schema::create('datos', fn ($table) => $table->id());
    $this->app->detectEnvironment(fn () => 'production');
    (new SharedPlatformServiceProvider($this->app))->boot();

    $this->artisan($command, ['--force' => true])->assertFailed();

    expect(Schema::hasTable('datos'))->toBeTrue();
})->with(['migrate:fresh', 'db:wipe']);

it('los permite fuera de producción', function () {
    Schema::create('datos', fn ($table) => $table->id());

    $this->artisan('db:wipe')->assertSuccessful();

    expect(Schema::hasTable('datos'))->toBeFalse();
});
