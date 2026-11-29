<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Desde qué IP se acepta la credencial de una cuenta de integración.
 *
 * ⚠️ **Nace vacía en todas las filas, y eso significa «desde cualquier lado»**: es el
 * comportamiento de siempre, así que esta migración no cambia nada para nadie hasta que
 * alguien cargue una lista desde el panel. El por qué del control está en
 * `App\Support\IpsPermitidas`; de dónde se lee la IP, en `App\Support\IpDeQuienLlama`.
 *
 * ⚠️ **Va en `users` y no en `personal_access_tokens`**, aunque el token sea lo que se
 * filtra: el dato es «desde dónde sale ESTE tercero», que no cambia porque se le rote la
 * credencial. Puesto en el token habría que volver a cargarlo en cada rotación, que es
 * exactamente el momento en el que uno está apurado porque algo se filtró.
 *
 * ⚠️ **`jsonb` y no una tabla aparte.** Son unas pocas líneas de texto que sólo se leen
 * completas, junto con la cuenta, y nunca se consultan por una IP suelta: una tabla con su
 * clave foránea sería una fila más por línea sin que nada la necesite. Y no `json` a secas,
 * porque `jsonb` es el que valida la forma al escribir.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $tabla): void {
            $tabla->jsonb('ips_api_permitidas')->nullable()->after('cliente_asignado_id');
        });

        /*
        | ⚠️ **Una sola forma de decir «sin lista», y es NULL.** Sin esto entrarían `[]`, `{}`
        | y `"181.10.20.30"` —`jsonb` acepta cualquier JSON válido—, y entonces el código
        | tendría que preguntar por las cuatro. Con el CHECK, lo único que puede haber en la
        | columna es NULL o un arreglo con al menos un elemento, así que `=== null` y `=== []`
        | no pueden discrepar: ver `IpsPermitidas::normalizar()`, que es la otra mitad.
        */
        DB::statement(
            'ALTER TABLE users ADD CONSTRAINT users_ips_api_permitidas_check CHECK ('
            .'ips_api_permitidas IS NULL OR ('
            ."jsonb_typeof(ips_api_permitidas) = 'array' AND jsonb_array_length(ips_api_permitidas) > 0"
            .'))'
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_ips_api_permitidas_check');

        Schema::table('users', function (Blueprint $tabla): void {
            $tabla->dropColumn('ips_api_permitidas');
        });
    }
};
