<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Filament\Resources\Clientes\Schemas\ClienteForm;
use App\Models\Cliente;
use App\Models\MotivoBloqueo;
use App\Models\Rol;
use App\Models\User;
use App\Support\IpsPermitidas;
use Closure;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rules\Password;

/**
 * El formulario de una cuenta.
 *
 * ⚠️ ESTÁ ESCRITO A MANO Y NO ES EL QUE GENERÓ FILAMENT. El `--generate` arma el
 * formulario leyendo las columnas de la tabla, y por eso dejó puestos
 * `codigo_de_verificacion`, `two_factor_secret` y `two_factor_recovery_codes`: tres
 * campos que no se muestran ni se editan nunca. Con el código de verificación se le
 * cambia la contraseña a cualquiera —es SEC-10, por eso está en `#[Hidden]` del
 * modelo—, y los otros dos son el segundo factor de la persona. Una plantilla no sabe
 * eso; vuelve a aparecer cada vez que alguien corra el generador de nuevo.
 *
 * Lo que sí está es lo que el panel viejo editaba —nombre, email, contraseña, rol,
 * iniciales y color— más lo que el esquema nuevo agregó: el comercio de una cuenta
 * `restringido` (PANEL-3) y el motivo de bloqueo tomado de un catálogo (PANEL-12).
 */
