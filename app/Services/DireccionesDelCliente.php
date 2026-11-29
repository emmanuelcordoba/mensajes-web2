<?php

namespace App\Services;

use App\Exceptions\DireccionRechazada;
use App\Exceptions\MapaNoDisponible;
use App\Models\Cliente;
use App\Models\DireccionCliente;
use App\Support\Ubicacion;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Las direcciones que el cliente se guarda: guardarlas, editarlas, elegir la principal y
 * borrarlas.
 *
 * ⚠️ **La cobertura se valida acá y contra lo que dice GOOGLE, no el teléfono.** La app manda
 * un `place_id` y el texto que la persona vio; la provincia, la localidad y las coordenadas
 * las resuelve el servidor con `GoogleMaps::geocodificarPlaceId()`. Si eso se invirtiera
 * —creerle los campos al cliente— la comprobación de cobertura sería decorativa: una petición
 * armada a mano guardaría una dirección «de Yerba Buena» que en realidad queda en otra
 * provincia, y después el alta la cotizaría sobre un punto que nadie revisó.
 *
 * ⚠️ **`clientes.direccion` se mantiene en sincronía con la principal.** Es la columna que el
 * operador ve y busca en el panel —`ClienteController::CAMPOS_DE_BUSQUEDA`, `ClientesTable`,
 * `AsignarCadeteRequest`—, así que no puede quedar diciendo una dirección vieja cuando el
 * cliente ya cambió la suya. Va con el mismo formato de una línea que el pedido, que es lo
 * que hace `DireccionCliente::comoTexto()`.
 *
 * ⚠️ **El tope se hace cumplir bloqueando la fila del cliente**, y no contando y después
 * insertando. Contar sin bloquear tiene exactamente el problema que dejó el tope fuera de la
 * base: bajo READ COMMITTED dos peticiones simultáneas cuentan nueve cada una, ninguna ve la
 * fila de la otra, y el cliente termina con once. El `lockForUpdate()` sobre el cliente las
 * pone en fila.
 */
class DireccionesDelCliente
{
    public function __construct(protected GoogleMaps $mapas) {}

    /**
     * Las que tiene guardadas: la principal primero y después las más nuevas.
     *
     * @return Collection<int, DireccionCliente>
     */
    public function suyas(Cliente $cliente): Collection
    {
        return $cliente->direcciones()->get();
    }

    /**
     * Guarda una dirección nueva.
     *
     * @param  array<string, mixed>  $datos  Ya validados por `GuardarDireccionRequest`.
     *
     * @throws DireccionRechazada Fuera de cobertura, repetida, pasada de tope o desconocida.
     * @throws MapaNoDisponible
     */
    public function guardar(Cliente $cliente, array $datos): DireccionCliente
    {
        $placeId = (string) $datos['place_id'];
        $depto = self::texto($datos['depto'] ?? null);

        // ⚠️ Google se consulta ANTES de abrir la transacción: son hasta cinco segundos de
        // espera, y una transacción abierta mientras se espera a un tercero mantiene tomado
        // el bloqueo del cliente todo ese tiempo.
        $ubicacion = $this->mapas->geocodificarPlaceId($placeId);

        if ($ubicacion === null || $ubicacion->lat === null || $ubicacion->lng === null) {
            throw new DireccionRechazada(
                'No pudimos ubicar esa dirección. Probá eligiéndola de nuevo en el buscador.'
            );
        }

        if (! $ubicacion->estaEnCobertura()) {
            throw new DireccionRechazada(self::fueraDeCobertura($ubicacion));
        }

        return DB::transaction(function () use ($cliente, $datos, $placeId, $depto, $ubicacion): DireccionCliente {
            $cuantas = $this->contarBloqueando($cliente);

            if ($cuantas >= DireccionCliente::MAXIMO_POR_CLIENTE) {
                throw new DireccionRechazada(
                    'Ya tenés guardadas '.DireccionCliente::MAXIMO_POR_CLIENTE.' direcciones, que es el máximo. '
                    .'Borrá una que no uses para guardar esta.'
                );
            }

            if ($this->yaLaTiene($cliente, $placeId, $depto)) {
                throw new DireccionRechazada('Esa dirección ya está entre las tuyas.');
            }

            $direccion = $cliente->direcciones()->create([
                'etiqueta' => self::texto($datos['etiqueta'] ?? null),
                'calle_altura' => trim((string) $datos['calle_altura']),
                'depto' => $depto,
                // ⚠️ De Google, no de la petición. Ver el docblock de la clase.
                'localidad' => (string) $ubicacion->localidad,
                'provincia' => (string) $ubicacion->provincia,
                'lat' => (float) $ubicacion->lat,
                'lon' => (float) $ubicacion->lng,
                'place_id' => $placeId,
            ]);

            // La primera que guarda es la principal sin que tenga que elegirla: así el cliente
            // nunca queda con direcciones y ninguna principal, y `clientes.direccion` empieza
            // a decir algo verificado.
            if ($cuantas === 0) {
                $this->subirAPrincipal($cliente, $direccion);
            }

            return $direccion;
        });
    }

