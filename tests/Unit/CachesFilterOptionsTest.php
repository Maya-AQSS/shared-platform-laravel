<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Maya\Platform\Data\ApplicationRefDto;
use Maya\Platform\Repositories\AbstractFdwRepository;
use Maya\Platform\Support\CachesFilterOptions;

/**
 * Concrete class that uses the trait under test.
 */
class FilterOptionService
{
    use CachesFilterOptions;

    public function getOptions(string $key, int $ttl, callable $resolver): mixed
    {
        return $this->rememberFilterOptions($key, $ttl, $resolver);
    }
}

class FilterOptionApplication extends Model
{
    protected $table = 'applications';

    public $incrementing = false;

    protected $keyType = 'string';
}

it('calls Cache::remember with the given key, ttl and resolver', function (): void {
    Cache::shouldReceive('remember')
        ->once()
        ->with('filter:options:v1', 300, \Mockery::type('callable'))
        ->andReturn(['option_a', 'option_b']);

    $service = new FilterOptionService;
    $result = $service->getOptions('filter:options:v1', 300, fn () => ['option_a', 'option_b']);

    expect($result)->toBe(['option_a', 'option_b']);
});

it('returns value from cache on cache hit without calling resolver again', function (): void {
    Cache::shouldReceive('remember')
        ->twice()
        ->with('filter:hit', 60, \Mockery::type('callable'))
        ->andReturn([1, 2, 3]);

    $resolver = fn () => [1, 2, 3];
    $service = new FilterOptionService;

    $first = $service->getOptions('filter:hit', 60, $resolver);
    $second = $service->getOptions('filter:hit', 60, $resolver);

    expect($first)->toBe([1, 2, 3]);
    expect($second)->toBe([1, 2, 3]);
});

it('passes the resolver callable through to Cache::remember unchanged', function (): void {
    $capturedResolver = null;

    Cache::shouldReceive('remember')
        ->once()
        ->withArgs(function (string $key, int $ttl, callable $resolver) use (&$capturedResolver): bool {
            $capturedResolver = $resolver;

            return true;
        })
        ->andReturn(null);

    $myResolver = fn () => 'payload';
    $service = new FilterOptionService;
    $service->getOptions('any:key', 120, $myResolver);

    // The resolver passed to Cache::remember should behave identically to the original.
    expect($capturedResolver())->toBe('payload');
});

it('works with different cache key namespaces', function (): void {
    Cache::shouldReceive('remember')
        ->once()
        ->with('applications:pluck_for_filter:v3:active', 300, \Mockery::type('callable'))
        ->andReturn(['app_a']);

    $service = new FilterOptionService;
    $result = $service->getOptions('applications:pluck_for_filter:v3:active', 300, fn () => ['app_a']);

    expect($result)->toBe(['app_a']);
});

it('supports zero ttl (no-cache semantics delegated to Cache driver)', function (): void {
    Cache::shouldReceive('remember')
        ->once()
        ->with('some:key', 0, \Mockery::type('callable'))
        ->andReturn([]);

    $service = new FilterOptionService;
    $result = $service->getOptions('some:key', 0, fn () => []);

    expect($result)->toBe([]);
});

it('devuelve las mismas opciones al leerlas de una caché que serializa', function (): void {
    $service = new FilterOptionService;
    $calls = 0;
    $resolver = function () use (&$calls): array {
        $calls++;

        return [['id' => 1, 'name' => 'DMS'], ['id' => 2, 'name' => 'Logs']];
    };

    $first = $service->getOptions('filter:arrays', 300, $resolver);
    $second = $service->getOptions('filter:arrays', 300, $resolver);

    expect($second)->toBe($first)->and($calls)->toBe(1);
});

it('rechaza los objetos que la caché no podría devolver', function (mixed $options): void {
    expect(fn () => (new FilterOptionService)->getOptions('filter:objects', 300, fn () => $options))
        ->toThrow(LogicException::class, 'filter:objects');
})->with([
    'Collection' => [fn () => collect(['1' => 'DMS'])],
    'lista de DTO' => [fn () => [new ApplicationRefDto(1, 'DMS', 'dms')]],
]);

it('los rechaza también con un almacén que no serializa, como el de las pruebas de las apps', function (): void {
    config(['cache.stores.array.serialize' => false]);

    expect(fn () => (new FilterOptionService)->getOptions('filter:objects', 300, fn () => collect(['DMS'])))
        ->toThrow(LogicException::class);
});

it('admite los objetos que la app permite en cache.serializable_classes', function (mixed $allowed): void {
    config(['cache.serializable_classes' => $allowed]);
    $service = new FilterOptionService;
    $resolver = fn (): array => [new ApplicationRefDto(1, 'DMS', 'dms')];

    $first = $service->getOptions('filter:allowed', 300, $resolver);
    $second = $service->getOptions('filter:allowed', 300, $resolver);

    expect($second)->toEqual($first);
})->with([
    'sin restricción' => [null],
    'todas' => [true],
    'en la lista' => [[ApplicationRefDto::class]],
]);

it('no deja en la caché las opciones que rechaza: al corregir el resolver, vuelve a funcionar', function (): void {
    $service = new FilterOptionService;
    expect(fn () => $service->getOptions('filter:rejected', 300, fn () => collect(['DMS'])))->toThrow(LogicException::class);

    expect(Cache::has('filter:rejected'))->toBeFalse()
        ->and($service->getOptions('filter:rejected', 300, fn () => ['DMS']))->toBe(['DMS']);
});

it('recalcula la entrada con objetos que dejó una versión anterior', function (): void {
    Cache::put('filter:old', collect(['Antiguo']), 300);

    expect((new FilterOptionService)->getOptions('filter:old', 300, fn () => ['DMS']))->toBe(['DMS'])
        ->and(Cache::get('filter:old'))->toBe(['DMS']);
});

it('guarda lo que da AbstractFdwRepository::pluckForFilter() como indica el ejemplo', function (): void {
    Schema::create('applications', function ($table): void {
        $table->string('id');
        $table->string('name');
    });
    DB::table('applications')->insert([['id' => 'b', 'name' => 'Logs'], ['id' => 'a', 'name' => 'DMS']]);
    $repository = new class extends AbstractFdwRepository
    {
        protected function modelClass(): string
        {
            return FilterOptionApplication::class;
        }
    };

    $options = fn (): array => (new FilterOptionService)
        ->getOptions('filter:applications', 300, fn (): array => $repository->pluckForFilter()->all());

    expect($options())->toBe(['a' => 'DMS', 'b' => 'Logs'])->and($options())->toBe(['a' => 'DMS', 'b' => 'Logs']);
});
