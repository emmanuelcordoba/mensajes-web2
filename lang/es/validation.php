<?php

/*
| Los mensajes de validación, completos.
|
| ⚠️ **Laravel no trae los idiomas adentro.** Una clave que no esté en este archivo no
| falla: cae al idioma de respaldo —`APP_FALLBACK_LOCALE=en`— y la pantalla contesta «The
| name field is required.» en medio de un panel en castellano. Por eso el archivo está
| completo y no sólo con las reglas que hoy se usan: la próxima regla que alguien agregue
| en un `FormRequest` ya tiene su mensaje acá, y no hace falta acordarse de venir.
|
| La convención es una sola, y conviene no romperla:
|
| - El mensaje arranca con `:Attribute` —con mayúscula, que Laravel resuelve solo— y el
|   nombre del campo trae su artículo desde `attributes`: «el email», «la contraseña».
|   Así «:Attribute tiene que ser texto.» sale «El email tiene que ser texto.».
| - `required` es la excepción y va en minúscula a propósito: «Hace falta completar el
|   email.». Ese texto lo afirma `tests/Feature/Auth/AuthenticationTest.php`, así que
|   cambiarlo rompe un test, que es justo lo que se quiere de un texto que alguien lee.
| - Un campo sin entrada en `attributes` sale con su nombre crudo —«rol_id»—, que es
|   legible pero feo. Agregar el campo ahí es una línea.
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Las reglas
    |--------------------------------------------------------------------------
    */

    'accepted' => 'Hay que aceptar :attribute.',
    'accepted_if' => 'Hay que aceptar :attribute cuando :other es :value.',
    'active_url' => ':Attribute no es una URL válida.',
    'after' => ':Attribute tiene que ser una fecha posterior a :date.',
    'after_or_equal' => ':Attribute tiene que ser una fecha igual o posterior a :date.',
    'alpha' => ':Attribute sólo puede tener letras.',
    'alpha_dash' => ':Attribute sólo puede tener letras, números, guiones y guiones bajos.',
    'alpha_num' => ':Attribute sólo puede tener letras y números.',
    'any_of' => ':Attribute no es válido.',
    'array' => ':Attribute tiene que ser una lista.',
    'array_keys' => ':Attribute tiene que tener las claves: :values.',
    'ascii' => ':Attribute sólo puede tener caracteres y símbolos de un byte.',
    'before' => ':Attribute tiene que ser una fecha anterior a :date.',
    'before_or_equal' => ':Attribute tiene que ser una fecha igual o anterior a :date.',
    'between' => [
        'array' => ':Attribute tiene que tener entre :min y :max elementos.',
        'file' => ':Attribute tiene que pesar entre :min y :max kilobytes.',
        'numeric' => ':Attribute tiene que estar entre :min y :max.',
        'string' => ':Attribute tiene que tener entre :min y :max caracteres.',
    ],
    'boolean' => ':Attribute tiene que ser sí o no.',
    'can' => ':Attribute tiene un valor que no está permitido.',
    'confirmed' => ':Attribute no coincide con la repetición.',
    'contains' => 'A :attribute le falta un valor obligatorio.',
    'current_password' => 'La contraseña no es correcta.',
    'date' => ':Attribute no es una fecha válida.',
    'date_equals' => ':Attribute tiene que ser una fecha igual a :date.',
    'date_format' => ':Attribute no tiene el formato :format.',
    'decimal' => ':Attribute tiene que tener :decimal decimales.',
    'declined' => 'Hay que rechazar :attribute.',
    'declined_if' => 'Hay que rechazar :attribute cuando :other es :value.',
    'different' => ':Attribute y :other tienen que ser distintos.',
    'digits' => ':Attribute tiene que tener :digits dígitos.',
    'digits_between' => ':Attribute tiene que tener entre :min y :max dígitos.',
    'dimensions' => ':Attribute tiene una medida de imagen que no se acepta.',
    'distinct' => ':Attribute tiene un valor repetido.',
    'doesnt_contain' => ':Attribute no puede contener ninguno de estos valores: :values.',
    'doesnt_end_with' => ':Attribute no puede terminar con ninguno de estos valores: :values.',
    'doesnt_start_with' => ':Attribute no puede empezar con ninguno de estos valores: :values.',
    'email' => 'Eso no parece un email.',
    'encoding' => ':Attribute tiene que estar codificado en :encoding.',
    'ends_with' => ':Attribute tiene que terminar con uno de estos valores: :values.',
    'enum' => ':Attribute no es una opción válida.',
    'exists' => ':Attribute no es una opción válida.',
    'extensions' => ':Attribute tiene que tener una de estas extensiones: :values.',
    'file' => ':Attribute tiene que ser un archivo.',
    'filled' => 'Hace falta completar :attribute.',
    'gt' => [
        'array' => ':Attribute tiene que tener más de :value elementos.',
        'file' => ':Attribute tiene que pesar más de :value kilobytes.',
        'numeric' => ':Attribute tiene que ser mayor que :value.',
        'string' => ':Attribute tiene que tener más de :value caracteres.',
    ],
    'gte' => [
        'array' => ':Attribute tiene que tener :value elementos o más.',
        'file' => ':Attribute tiene que pesar :value kilobytes o más.',
        'numeric' => ':Attribute tiene que ser mayor o igual que :value.',
        'string' => ':Attribute tiene que tener :value caracteres o más.',
    ],
    'hex_color' => ':Attribute tiene que ser un color hexadecimal válido.',
    'image' => ':Attribute tiene que ser una imagen.',
    'in' => ':Attribute no es una opción válida.',
    'in_array' => ':Attribute no está entre los valores de :other.',
    'in_array_keys' => ':Attribute tiene que tener al menos una de estas claves: :values.',
    'integer' => ':Attribute tiene que ser un número entero.',
    'ip' => ':Attribute tiene que ser una dirección IP válida.',
    'ipv4' => ':Attribute tiene que ser una dirección IPv4 válida.',
    'ipv6' => ':Attribute tiene que ser una dirección IPv6 válida.',
    'json' => ':Attribute tiene que ser un JSON válido.',
    'list' => ':Attribute tiene que ser una lista.',
    'lowercase' => ':Attribute tiene que estar en minúsculas.',
    'lt' => [
        'array' => ':Attribute tiene que tener menos de :value elementos.',
        'file' => ':Attribute tiene que pesar menos de :value kilobytes.',
        'numeric' => ':Attribute tiene que ser menor que :value.',
        'string' => ':Attribute tiene que tener menos de :value caracteres.',
    ],
    'lte' => [
        'array' => ':Attribute no puede tener más de :value elementos.',
        'file' => ':Attribute tiene que pesar :value kilobytes o menos.',
        'numeric' => ':Attribute tiene que ser menor o igual que :value.',
        'string' => ':Attribute tiene que tener :value caracteres o menos.',
    ],
    'mac_address' => ':Attribute tiene que ser una dirección MAC válida.',
    'max' => [
        'array' => ':Attribute no puede tener más de :max elementos.',
        'file' => ':Attribute no puede pesar más de :max kilobytes.',
        'numeric' => ':Attribute no puede ser mayor que :max.',
        'string' => ':Attribute no puede tener más de :max caracteres.',
    ],
    'max_digits' => ':Attribute no puede tener más de :max dígitos.',
    'mimes' => ':Attribute tiene que ser un archivo de tipo: :values.',
    'mimetypes' => ':Attribute tiene que ser un archivo de tipo: :values.',
    'min' => [
        'array' => ':Attribute tiene que tener al menos :min elementos.',
        'file' => ':Attribute tiene que pesar al menos :min kilobytes.',
        'numeric' => ':Attribute tiene que ser al menos :min.',
        'string' => ':Attribute tiene que tener al menos :min caracteres.',
    ],
    'min_digits' => ':Attribute tiene que tener al menos :min dígitos.',
    'missing' => ':Attribute no puede venir.',
    'missing_if' => ':Attribute no puede venir cuando :other es :value.',
    'missing_unless' => ':Attribute no puede venir salvo que :other sea :value.',
    'missing_with' => ':Attribute no puede venir cuando está :values.',
    'missing_with_all' => ':Attribute no puede venir cuando están :values.',
    'multiple_of' => ':Attribute tiene que ser múltiplo de :value.',
    'not_in' => ':Attribute no es una opción válida.',
    'not_regex' => ':Attribute tiene un formato que no se acepta.',
    'numeric' => ':Attribute tiene que ser un número.',
    'password' => [
        'letters' => ':Attribute tiene que tener al menos una letra.',
        'mixed' => ':Attribute tiene que tener al menos una mayúscula y una minúscula.',
        'numbers' => ':Attribute tiene que tener al menos un número.',
        'symbols' => ':Attribute tiene que tener al menos un símbolo.',
        // ⚠️ Este mensaje lo lee alguien que eligió una contraseña correcta en largo y en
        // forma, así que tiene que decir por qué se la rechaza o parece una falla del
        // sistema. La regla es `uncompromised()`: ver App\Providers\AppServiceProvider.
        'uncompromised' => 'Esa contraseña apareció en filtraciones conocidas. Elegí otra.',
    ],
    'present' => 'Hace falta que venga :attribute.',
    'present_if' => 'Hace falta que venga :attribute cuando :other es :value.',
    'present_unless' => 'Hace falta que venga :attribute salvo que :other sea :value.',
    'present_with' => 'Hace falta que venga :attribute cuando está :values.',
    'present_with_all' => 'Hace falta que venga :attribute cuando están :values.',
    'prohibited' => ':Attribute no se completa acá.',
    'prohibited_if' => ':Attribute no se completa cuando :other es :value.',
    'prohibited_if_accepted' => ':Attribute no se completa cuando se acepta :other.',
    'prohibited_if_declined' => ':Attribute no se completa cuando se rechaza :other.',
    'prohibited_unless' => ':Attribute no se completa salvo que :other esté entre :values.',
    'prohibits' => ':Attribute no deja que venga :other.',
    'regex' => ':Attribute tiene un formato que no se acepta.',
    'required' => 'Hace falta completar :attribute.',
    'required_array_keys' => 'A :attribute le faltan las claves: :values.',
    'required_if' => 'Hace falta completar :attribute cuando :other es :value.',
    'required_if_accepted' => 'Hace falta completar :attribute cuando se acepta :other.',
    'required_if_declined' => 'Hace falta completar :attribute cuando se rechaza :other.',
    'required_unless' => 'Hace falta completar :attribute salvo que :other esté entre :values.',
    'required_with' => 'Hace falta completar :attribute cuando está :values.',
    'required_with_all' => 'Hace falta completar :attribute cuando están :values.',
    'required_without' => 'Hace falta completar :attribute cuando no está :values.',
    'required_without_all' => 'Hace falta completar :attribute cuando no está ninguno de :values.',
    'same' => ':Attribute y :other tienen que coincidir.',
    'size' => [
        'array' => ':Attribute tiene que tener :size elementos.',
        'file' => ':Attribute tiene que pesar :size kilobytes.',
        'numeric' => ':Attribute tiene que ser :size.',
        'string' => ':Attribute tiene que tener :size caracteres.',
    ],
    'starts_with' => ':Attribute tiene que empezar con uno de estos valores: :values.',
    'string' => ':Attribute tiene que ser texto.',
    'timezone' => ':Attribute tiene que ser una zona horaria válida.',
    'ulid' => ':Attribute tiene que ser un ULID válido.',
    'unique' => ':Attribute ya está en uso.',
    'uploaded' => 'No se pudo subir :attribute.',
    'uppercase' => ':Attribute tiene que estar en mayúsculas.',
    'url' => ':Attribute tiene que ser una URL válida.',
    'uuid' => ':Attribute tiene que ser un UUID válido.',

    /*
    |--------------------------------------------------------------------------
    | Mensajes por campo
    |--------------------------------------------------------------------------
    |
    | `campo.regla` para cuando el mensaje general no alcanza. Está vacío a propósito: un
    | mensaje puntual conviene escribirlo en el `FormRequest` que lo necesita, con
    | `messages()`, donde se lee al lado de la regla. Esto es para los que valgan en todo
    | el sistema.
    */

    'custom' => [],

    /*
    |--------------------------------------------------------------------------
    | Los nombres de los campos
    |--------------------------------------------------------------------------
    |
    | Con artículo, porque los mensajes de arriba lo necesitan. Sin esto el nombre sale
    | crudo: «Hace falta completar cliente_asignado_id.».
    |
    | ⚠️ Un `FormRequest` puede tapar cualquiera de éstos con su propio `attributes()`, y
    | varios lo hacen. Esto es el valor por omisión para todo el sistema, no la última
    | palabra: ver por ejemplo GuardarUsuarioRequest, donde `cliente_asignado_id` es «el
    | cliente» y no «el comercio» porque el mismo campo significa dos cosas distintas
    | según el rol.
    */

    'attributes' => [
        'apellido' => 'el apellido',
        'calle' => 'la calle',
        'celular' => 'el celular',
        'cliente_asignado_id' => 'el cliente asignado',
        'cliente_id' => 'el cliente',
        'codigo' => 'el código',
        'color' => 'el color',
        'current_password' => 'la contraseña actual',
        'departamento' => 'el departamento',
        'direccion' => 'la dirección',
        'dni' => 'el DNI',
        'email' => 'el email',
        'fecha' => 'la fecha',
        'iniciales' => 'las iniciales',
        'latitud' => 'la latitud',
        'longitud' => 'la longitud',
        'name' => 'el nombre',
        'nombre' => 'el nombre',
        'nombre_mostrado' => 'el nombre',
        'numero' => 'el número',
        'observaciones' => 'las observaciones',
        'password' => 'la contraseña',
        'password_confirmation' => 'la repetición de la contraseña',
        'pedido_id' => 'el pedido',
        'piso' => 'el piso',
        'rol_id' => 'el rol',
        'telefono' => 'el teléfono',
        'tipo' => 'el tipo',
        'token' => 'el enlace',
    ],

];
