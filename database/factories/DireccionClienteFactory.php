<?php

namespace Database\Factories;

use App\Models\Cliente;
use App\Models\DireccionCliente;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DireccionCliente>
 */
class DireccionClienteFactory extends Factory
{
    /**
     * Una dirección verificada y dentro del área de cobertura, que es la única clase que la
     * tabla acepta.
     *
     * ⚠️ La localidad y la provincia salen de `config/cobertura.php` y no están escritas acá:
     * si alguna vez cambia la cobertura, las pruebas siguen armando direcciones válidas en vez
     * de empezar a fallar por un dato de prueba viejo.
     *
     * El `place_id` es único por fila a propósito: hay un índice que no deja al mismo cliente
     * guardar dos veces la misma dirección, y una factory que repitiera el valor haría fallar
     * cualquier prueba que cree dos.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $localidades = config('cobertura.localidades');
        $provincia = config('cobertura.provincia');

        return [
            'cliente_id' => Cliente::factory(),
            'etiqueta' => fake()->randomElement(['Local', 'Depósito', 'Casa', null]),
            'calle_altura' => fake()->streetName().' '.fake()->numberBetween(1, 2500),
            'depto' => fake()->boolean(30) ? fake()->bothify('?#') : null,
            'localidad' => is_array($localidades) && $localidades !== []
                ? (string) fake()->randomElement($localidades)
                : 'San Miguel de Tucumán',
            'provincia' => is_string($provincia) ? $provincia : 'Tucumán',
            'lat' => fake()->latitude(-26.93, -26.71),
            'lon' => fake()->longitude(-65.37, -64.98),
            'place_id' => 'ChIJ'.fake()->unique()->bothify('??##??##??##??##'),
            'principal' => false,
        ];
    }

    /** La que la app ofrece primero, y la que el panel ve. */
    public function principal(): static
    {
        return $this->state(fn (array $atributos): array => ['principal' => true]);
    }

    /**
     * Una que quedó fuera del área de cobertura.
     *
     * No es un caso hipotético: la cobertura es configuración y puede cambiar después de que
     * el cliente guardó la dirección. La tabla la acepta —fue válida cuando se guardó— y es la
     * app la que tiene que mostrarla deshabilitada.
     */
    public function fueraDeCobertura(): static
    {
        return $this->state(fn (array $atributos): array => [
            'localidad' => 'Simoca',
            'provincia' => 'Tucumán',
        ]);
    }
}
