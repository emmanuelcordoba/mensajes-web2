<?php

namespace Database\Factories;

use App\Models\Cliente;
use App\Models\ParadaPedido;
use App\Models\Pedido;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Pedido>
 */
class PedidoFactory extends Factory
{
    /**
     * Por omisión, un pedido del panel: sin cliente vinculado y con el nombre
     * suelto, que es el 57% de los pedidos reales.
     *
     * `numero` no se define: lo pone `pedidos_numero_seq`.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'direccion' => fake()->streetAddress(),
            'destino' => fake()->streetAddress(),
            'detalle' => fake()->sentence(),
            'telefono' => fake()->numerify('381#######'),
            'valor' => fake()->randomFloat(2, 500, 9000),
            'plataforma_origen' => Pedido::PLATAFORMA_WEB,
            'estado' => Pedido::ESTADO_SIN_ASIGNAR,
            'nombre_cliente' => fake()->name(),
        ];
    }

    /** Un pedido de la app, vinculado a su cliente. */
    public function deLaApp(): static
    {
        return $this->state(fn (array $atributos): array => [
            'plataforma_origen' => Pedido::PLATAFORMA_APP,
            'nombre_cliente' => null,
            'cliente_id' => Cliente::factory()->deLaApp(),
        ]);
    }

    public function enEstado(string $estado): static
    {
        return $this->state(fn (array $atributos): array => ['estado' => $estado]);
    }

    /**
     * Un pedido con su recorrido escrito: las dos paradas, cada una con su punto.
     *
     * ⚠️ **No es el estado por omisión, y es a propósito.** La mayoría de los pedidos de esta
     * tabla no tiene ninguna parada —los 959.973 que ya existen, los que carga el panel y los
     * que manda la app publicada—, así que «sin recorrido» es el caso normal y tiene que ser lo
     * que una prueba obtiene cuando no pide otra cosa.
     *
     * Es `afterCreating` y no un `state`: una parada es una fila hija y necesita el `pedido_id`,
     * así que no puede salir de los atributos del pedido.
     *
     * @param  int  $cuantas  Para el día que un pedido sea un recorrido de verdad. Hoy, dos.
     */
    public function conElRecorrido(int $cuantas = 2): static
    {
        return $this->afterCreating(function (Pedido $pedido) use ($cuantas): void {
            foreach (range(ParadaPedido::ORDEN_DEL_ORIGEN, $cuantas) as $orden) {
                ParadaPedido::factory()->conElPunto()->enElOrden($orden)->create([
                    'pedido_id' => $pedido->id,
                ]);
            }

            $pedido->unsetRelation('paradas');
        });
    }
}
