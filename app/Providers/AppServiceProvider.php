<?php

namespace App\Providers;

use App\Models\PersonalAccessToken;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /** Los 120 del sistema viejo: `throttle.user:120,1` en su Kernel. */
    public const PEDIDOS_POR_MINUTO = 120;

    /** Cuántas ubicaciones por minuto, que tienen su propio balde. */
    public const UBICACIONES_POR_MINUTO = 10;

    /**
     * Cuántos reportes de error por minuto, que también tienen el suyo.
     *
     * Treinta es holgado para una app sana —reporta cuando algo falla, no a intervalo— y
     * acota al teléfono que entró en un bucle. El porqué de que tenga balde propio es el
     * mismo que el de la ubicación y está abajo.
     */
    public const REPORTES_DE_ERROR_POR_MINUTO = 30;

    /**
     * Cuántas consultas por minuto puede hacer una integración, en su propio balde.
     *
     * Sesenta es una por segundo, holgado para quien sigue sus pedidos: un tercero con
     * treinta pedidos en la calle preguntando por todos cada treinta segundos usa sesenta. Y
     * acota al que escribió un bucle, que es de quien hay que defenderse.
     */
    public const CONSULTAS_DE_LA_API_POR_MINUTO = 60;

    /** Las rutas de lectura de la API de integración, que comparten ese balde. */
    public const CONSULTAS_DE_LA_API = [
        'api.cliente-api.v1.pedidos.show',
        'api.cliente-api.v1.pedidos.por-referencia',
    ];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureApiTokens();
        $this->configureSchema();
        $this->configureRateLimiting();
    }

    /**
     * Cuántos pedidos por minuto aguanta la API, y cuántas ubicaciones.
     *
     * ⚠️ **Los 120 generales no alcanzaban, y el problema no era el número.** El 17 y el 18
     * de noviembre un solo teléfono —móvil 1716, un Android 12— mandó hasta **817
     * ubicaciones en un minuto**: 3.179 rechazos en 19 horas. El tope cuenta por cuenta, así
     * que ningún otro cadete se vio afectado, pero ese cadete **se comía su propio
     * presupuesto con ubicaciones** y después le rebotaban las cosas que importan:
     * `getcadete` 25 veces y `pedidos` 23. No podía ver ni aceptar un pedido por culpa de su
     * propio GPS.
     *
     * ⚠️ **Por eso la ubicación tiene su propio balde.** Cuando se llena, el pedido se cae
     * antes de tocar el balde general, así que el teléfono roto se queda sin mandar
     * ubicaciones y conserva intactos sus 120 para trabajar. Esto depende de un detalle del
     * middleware: `ThrottleRequests::handleRequest()` comprueba **todos** los límites en un
     * primer recorrido y recién después suma en un segundo, así que basta con devolver los
     * dos límites para que el excedido corte sin incrementar al otro.
     *
     * ⚠️ Diez por minuto es generoso para un cliente sano: la app manda cada 50 metros con
     * un freno de 15 segundos, o sea unas cuatro por minuto como techo.
     *
     * ⚠️ **El reporte de errores tiene balde propio por lo mismo.** Una app que entró en un
     * bucle de errores reporta a la velocidad del bucle, y es justo cuando esa persona más
     * necesita sus 120 para seguir trabajando. Además es una ruta pública que escribe: sin
     * un tope aparte, cualquiera llena `error_logs` desde afuera sin tocar nada más.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('api', function (Request $peticion): array {
            // Por cuenta cuando hay token, y por IP cuando no: las rutas públicas —login,
            // postulación, el reseteo y el reporte de errores— entran sin cuenta, y una de
            // ellas acepta cuatro imágenes de hasta 4 MB.
            $quien = $peticion->user()?->getAuthIdentifier() ?? $peticion->ip();

            $limites = [];

            if ($peticion->routeIs('api.cadete-app.v1.ubicacion')) {
                $limites[] = Limit::perMinute(self::UBICACIONES_POR_MINUTO)
                    ->by('ubicacion|'.$quien);
            }

            if ($peticion->routeIs('api.errors.store')) {
                $limites[] = Limit::perMinute(self::REPORTES_DE_ERROR_POR_MINUTO)
                    ->by('errores|'.$quien);
            }

            /*
            | Las consultas de la integración, en un balde propio Y SIN el general.
            |
            | ⚠️ **Es la única ruta que no suma al balde de 120, y es a propósito.** Un
            | tercero que sigue sus pedidos consulta mucho más de lo que da de alta, así que
            | con el balde compartido sesenta consultas se comen la mitad del presupuesto con
            | el que tiene que poder seguir cargando pedidos. La promesa que hace falta es
            | «ninguna cantidad de consultas te impide dar de alta», y eso sólo se cumple si
            | la lectura no toca el balde del alta. Igual queda acotada: sesenta por minuto es
            | un tope, no una barra libre.
            |
            | ⚠️ **Y por eso es un `return` temprano y no un límite más.** Agregarlo a la
            | lista dejaría los dos, que es lo que hace la ubicación: ahí el balde propio
            | protege del caso desbocado —817 en un minuto— pero sus diez siguen descontando
            | de los 120. Con diez eso es ruido; con sesenta sería la mitad. La ubicación se
            | deja como está: es de la app del cadete y otra tarjeta.
            */
            if ($peticion->routeIs(self::CONSULTAS_DE_LA_API)) {
                return [
                    Limit::perMinute(self::CONSULTAS_DE_LA_API_POR_MINUTO)
                        ->by('consultas-api|'.$quien),
                ];
            }

            $limites[] = Limit::perMinute(self::PEDIDOS_POR_MINUTO)->by('api|'.$quien);

            return $limites;
        });
    }

    /**
     * Keep PostgreSQL's microsecond precision on dates and times, as ESQUEMA.sql
     * defines them. Laravel defaults to whole seconds, and a TIMESTAMPTZ(0)
     * column rounds the milliseconds of the migrated MongoDB dates: 23:59:59.6
     * on the last day of a month would move to the next month.
     */
    protected function configureSchema(): void
    {
        Schema::defaultTimePrecision(null);
    }

    /**
     * Make API tokens expire by inactivity. See config/sanctum.php.
     */
    protected function configureApiTokens(): void
    {
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        /*
        | La contraseña mínima de todo el sistema: ocho caracteres cualesquiera, y que no
        | aparezca en filtraciones conocidas.
        |
        | Hasta el 2026-12-02 esto pedía doce caracteres con mayúscula, minúscula, número y
        | símbolo. Se bajó a propósito: las reglas de composición empujan a la gente a la
        | misma docena de formas previsibles —«Mensajes2026!»— y a anotar la contraseña,
        | que es exactamente lo que no se quiere de la cuenta que entra al panel. La
        | recomendación del NIST (SP 800-63B) es la de acá: largo mínimo bajo y lista
        | negra, en lugar de composición obligatoria.
        |
        | ⚠️ `uncompromised()` SÓLO en producción, y no por comodidad: consulta el servicio
        | de Have I Been Pwned por los primeros cinco caracteres del SHA-1 —k-anonymity: la
        | contraseña no sale de acá—, y eso es una llamada HTTP dentro de una validación.
        | En la suite haría que cada test que guarda una contraseña saliera a internet, con
        | lo que la suite dejaría de poder correr sin red y pasaría a fallar por cosas que
        | no son el código. El largo mínimo sí vale en todos los entornos, así que un test
        | que mande una contraseña de siete caracteres falla igual que producción.
        |
        | Si el servicio no contesta, la regla deja pasar la contraseña: así lo hace
        | `NotPwnedVerifier` de Laravel. Es lo correcto para un control de este tipo —no se
        | bloquea un alta porque un tercero esté caído—, pero vale saberlo.
        */
        Password::defaults(fn (): Password => app()->isProduction()
            ? Password::min(8)->uncompromised()
            : Password::min(8),
        );
    }
}
