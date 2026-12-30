<?php

declare(strict_types=1);

namespace Maya\Platform\Support;

use Illuminate\Support\Facades\Cache;
use LogicException;

/**
 * Trait para servicios que cachean opciones de filtros dropdown.
 *
 * Uso:
 *
 *     class ApplicationService
 *     {
 *         use CachesFilterOptions;
 *
 *         public function pluckForFilter(string $scope): array
 *         {
 *             return $this->rememberFilterOptions(
 *                 'applications:pluck_for_filter:v1:'.$scope,
 *                 300,
 *                 fn (): array => $this->repository->pluckForFilter($scope)->all(), // array, no Collection
 *             );
 *         }
 *     }
 */
trait CachesFilterOptions
{
    /**
     * Recupera opciones de filtro de la caché o las computa y almacena.
     *
     * El resolver debe devolver arrays o escalares. Los objetos (DTO, Collection) solo
     * valen si `cache.serializable_classes` los admite: si no, Redis los devuelve como
     * `__PHP_Incomplete_Class` a partir de la segunda lectura.
     *
     * @template T
     * @param  callable(): T  $resolver
     * @return T
     *
     * @throws LogicException si las opciones llevan un objeto que la caché no puede devolver
     */
    protected function rememberFilterOptions(string $key, int $ttl, callable $resolver): mixed
    {
        $compute = function () use ($key, $resolver): mixed {
            $options = $resolver();
            $object = $this->uncacheableObject($options);

            // Falla ya en la primera lectura y con cualquier almacén: el `array` de las pruebas no
            // serializa, así que sin esto el fallo solo se vería en producción.
            if ($object !== null) {
                throw new LogicException(sprintf(
                    'Las opciones de filtro «%s» llevan un objeto %s que cache.serializable_classes no admite: '
                    .'al leerlas de la caché volvería incompleto. Devuelve arrays o escalares.',
                    $key,
                    $object::class,
                ));
            }

            return $options;
        };

        $options = Cache::remember($key, $ttl, $compute);

        if ($this->uncacheableObject($options) !== null) {
            // La guardó una versión anterior: se recalcula en vez de esperar a que caduque.
            Cache::forget($key);
            $options = Cache::remember($key, $ttl, $compute);
        }

        return $options;
    }

    private function uncacheableObject(mixed $options): ?object
    {
        $allowed = config('cache.serializable_classes');

        if ($allowed === null || $allowed === true) {
            return null;
        }

        $values = [$options];
        $found = null;

        array_walk_recursive($values, static function (mixed $value) use ($allowed, &$found): void {
            if (is_object($value) && ! in_array($value::class, (array) $allowed, true)) {
                $found ??= $value;
            }
        });

        return $found;
    }
}
