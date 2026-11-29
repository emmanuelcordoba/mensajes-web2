<?php

namespace Database\Factories;

use App\Models\ParadaPedido;
use App\Models\Pedido;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ParadaPedido>
 */
class ParadaPedidoFactory extends Factory
{
    /**
     * Por omisión, una parada como la que escribe la app publicada: la dirección desarmada y
     * **sin punto**.
     *
     * ⚠️ Es a propósito que el punto no venga por omisión. La app que está en los teléfonos
     * calcula el `place_id` para cotizar y no lo manda en el alta, así que «con calle y
     * localidad pero sin coordenadas» es el caso más común de esta tabla y tiene que ser lo que
     * una prueba obtiene cuando no pide otra cosa. Para el otro, `conElPunto()`.
     *
     * ⚠️ La localidad sale de `config/cobertura.php` y no está escrita acá: si alguna vez
     * cambia la cobertura, las pruebas siguen armando paradas válidas en vez de empezar a
     * fallar por un dato de prueba viejo.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $localidades = config('cobertura.localidades');

        return [
            'pedido_id' => Pedido::factory(),
            'orden' => ParadaPedido::ORDEN_DEL_ORIGEN,
            'calle_altura' => fake()->streetName().' '.fake()->numberBetween(1, 2500),
            'depto' => null,
            'localidad' => is_array($localidades) && $localidades !== []
                ? (string) fake()->randomElement($localidades)
                : 'San Miguel de Tucumán',
            'lat' => null,
            'lon' => null,
            'place_id' => null,
        ];
    }

    /**
     * Una parada con el punto resuelto, como la que deja la app nueva o la API de integración.
     *
     * El `place_id` es único por fila a propósito: «recientes» de 4/8 deduplica por lugar, y
     * una factory que repitiera el valor haría pasar esa prueba por el motivo equivocado.
     */
    public function conElPunto(): static
    {
        return $this->state(fn (array $atributos): array => [
            'lat' => fake()->latitude(-26.93, -26.71),
            'lon' => fake()->longitude(-65.37, -64.98),
            'place_id' => 'ChIJ'.fake()->unique()->bothify('??##??##??##'),
        ]);
    }

    /**
     * Una parada de la API de integración: punto y localidad verificados por Google, sin calle
     * ni depto.
     *
     * Esa API recibe la dirección como un texto libre de 255 y no tiene campo de depto, así que
     * no hay de dónde sacar una «calle y altura» de 40 sin cortar a ciegas.
     */
    public function deLaApiDeIntegracion(): static
    {
        return $this->conElPunto()->state(fn (array $atributos): array => [
            'calle_altura' => null,
            'depto' => null,
        ]);
    }

    public function enElOrden(int $orden): static
    {
        return $this->state(fn (array $atributos): array => ['orden' => $orden]);
    }
}