    /**
     * Cambia la etiqueta y el depto, que es lo que se puede editar sin volver a buscar.
     *
     * La dirección en sí no se edita: cambiarla es elegirla de nuevo en el buscador, porque el
     * texto sin su `place_id` y sus coordenadas no significa nada. Ver 8/8.
     *
     * @param  array<string, mixed>  $datos  Ya validados por `EditarDireccionRequest`.
     *
     * @throws DireccionRechazada
     */
    public function editar(Cliente $cliente, DireccionCliente $direccion, array $datos): DireccionCliente
    {
        return DB::transaction(function () use ($cliente, $direccion, $datos): DireccionCliente {
            if (array_key_exists('etiqueta', $datos)) {
                $direccion->etiqueta = self::texto($datos['etiqueta']);
            }

            if (array_key_exists('depto', $datos)) {
                $depto = self::texto($datos['depto']);

                // ⚠️ El depto entra en la clave que impide repetir una dirección, así que
                // cambiarlo puede chocar con otra que el cliente ya tiene: el 5C de la misma
                // torre. Se comprueba acá para contestar el motivo y no un 500 del índice.
                if ($depto !== $direccion->depto
                    && $this->yaLaTiene($cliente, $direccion->place_id, $depto, $direccion->id)) {
                    throw new DireccionRechazada('Ya tenés guardada esa dirección con ese departamento.');
                }

                $direccion->depto = $depto;
            }

            $direccion->save();

            // El depto es parte del texto de una línea, así que si ésta es la principal hay que
            // volver a escribir la del panel.
            if ($direccion->principal) {
                $this->sincronizarLaDelPanel($cliente, $direccion);
            }

            return $direccion;
        });
    }

    /**
     * Pone ésta como la principal.
     *
     * ⚠️ **Es una operación propia y no un `PATCH` con `principal: true`.** Son dos escrituras
     * —bajar la que estaba y subir ésta— y tienen que ir juntas: por separado, dos peticiones
     * que se pisan dejarían dos principales, o ninguna.
     */
    public function marcarPrincipal(Cliente $cliente, DireccionCliente $direccion): DireccionCliente
    {
        DB::transaction(function () use ($cliente, $direccion): void {
            $this->subirAPrincipal($cliente, $direccion);
        });

        return $direccion;
    }

    /**
     * Borra una dirección.
     *
     * Es borrado lógico, como el resto del sistema. Y **no puede dejar al cliente sin
     * principal**: si borra la principal y le quedan otras, la más nueva pasa a ser la
     * principal. Si era la única, `clientes.direccion` queda como estaba —la columna es
     * `required` y el panel la necesita—, así que el operador sigue viendo el último texto
     * bueno en lugar de nada.
     */
    public function borrar(Cliente $cliente, DireccionCliente $direccion): void
    {
        DB::transaction(function () use ($cliente, $direccion): void {
            $eraLaPrincipal = $direccion->principal;

            $direccion->delete();

            if (! $eraLaPrincipal) {
                return;
            }

            // El orden de la relación es la principal y después las más nuevas, y la borrada
            // ya no está: ésta es la más nueva de las que quedan.
            $siguiente = $cliente->direcciones()->first();

            if ($siguiente !== null) {
                $this->subirAPrincipal($cliente, $siguiente);
            }
        });
    }

    /**
     * Baja la que estaba y sube ésta, en ese orden.
     *
     * ⚠️ El orden importa: el índice `direcciones_una_principal_por_cliente` es único y no es
     * diferido, así que subir antes de bajar choca en el acto.
     */
    protected function subirAPrincipal(Cliente $cliente, DireccionCliente $direccion): void
    {
        $cliente->direcciones()
            ->where('principal', true)
            ->whereKeyNot($direccion->id)
            ->update(['principal' => false]);

        $direccion->principal = true;
        $direccion->save();

        $this->sincronizarLaDelPanel($cliente, $direccion);
    }

    /** Escribe la principal en `clientes.direccion`, que es la que lee el panel. */
    protected function sincronizarLaDelPanel(Cliente $cliente, DireccionCliente $direccion): void
    {
        $cliente->direccion = $direccion->comoTexto();
        $cliente->save();
    }

    /**
     * Cuántas tiene, bloqueando al cliente hasta que termine la transacción.
     *
     * El bloqueo va sobre la fila del cliente —no sobre las direcciones— porque lo que hay que
     * serializar es «cuántas tiene este cliente», y una fila que todavía no existe no se puede
     * bloquear.
     */
    protected function contarBloqueando(Cliente $cliente): int
    {
        Cliente::query()->whereKey($cliente->id)->lockForUpdate()->first();

        return $cliente->direcciones()->count();
    }

    /**
     * Si el cliente ya tiene guardado este lugar con este depto.
     *
     * Es la misma clave que el índice `direcciones_sin_repetir_por_cliente`, comprobada acá
     * para poder contestar el motivo. El índice queda como respaldo.
     */
    protected function yaLaTiene(Cliente $cliente, string $placeId, ?string $depto, ?int $exceptoId = null): bool
    {
        $consulta = $cliente->direcciones()->where('place_id', $placeId);

        // ⚠️ `where('depto', null)` genera `= null`, que en SQL no es verdadero nunca: sin
        // esto, dos direcciones sin depto nunca se verían como repetidas acá y el choque lo
        // daría el índice, con un 500.
        if ($depto === null) {
            $consulta->whereNull('depto');
        } else {
            $consulta->where('depto', $depto);
        }

        if ($exceptoId !== null) {
            $consulta->whereKeyNot($exceptoId);
        }

        return $consulta->exists();
    }

    /** El motivo, nombrando el lugar que devolvió Google y no el que escribió el cliente. */
    protected static function fueraDeCobertura(Ubicacion $ubicacion): string
    {
        $donde = $ubicacion->localidad ?? $ubicacion->provincia;

        return 'Todavía no llegamos'.($donde === null ? ' a esa zona' : ' a '.$donde)
            .'. Cubrimos '.implode(', ', Ubicacion::localidades()).'.';
    }

    /** Un texto opcional: vacío es lo mismo que no haber mandado nada. */
    protected static function texto(mixed $valor): ?string
    {
        $texto = trim((string) (is_scalar($valor) ? $valor : ''));

        return $texto === '' ? null : $texto;
    }
}
