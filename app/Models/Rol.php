<?php

namespace App\Models;

use Database\Factories\RolFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Un rol del panel. Son nueve.
 *
 * ⚠️ **La colección vieja se llama `roles`, no `rols`.** El pluralizador de Eloquent
 * sobre `Rol` da `rols`, que existe en MongoDB con seis documentos y está muerta:
 * eso ya hizo cargar datos equivocados al ETL una vez. Acá la tabla es `roles` y no
 * hay ambigüedad. Ver DATA-3.
 *
 * ⚠️ Hay **tres roles repetidos** en producción, con cero usuarios cada uno, y la
 * columna es UNIQUE: se borran antes de migrar. Ver DATA-6.
 *
 * @property int $id
 * @property string $rol
 * @property string $display_rol
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, User> $users
 */
#[Fillable(['rol', 'display_rol'])]
class Rol extends Model
{
    /** @use HasFactory<RolFactory> */
    use HasFactory;

    /**
     * ⚠️ Declarado a mano, y no es opcional: el pluralizador de Eloquent sobre `Rol`
     * da `rols`. Sin esta línea las consultas van a una tabla que no existe, y en
     * MongoDB iban a una que **sí** existía y estaba muerta. Ver el docblock de
     * arriba.
     */
    protected $table = 'roles';

    public const ADMIN = 'admin';

    public const EMPLEADO = 'empleado';

    public const RESTRINGIDO = 'restringido';

    public const CADETE = 'cadete';

    public const CLIENTE_APP = 'cliente_app';

    public const CLIENTE_API = 'cliente_api';

    /**
     * Los roles que usan el panel o la API; los otros dos son de las aplicaciones.
     *
     * ⚠️ Vive acá porque la preguntan tres pantallas —el listado de usuarios de /panel, el
     * de /admin y el menú lateral— y una lista repetida es una lista que se desincroniza.
     * Es el mismo recorte que hacía el listado viejo, que mostraba sólo estos cuatro de
     * los seis roles.
     *
     * @var list<string>
     */
    public const DEL_PANEL = [
        self::ADMIN,
        self::EMPLEADO,
        self::RESTRINGIDO,
        self::CLIENTE_API,
    ];

    /**
     * Los roles que exigen tener un cliente atado a la cuenta.
     *
     * Son dos, y por motivos distintos: un comercio `restringido`, para saber **qué
     * pedidos ve** (PANEL-3), y una integración `cliente_api`, para saber **a quién se le
     * facturan** los pedidos que carga por la API (API 5/7). Ver `User::clienteAsignado()`.
     *
     * ⚠️ **Vive acá porque la misma pregunta la hacen tres lugares y uno la tenía mal.**
     * El validador del panel, el formulario de /admin y el de /panel preguntaban cada uno
     * por su cuenta, y el de /panel listaba sólo `restringido`: el campo del cliente no se
     * dibujaba para una integración, así que el alta se mandaba sin él, el servidor la
     * rechazaba por obligatorio y el error volvía a un campo que no estaba en la pantalla.
     * Resultado: se apretaba Guardar y no pasaba nada, sin un solo mensaje. Lo encontró
     * intentar crear una cuenta de API el 2026-12-18.
     *
     * @var list<string>
     */
    public const NECESITAN_CLIENTE = [
        self::RESTRINGIDO,
        self::CLIENTE_API,
    ];

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