class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('La cuenta')
                    ->columns(2)
                    ->components([
                        TextInput::make('name')
                            ->label('Nombre')
                            ->required()
                            ->maxLength(255),

                        TextInput::make('email')
                            ->label('Email')
                            ->email()
                            ->required()
                            ->maxLength(255)
                            // ⚠️ Se normaliza al salir del campo, antes de validar, y no
                            // al guardar. El modelo baja a minúsculas y recorta en su
                            // mutador, así que si acá se validara «Ana@X.com» tal cual,
                            // `unique` no encontraría la fila guardada como «ana@x.com»,
                            // pasaría la validación y reventaría contra el índice único
                            // al grabar. Normalizar primero hace que lo que se valida sea
                            // lo mismo que se guarda. De ahí salieron los 77 grupos de
                            // emails repetidos de producción: ver DATA-7.
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (Set $set, ?string $state) => $set(
                                'email',
                                mb_strtolower(trim((string) $state)),
                            ))
                            // Cuenta también las cuentas dadas de baja, porque el índice
                            // único las cuenta: una cuenta borrada sigue ocupando su
                            // email. Es la mitad de DATA-7 que no era obvia.
                            ->unique(ignoreRecord: true),

                        /*
                        | ⚠️ **Los dos campos de contraseña existen SÓLO al editar.** Una
                        | cuenta nace sin contraseña y la elige quien la va a usar, desde
                        | el enlace que recibe por correo: ver
                        | `App\Support\InvitacionDeCuenta`, y `CreateUser`, que es donde
                        | sale el aviso.
                        |
                        | Al editar siguen estando porque hacen falta para cuando alguien
                        | perdió el acceso y no puede recibir el correo. En blanco
                        | significa «no la toques»: sin `dehydrated`, un cambio de nombre
                        | le borraría la contraseña a la persona.
                        */
                        TextInput::make('password')
                            ->label('Contraseña')
                            ->password()
                            ->revealable()
                            ->rule(Password::default())
                            ->same('password_confirmation')
                            ->visible(fn (string $operation): bool => $operation === 'edit')
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->helperText('Dejala en blanco para no cambiarla. Es para cuando alguien perdió el acceso y no puede recibir el correo.'),

                        TextInput::make('password_confirmation')
                            ->label('Repetir contraseña')
                            ->password()
                            ->revealable()
                            ->visible(fn (string $operation): bool => $operation === 'edit')
                            // No es una columna: sólo existe para comparar.
                            ->dehydrated(false),
                    ]),

                Section::make('Qué puede hacer')
                    ->columns(2)
                    ->components([
                        Select::make('rol_id')
                            ->label('Rol')
                            ->relationship('rol', 'display_rol')
                            ->required()
                            ->native(false)
                            // ⚠️ `live` porque de este campo cuelga el del comercio. Sin
                            // esto el cambio no vuelve al servidor y el campo dependiente
                            // no aparece nunca: se elige «Restringido» y no pasa nada.
                            // Los tests NO lo ven —`fillForm()` vuelve a armar el esquema
                            // igual—, lo encontró abrir la pantalla.
                            ->live()
                            // ⚠️ Nadie se cambia el rol a sí mismo. Un administrador que
                            // se baja el rol pierde /admin en el mismo clic, y lo que
                            // queda es entrar a la base a mano. Deshabilitado no se
                            // manda, así que el valor queda como está.
                            ->disabled(fn (?User $record): bool => $record?->id === auth()->id())
                            ->helperText(fn (?User $record): ?string => $record?->id === auth()->id()
                                ? 'Es tu propia cuenta: el rol lo tiene que cambiar otro administrador.'
                                : null),

                        Select::make('cliente_asignado_id')
                            // ⚠️ La etiqueta cambia con el rol porque la cosa cambia con el
                            // rol: para un comercio es qué pedidos ve, para una integración
                            // es a quién se le factura. Una sola etiqueta tendría que mentir
                            // en uno de los dos.
                            ->label(fn (Get $get): string => self::esIntegracion($get('rol_id'))
                                ? 'Cliente al que se le factura'
                                : 'Comercio que ve')
                            ->relationship('clienteAsignado', 'nombre_mostrado')
                            // ⚠️ Con el número además del nombre: hay nombres repetidos
                            // entre los clientes, y un select con tres «Dasani SAS» no
                            // dice a cuál se está apuntando. Mismo problema que tuvo la
                            // pantalla de emails repetidos del sistema viejo.
                            ->getOptionLabelFromRecordUsing(
                                fn (Cliente $record): string => "N° {$record->numero} · {$record->nombre_mostrado}"
                            )
                            // Sin preload: son más de nueve mil clientes.
                            ->searchable(['numero', 'nombre_mostrado'])
                            ->preload(false)
                            /*
                            | ⚠️ **El alta de acá adentro, porque sin ella el formulario es
                            | un callejón sin salida.** Una cuenta de integración o
                            | restringida no se guarda sin cliente, y el buscador de arriba
                            | sólo encuentra los que ya existen: si el cliente todavía no
                            | estaba cargado había que irse a Clientes, darlo de alta y
                            | volver a empezar el formulario desde cero.
                            |
                            | Lo mismo ya existía en /panel desde el alta de cuentas de
                            | React —`nuevo-cliente.tsx` contra `POST /panel/clientes/rapido`—
                            | y en /admin no, porque es otro panel. Los campos se piden
                            | prestados a `ClienteForm` para que no haya dos formularios de
                            | cliente adentro de Filament.
                            |
                            | ⚠️ Devolver `null` es lo que **saca** el botón: el día que la
                            | política de clientes se recorte y esta persona no pueda darlos
                            | de alta, no va a ver un botón que contesta 403. Hoy los dos
                            | permisos coinciden —admin y empleado— y por eso no se nota.
                            */
                            ->createOptionForm(fn (): ?array => Gate::allows('create', Cliente::class)
                                ? ClienteForm::camposDelCliente()
                                : null)
                            ->createOptionModalHeading('Nuevo cliente')
                            // ⚠️ El alta va a mano y no por asignación masiva: `numero` y
                            // `nombre_mostrado` los escribe PostgreSQL —ver
                            // `LeeLoQueEscribeLaBase`— y el resto de las columnas del
                            // cliente no tiene nada que hacer en este formulario.
                            ->createOptionUsing(function (array $data): int {
                                Gate::authorize('create', Cliente::class);

                                $cliente = new Cliente;
                                $cliente->nombre = (string) $data['nombre'];
                                $cliente->direccion = (string) $data['direccion'];
                                $cliente->telefono = (string) $data['telefono'];
                                $cliente->nombre_empleado = $data['nombre_empleado'] ?? null;
                                $cliente->save();

                                return $cliente->getKey();
                            })
                            // Significa algo para dos roles. Para el resto la columna queda
                            // en null, que es lo que corresponde.
                            ->visible(fn (Get $get): bool => self::necesitaClienteAsignado($get('rol_id')))
                            ->required(fn (Get $get): bool => self::necesitaClienteAsignado($get('rol_id')))
                            ->helperText(fn (Get $get): string => self::esIntegracion($get('rol_id'))
                                ? 'Los pedidos que este tercero cargue por la API se le imputan a este cliente.'
                                : 'Los pedidos que esta cuenta puede ver son los de este comercio.'),
                    ]),

                /*
                | ⚠️ **Sólo para una cuenta de integración**, porque sólo ahí significa algo:
                | el control está en el middleware de `api/clientesapi/*` y no mira a nadie
                | más. Un campo visible en todas las cuentas prometería un control que no
                | existe para las otras.
                */
                Section::make('Desde dónde puede llamar a la API')
                    ->visible(fn (Get $get): bool => self::esIntegracion($get('rol_id')))
                    ->components([
                        Textarea::make('ips_api_permitidas')
                            ->label('IP autorizadas')
                            ->rows(4)
                            // ⚠️ La columna es un arreglo y el campo es texto, así que la
                            // conversión va en los dos sentidos y en un solo lugar: ver
                            // `IpsPermitidas`. `null` al deshidratar es «sin lista», que es
                            // lo que el CHECK de la columna exige.
                            ->formatStateUsing(fn (mixed $state): ?string => IpsPermitidas::comoTexto(
                                is_array($state) ? array_values(array_map(strval(...), $state)) : null,
                            ))
                            ->dehydrateStateUsing(fn (?string $state): ?array => IpsPermitidas::normalizar($state))
                            ->helperText('Una por línea. Vacío significa que se acepta desde cualquier lado, '
                                .'que es como viene. Se puede poner un rango: 181.10.20.0/24.')
                            /*
                            | ⚠️ **Se valida línea por línea y con mensaje propio.** No hay
                            | regla `ip` que acepte CIDR, y aceptar una línea que la
                            | comparación no entiende es cargar una lista que parece puesta y
                            | no autoriza a nadie: la cuenta queda afuera de su propia API.
                            */
                            ->rule(function (): Closure {
                                return function (string $atributo, mixed $valor, Closure $falla): void {
                                    $lineas = IpsPermitidas::normalizar(is_string($valor) ? $valor : null) ?? [];

                                    if (count($lineas) > IpsPermitidas::MAXIMO) {
                                        $falla('Entran hasta '.IpsPermitidas::MAXIMO.' direcciones. '
                                            .'Si hacen falta más, conviene un rango.');

                                        return;
                                    }

                                    foreach ($lineas as $linea) {
                                        if (! IpsPermitidas::esValida($linea)) {
                                            $falla('«'.$linea.'» no es una IP ni un rango: se espera '
                                                .'181.10.20.30 o 181.10.20.0/24.');

                                            return;
                                        }
                                    }
                                };
                            }),
                    ]),

                Section::make('Bloqueo')
                    ->columns(2)
                    ->collapsed(fn (?User $record): bool => ! $record?->estaBloqueado())
                    ->components([
                        Select::make('bloqueado')
                            ->label('Motivo')
                            // Un catálogo cerrado y no texto libre: en el sistema viejo el
                            // motivo se escribía a mano y entraba cualquier cosa. Ver
                            // PANEL-12.
                            ->options(fn (): array => MotivoBloqueo::query()
                                ->pluck('descripcion', 'codigo')
                                ->all())
                            ->native(false)
                            ->placeholder('Sin bloquear')
                            ->live(),

                        Textarea::make('bloqueado_mensaje')
                            ->label('Qué se le muestra')
                            ->rows(2)
                            ->maxLength(255)
                            ->visible(fn (Get $get): bool => filled($get('bloqueado')))
                            ->helperText('Lo lee la persona cuando intenta entrar.'),
                    ]),

                Section::make('Cómo se ve')
                    ->columns(3)
                    ->collapsed()
                    ->components([
                        TextInput::make('iniciales')
                            ->label('Iniciales')
                            ->maxLength(2)
                            ->helperText('Dos letras, para el avatar.'),

                        ColorPicker::make('color')
                            ->label('Color'),

                        DateTimePicker::make('email_verified_at')
                            ->label('Email verificado el')
                            ->seconds(false)
                            // ⚠️ Hoy no decide nada: `User` no implementa MustVerifyEmail,
                            // así que el middleware `verified` no mira esta columna. Se
                            // edita igual porque el dato es real y el día que se encienda
                            // va a hacer falta poder arreglarlo a mano.
                            ->helperText('Hoy la aplicación no exige verificación.'),
                    ]),
            ]);
    }

    /**
     * Si el rol elegido exige tener un cliente atado.
     *
     * ⚠️ La lista vive en `Rol::NECESITAN_CLIENTE`, que es la que lee también el validador
     * del panel y la que arma el formulario de /panel. Acá estaba bien y allá estaba corta,
     * y eso dejó el alta de una integración sin guardar y sin error. Ver el docblock de la
     * constante.
     */
    protected static function necesitaClienteAsignado(mixed $rolId): bool
    {
        return in_array(self::rol($rolId), Rol::NECESITAN_CLIENTE, true);
    }

    /** Si el rol elegido es el de una integración de terceros. */
    protected static function esIntegracion(mixed $rolId): bool
    {
        return self::rol($rolId) === Rol::CLIENTE_API;
    }

    protected static function rol(mixed $rolId): ?string
    {
        if (blank($rolId)) {
            return null;
        }

        $rol = Rol::query()->whereKey($rolId)->value('rol');

        return is_string($rol) ? $rol : null;
    }
}
