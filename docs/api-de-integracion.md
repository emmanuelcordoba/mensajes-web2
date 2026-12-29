# API de integración — Mensajes Cadetería

Documento para quien integra su sistema con el nuestro. Con esta API se puede **cotizar un
viaje**, **dar de alta un pedido** y **consultar su estado**.

Última revisión: 2026-12-18.

---

## 1. Antes de empezar

|                                |                                                  |
| ------------------------------ | ------------------------------------------------ |
| **Base**                       | `https://mensajescadeteria.com/api/clientesapi/` |
| **Formato**                    | JSON en la petición y en la respuesta            |
| **Cabecera obligatoria**       | `Content-Type: application/json`                 |
| **Autenticación**              | `Authorization: Bearer <credencial>`             |
| **Zona horaria de las fechas** | `America/Argentina/Tucuman`                      |

> ⚠️ **Mandá siempre `Content-Type: application/json`.** Sin esa cabecera el cuerpo llega vacío
> y la respuesta es esto, que es desconcertante porque las direcciones **sí** las mandaste:
>
> ```json
> {
>     "error": {
>         "direccion_origen": [
>             "Falta la dirección de origen: mandá direccion_origen y localidad_origen, o origen_lat y origen_lng."
>         ]
>     },
>     "code": 422
> }
> ```
>
> Un `multipart/form-data` también funciona, pero el camino probado es JSON.

> ⚠️ **El prefijo viejo `/api/usersapi/` ya no es éste.** Si lo encontrás en un correo, en una
> prueba vieja o en documentación anterior, es la versión anterior del sistema, que todavía
> responde en esa dirección. **Los endpoints de este documento son los de
> `/api/clientesapi/`.** Si recibís un 404 donde esperabas una respuesta, lo primero que hay
> que mirar es el prefijo.

---

## 2. Autenticación

La cadetería te entrega una **credencial** de la forma `123|abcdef...`. Va en cada petición:

```
Authorization: Bearer 123|abcdef...
```

### Lo que tenés que saber de la credencial

- **Se ve una sola vez.** De nuestro lado queda sólo un hash: no la podemos volver a leer ni
  decirte cuál era. Si la perdés, la cadetería te emite otra.
- **Emitir una nueva anula la anterior.** No conviven dos credenciales con el mismo nombre: en
  el momento en que te emiten una de reemplazo, la vieja deja de funcionar y tu sistema
  empieza a recibir 401. Coordiná el cambio.
- ⚠️ **Muere por inactividad a los 180 días.** Cada petición corre ese vencimiento hacia
  adelante, así que una integración en uso no se cae nunca. Pero una que estuvo seis meses sin
  llamar **deja de funcionar**, y recuperarla es manual: hay que pedirle a la cadetería que
  emita otra. Si tu integración es estacional, tenelo en cuenta.
- **Tiene permisos.** Cada credencial se emite con uno o más de estos tres, y una petición a un
  endpoint cuyo permiso no tenés contesta **403** diciendo cuál le falta:

| Permiso           | Para qué                           |
| ----------------- | ---------------------------------- |
| `pedidos:cotizar` | Cotizar un viaje                   |
| `pedidos:crear`   | Dar de alta un pedido              |
| `pedidos:leer`    | Consultar el estado de tus pedidos |

### Desde qué IP se acepta tu credencial

Por omisión, **desde cualquiera**: si no pediste nada, no hay nada que hacer acá.

Pero la credencial es un token de vida larga, así que podés pedirle a la cadetería que la
acepte **sólo desde las IP de salida de tu sistema**. Es la forma más barata de que un token
filtrado no sirva: desde otro lugar no entra.

- Se cargan hasta **20 direcciones** por cuenta, y se puede dar un **rango CIDR**
  (`181.10.20.0/24`) en lugar de enumerarlas.
- Una petición desde una IP que no está en la lista recibe **403**, y el mensaje te dice
  **cuál es tu IP** para que puedas compararla con la que entregaste.
- ⚠️ **Es un 403 y no un 401, y la diferencia importa:** tu credencial está bien. No la
  regeneres —no arregla nada y encima anula la que tenés—; avisale a la cadetería la IP nueva.

⚠️ **Si tu sistema sale desde IP que cambian** —muchos proveedores en la nube rotan las
salidas— **no pidas esto.** La lista sería o inmanejable o un rango tan ancho que no acota
nada, y el primer despliegue que te mueva de salida te corta la integración. En ese caso lo
que corresponde es dejar la lista vacía y cuidar la credencial.

---

## 3. El área de cobertura

Sólo se aceptan direcciones en la **provincia de Tucumán** y en una de estas cinco localidades:

- San Miguel de Tucumán
- Yerba Buena
- Tafí Viejo
- Banda del Río Salí
- Alderetes

⚠️ **La localidad se compara como texto exacto, con tilde.** `"San Miguel de Tucuman"` sin
tilde es un valor inválido y recibís un 422 con la lista. Copiala de acá tal cual.

---

## 4. Cómo se nombra cada extremo del viaje

Un viaje tiene dos extremos, **origen** y **destino**, y cada uno se puede mandar **de dos
formas**:

**Por texto** — la normal:

```json
"direccion_origen": "San Luis 514",
"localidad_origen": "San Miguel de Tucumán"
```

**Por coordenadas** — si ya las tenés resueltas y querés evitar que el servidor adivine:

```json
"origen_lat": -26.8241,
"origen_lng": -65.2226
```

Reglas:

- Hace falta **una de las dos** formas por extremo. Si no mandás ninguna, 422.
- Si mandás `direccion_X`, la `localidad_X` es **obligatoria**. Sin ella no se puede
  desambiguar: «San Martín 500» existe en las cinco localidades cubiertas.
- Las dos coordenadas se exigen entre sí: una latitud sin longitud no es nada.
- ⚠️ **Si mandás las dos formas, mandan las coordenadas.** Son inequívocas.
- Con coordenadas igual resolvemos la dirección contra el mapa, porque la cobertura se valida
  por provincia y localidad y eso no se deduce de un par de números.

### ⚠️ `origen` y `destino` son PERSONAS, no direcciones

Es el punto que más confunde, así que vale repetirlo:

| Campo               | Qué es                                                        |
| ------------------- | ------------------------------------------------------------- |
| `origen`            | **De quién** sale el envío. Un nombre: «Panadería La Esquina» |
| `destino`           | **Quién** lo recibe. Un nombre: «Ana Gómez»                   |
| `direccion_origen`  | La calle y altura de donde se retira                          |
| `direccion_destino` | La calle y altura de donde se entrega                         |

---

## 5. `POST pedidos/cotizar` — cuánto sale un viaje

Permiso: `pedidos:cotizar`. **No crea nada**, así que se puede llamar las veces que haga falta.

### Petición

```json
{
    "direccion_origen": "San Luis 514",
    "localidad_origen": "San Miguel de Tucumán",
    "direccion_destino": "Muñecas 500",
    "localidad_destino": "San Miguel de Tucumán",
    "retorno_origen": false,
    "envia_dinero_monto": 50000
}
```

| Campo                        | Tipo     | Obligatorio             | Notas                                                       |
| ---------------------------- | -------- | ----------------------- | ----------------------------------------------------------- |
| `direccion_origen`           | texto    | ver §4                  | Hasta 232 caracteres                                        |
| `localidad_origen`           | texto    | con `direccion_origen`  | De la lista de §3                                           |
| `origen_lat`, `origen_lng`   | número   | ver §4                  | Entre -90/90 y -180/180                                     |
| `direccion_destino`          | texto    | ver §4                  |                                                             |
| `localidad_destino`          | texto    | con `direccion_destino` |                                                             |
| `destino_lat`, `destino_lng` | número   | ver §4                  |                                                             |
| `retorno_origen`             | booleano | no                      | Si el cadete vuelve al punto de partida. **Sube el precio** |
| `envia_dinero_monto`         | número   | no                      | Plata que el cadete lleva en mano. **Sube el precio**       |

### Respuesta `200`

```json
{
    "ok": true,
    "costo": "3000",
    "distancia": 2445,
    "tiempo_de_demora": "30 a 45 minutos"
}
```

| Campo              | Notas                                                                                                                     |
| ------------------ | ------------------------------------------------------------------------------------------------------------------------- |
| `costo`            | **Texto, no número.** Son pesos con hasta dos decimales; viaja como cadena para que no se pierdan centavos al convertir   |
| `distancia`        | Metros, medidos manejando                                                                                                 |
| `tiempo_de_demora` | Texto libre que configura la cadetería. **Hoy viene `null`**, porque no está cargado: no supongas que va a haber un texto |

---

## 6. `POST pedidos` — dar de alta el pedido

Permiso: `pedidos:crear`. Cotiza y crea en una sola llamada.

### Petición

```json
{
    "direccion_origen": "San Luis 514",
    "localidad_origen": "San Miguel de Tucumán",
    "direccion_destino": "Muñecas 500",
    "localidad_destino": "San Miguel de Tucumán",
    "origen": "Panadería La Esquina",
    "destino": "Ana Gómez",
    "destino_telefono": "3815551234",
    "aclaracion_adicional": "Timbre 3, preguntar por Ana",
    "retorno_origen": false,
    "envia_dinero_monto": 50000,
    "tipo_paquete": "Documentos",
    "peso_paquete": "Hasta 10 kg",
    "valor_declarado": 85000,
    "gastronomia": false,
    "referencia_externa": "ORD-7781"
}
```

Además de los campos de §5:

| Campo                  | Tipo     | Obligatorio | Notas                                                                                   |
| ---------------------- | -------- | ----------- | --------------------------------------------------------------------------------------- |
| `origen`               | texto    | **sí**      | De quién sale el envío. Hasta 255                                                       |
| `destino`              | texto    | **sí**      | Quién lo recibe. Hasta 255                                                              |
| `destino_telefono`     | texto    | no          | Hasta 20 caracteres                                                                     |
| `aclaracion_adicional` | texto    | no          | Hasta 1000. Lo lee el cadete                                                            |
| `tipo_paquete`         | texto    | no          | **Lista cerrada**, ver abajo                                                            |
| `peso_paquete`         | texto    | no          | **Lista cerrada**, ver abajo                                                            |
| `valor_declarado`      | número   | no          | Hasta 9.999.999.999,99                                                                  |
| `gastronomia`          | booleano | no          | Marca el pedido como gastronómico. Hoy sólo se muestra en el panel: no cambia el precio |
| `referencia_externa`   | texto    | no          | **Muy recomendado**, ver §8                                                             |

### Las dos listas cerradas

`tipo_paquete` acepta exactamente uno de estos cuatro, **con tildes y mayúsculas tal cual**:

- `Documentos`
- `Cajas`
- `Productos frágiles`
- `Electrónica`

`peso_paquete`, uno de estos dos:

- `Hasta 10 kg`
- `Entre 10 y 20 kg`

Un valor fuera de la lista es un 422 cuyo mensaje enumera los aceptados. `documentos` en
minúscula **no** es válido.

### Topes de los montos

`envia_dinero_monto` y `valor_declarado` llegan hasta **9.999.999.999,99**. Un peso más es un
422 que dice el máximo. No es un límite arbitrario: es lo que entra en la columna donde se
guarda.

### Respuesta `200`

```json
{
    "ok": true,
    "pedido": {
        "id": 971358,
        "numero": 48213,
        "referencia_externa": "ORD-7781",
        "estado": "Aceptado",
        "origen": "Panadería La Esquina",
        "direccion_origen": "San Luis 514, San Miguel de Tucumán",
        "destino": "Ana Gómez",
        "direccion_destino": "Muñecas 500, San Miguel de Tucumán",
        "destino_telefono": "3815551234",
        "aclaracion_adicional": "Timbre 3, preguntar por Ana",
        "gastronomia": false,
        "retorno_origen": false,
        "envia_dinero_monto": "50000",
        "tipo_paquete": "Documentos",
        "peso_paquete": "Hasta 10 kg",
        "valor_declarado": "85000",
        "costo": "3450",
        "created_at": "2026-11-28 18:21:34"
    },
    "distancia": 2445
}
```

- **`numero` es el número con el que el pedido se habla por teléfono.** `id` es interno;
  `numero` es el que la oficina y el cadete usan. Guardá los dos.
- ⚠️ **`costo` es el precio real del pedido. Leelo de acá y no asumas el de `cotizar`.** Ver
  §9.
- ⚠️ **`costo` puede venir `null`.** Ver §10.

---

## 7. `GET pedidos/{id}` y `GET pedidos/referencia/{referencia}` — consultar

Permiso: `pedidos:leer`. Devuelven el mismo objeto `pedido` de §6, con `distancia` en `null`.

```
GET /api/clientesapi/pedidos/971358
GET /api/clientesapi/pedidos/referencia/ORD-7781
```

- Por **nuestro** `id`, o por **tu** `referencia_externa` si la mandaste al dar de alta. La
  segunda existe para que no tengas que guardar nuestro id.
- **Son dos rutas separadas a propósito**: una referencia puede ser un número —si numerás tus
  pedidos de a uno, `1` es una referencia válida— y entonces `pedidos/1` sería ambiguo. La
  referencia **siempre** va en `pedidos/referencia/...`.
- Un pedido que no es tuyo, o que no existe, contesta **404** en los dos casos y con el mismo
  cuerpo. No distinguimos uno de otro.
- ⚠️ **`distancia` siempre viene `null` acá**, y no es un error: era un dato de la cotización,
  no del pedido, y no se guarda. Si la necesitás, está en la respuesta del alta o la pedís de
  nuevo con `pedidos/cotizar`, que no crea nada.

### Los estados que puede devolver

⚠️ **Son los valores crudos del servidor, con espacios y en castellano, y ésta es la lista
completa.** No son los agrupados que ve un cliente en la app del teléfono: ésos son el texto de
una pantalla y cambian cuando cambia la pantalla. Compará contra estos.

| Estado        | Qué significa                                                                                   |
| ------------- | ----------------------------------------------------------------------------------------------- |
| `Sin asignar` | Entró pero todavía no tiene precio ni cadete. Ver §10                                           |
| `Aceptado`    | Tiene precio y espera que se le asigne un cadete. **Es como nace un pedido normal de esta API** |
| `Asignado`    | Hay un cadete asignado                                                                          |
| `En curso`    | El cadete lo está haciendo                                                                      |
| `Finalizado`  | Entregado                                                                                       |
| `Cancelado`   | Se canceló. Ver §11                                                                             |
| `Rechazado`   | Se rechazó                                                                                      |

`Cotizado` existe en el sistema pero **no lo vas a ver en un pedido tuyo**: es el estado de un
pedido que espera que un cliente acepte el precio desde la app, y tus pedidos no pasan por ahí.

---

## 8. Que un reintento no te duplique el pedido

⚠️ **Esto es lo más importante de este documento si vas a usar la API en producción.**

El alta hace hasta **tres llamadas al servicio de mapas**, cada una con su espera, así que
**puede tardar unos quince segundos en contestar**. Un cliente HTTP con un timeout de diez
segundos corta y reintenta — y sin más, el reintento crea un segundo pedido: **un cadete sale
dos veces al mismo lugar y se te cobran dos viajes.**

La solución es mandar `referencia_externa`: cómo llamás vos a ese pedido en tu sistema.

- Si das de alta dos veces con la misma referencia, **queda un solo pedido** y la segunda
  llamada te devuelve **200 con el pedido original**, no un error. Tu primera petición puede
  haber llegado perfecto y haberse perdido sólo la respuesta, así que no tenés que distinguir
  los casos: si recibís 200, tu pedido existe y es el que vino en la respuesta.
- Funciona también si los dos intentos salen **a la vez**.
- Es **por cuenta**: otro integrador puede usar la misma referencia sin pisarte.
- Hasta 64 caracteres. Se recortan los espacios de los extremos, así que `" A-1"` y `"A-1"` son
  **la misma** referencia.
- Un número sin comillas también vale: `"referencia_externa": 1`.

> ⚠️ **Una referencia en blanco cuenta como no haber mandado ninguna.** Si mandás
> `"referencia_externa": "   "` o `""`, el pedido se crea **sin protección contra duplicados** y
> la respuesta es un 200 normal: no hay nada en el cuerpo que te avise. Mandá un valor real o
> no mandes el campo.

> ⚠️ **Un pedido cancelado libera su referencia.** Si un pedido tuyo se cancela y después das de
> alta otro con la misma referencia, se crea uno nuevo. Y la consulta por esa referencia deja de
> encontrar el cancelado.

**Recomendación**: usá siempre `referencia_externa`, y que sea el identificador que ese pedido
ya tiene en tu sistema.

---

## 9. El precio lo calcula el servidor, y la cotización no queda reservada

⚠️ **El precio no se recibe nunca.** Si mandás un campo `costo` en el alta, **se ignora**. Las
dos rutas lo calculan con el mismo cálculo, así que el que te mostró `cotizar` es el que te va
a cobrar el alta.

⚠️ **Pero la cotización no se reserva.** El alta vuelve a cotizar, y **el precio que vale es el
que devuelve el alta**. Para que difieran tendría que cambiar la tarifa en los segundos entre
las dos llamadas; si eso pasa, el bueno es el del alta.

**Qué tenés que hacer**: leer `pedido.costo` de la respuesta del alta y guardar **ése**. No
asumas el de `cotizar`.

---

## 10. El alta puede crear el pedido sin precio

Si el servicio de mapas no responde, **el pedido se crea igual**:

- `estado` = `Sin asignar`
- `costo` = `null`

No es un error y no hace falta reintentar: que el proveedor de mapas esté caído no te hace
perder el alta. Una persona de la cadetería le pone el precio desde el panel.

⚠️ **Tu integración tiene que esperar un `costo` en `null`**, y si necesita el precio, tiene que
**consultarlo después** con §7. Es uno de los motivos por los que la consulta existe.

---

## 11. Un pedido tuyo puede aparecer `Cancelado` sin que vos lo canceles

Si la cadetería asoció tu cuenta a un cliente que además usa la app para teléfonos, **desde esa
app se pueden ver y cancelar tus pedidos**. Es la misma empresa con dos canales, así que es
deliberado y no un error.

Para tu integración significa una cosa concreta: **un pedido puede pasar a `Cancelado` sin que
vos hayas pedido nada**, y te enterás cuando consultás su estado. No lo trates como un error de
tu sistema.

---

## 12. Por qué se puede rechazar un viaje

Los rechazos de dirección vienen como **422** y el mensaje dice exactamente qué corregir. Son
seis, y vale distinguirlos porque cada uno se arregla distinto:

| Mensaje                                                              | Qué pasó                                                                                                                               | Qué hacer                                  |
| -------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------ |
| `No se pudo ubicar la dirección de origen` (o de destino)            | El mapa no encontró nada con ese texto                                                                                                 | Revisá la calle y la altura                |
| `La dirección de X es ambigua. Precisala o mandá coordenadas.`       | El mapa devolvió lo más parecido en vez de lo pedido. **No cotizamos sobre eso**: sería poner un precio calculado sobre otra dirección | Agregá precisión, o mandá coordenadas      |
| `La dirección de X está fuera del área de cobertura.`                | Resolvió a una provincia o localidad que no cubrimos                                                                                   | Ver §3                                     |
| `La dirección de X no existe en <localidad>: se encontró en <otra>.` | La dirección existe, pero en otra localidad de las cubiertas que la que declaraste                                                     | Corregí la localidad, o la dirección       |
| `No se encontró una ruta entre las dos direcciones.`                 | Las dos direcciones están bien pero no hay camino manejable entre ellas                                                                | Revisá que los dos puntos sean alcanzables |
| `La localidad de X está fuera del área de cobertura. Localidades: …` | La localidad que mandaste no está en la lista — es validación, antes de tocar el mapa                                                  | Ver §3                                     |

> ⚠️ **El último no gasta una llamada al mapa y los otros sí.** Si mandás una localidad de la
> lista desde el principio, los rechazos que te queden son los que de verdad dependen de la
> dirección.

---

## 13. Códigos de respuesta y formato de los errores

Todos los errores tienen la misma forma:

```json
{ "error": "...", "code": 422 }
```

El `error` es **texto** cuando el problema es uno solo, y un **objeto por campo** cuando es de
validación:

```json
{
    "error": {
        "tipo_paquete": [
            "El tipo de paquete tiene que ser uno de: Documentos, Cajas, Productos frágiles, Electrónica."
        ],
        "localidad_origen": [
            "La localidad de origen está fuera del área de cobertura. Localidades: …"
        ]
    },
    "code": 422
}
```

| Código | Cuándo                                                                                                                                 | Qué hacer                                                                                                       |
| ------ | -------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------- |
| `200`  | Todo bien. También el reenvío idempotente de §8                                                                                        | —                                                                                                               |
| `401`  | Falta la credencial, o no es válida                                                                                                    | Revisá la cabecera. Si funcionaba, puede haber vencido por inactividad o haber sido reemplazada: pedí una nueva |
| `403`  | La credencial no tiene el permiso de ese endpoint —el mensaje dice cuál falta—, **o** llamás desde una IP que no está en tu lista (§2) | Pedí una credencial con ese permiso, o avisá la IP nueva. **No regeneres la credencial**: no es eso             |
| `404`  | Ese pedido no existe, o no es tuyo                                                                                                     | —                                                                                                               |
| `422`  | Validación o rechazo de dirección                                                                                                      | Ver §12. **No reintentar sin cambiar nada**                                                                     |
| `429`  | Te pasaste del tope por minuto                                                                                                         | Esperá lo que diga la cabecera **`Retry-After`** (segundos)                                                     |
| `503`  | **Sólo en `cotizar`**: el servicio de mapas no responde                                                                                | Reintentá en unos segundos. El alta, en cambio, crea el pedido igual: ver §10                                   |

---

## 14. Topes por minuto

Se cuentan **por cuenta**, no por IP.

| Qué                   | Tope               |
| --------------------- | ------------------ |
| Cotizar y dar de alta | **120 por minuto** |
| Consultar (§7)        | **60 por minuto**  |

⚠️ **Son dos baldes separados, y eso es a propósito:** ninguna cantidad de consultas te puede
dejar sin poder dar de alta un pedido. Podés consultar hasta llenar los 60 y seguir cargando
con los 120 intactos.

Al pasarte recibís **429** con `Retry-After`. Respetalo: reintentar antes sólo gasta.

---

## 15. Un ejemplo completo

```bash
# 1. Cuánto sale
curl -X POST https://mensajescadeteria.com/api/clientesapi/pedidos/cotizar \
  -H "Authorization: Bearer 123|abcdef..." \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -d '{
    "direccion_origen": "San Luis 514",
    "localidad_origen": "San Miguel de Tucumán",
    "direccion_destino": "Muñecas 500",
    "localidad_destino": "San Miguel de Tucumán"
  }'

# 2. Darlo de alta, con tu referencia
curl -X POST https://mensajescadeteria.com/api/clientesapi/pedidos \
  -H "Authorization: Bearer 123|abcdef..." \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -d '{
    "direccion_origen": "San Luis 514",
    "localidad_origen": "San Miguel de Tucumán",
    "direccion_destino": "Muñecas 500",
    "localidad_destino": "San Miguel de Tucumán",
    "origen": "Panadería La Esquina",
    "destino": "Ana Gómez",
    "destino_telefono": "3815551234",
    "referencia_externa": "ORD-7781"
  }'

# 3. Cómo va
curl https://mensajescadeteria.com/api/clientesapi/pedidos/referencia/ORD-7781 \
  -H "Authorization: Bearer 123|abcdef..." \
  -H "Accept: application/json"
```

---

## 16. Lista de control para una integración productiva

- [ ] Mandás `Content-Type: application/json`.
- [ ] Mandás `referencia_externa` en **todas** las altas, con un valor real.
- [ ] Guardás `pedido.numero` además de `pedido.id`.
- [ ] Leés el `costo` de la respuesta del **alta**, no el de `cotizar`.
- [ ] Tu código tolera `costo: null` y lo consulta después.
- [ ] Tu código tolera que un pedido aparezca `Cancelado` sin que vos lo canceles.
- [ ] Comparás `estado` contra la lista de §7 y no contra texto inventado.
- [ ] En un 429 esperás lo que dice `Retry-After`.
- [ ] En un 422 **no** reintentás sin corregir.
- [ ] Tu timeout de cliente es de **al menos 20 segundos** en el alta, o si es menor, tu
      reintento manda la misma `referencia_externa`.
- [ ] Si tu integración puede estar más de 180 días sin llamar, sabés que la credencial muere
      por inactividad.
- [ ] Decidiste si querés lista de IP (§2). Si la pediste, tus IP de salida son fijas y sabés
      que un cambio de servidor hay que avisarlo **antes**.

---

## Para quien mantiene esto

Este documento es el contrato que se le entrega a un tercero. Lo que afirma está sostenido por
`tests/Feature/Api/ClienteApi/V1/PedidosPorApiTest.php`; si algo de acá cambia, ahí hay una
prueba que debería fallar primero.

Donde vive cada cosa:

| Qué                                                 | Dónde                                                                                                        |
| --------------------------------------------------- | ------------------------------------------------------------------------------------------------------------ |
| Las rutas y sus permisos                            | `routes/api/cliente-api.php`                                                                                 |
| Los dos endpoints de escritura y los dos de lectura | `App\Http\Controllers\Api\ClienteApi\V1\PedidoController`                                                    |
| Los campos y su validación                          | `App\Http\Requests\Api\ClienteApi\V1\*`                                                                      |
| La forma del objeto `pedido`                        | `App\Http\Resources\Api\ClienteApi\V1\PedidoDeLaApi`                                                         |
| Los seis motivos de rechazo                         | `App\Services\CotizacionDeViaje`                                                                             |
| El cálculo del precio                               | `App\Services\Cotizador`                                                                                     |
| El área de cobertura                                | `config/cobertura.php`, leída por `App\Support\Cobertura`                                                    |
| Las dos listas del paquete                          | `App\Support\Paquete`                                                                                        |
| Los topes de los montos                             | `App\Support\Monto` y `Cotizador::garantiaMaxima()`                                                          |
| La credencial: emitir, acotar, rotar                | `App\Services\CredencialDeIntegracion` y la pantalla de Usuarios                                             |
| El vencimiento por inactividad                      | `config/sanctum.php` y `App\Models\PersonalAccessToken`                                                      |
| Los topes por minuto                                | `App\Providers\AppServiceProvider::configureRateLimiting()`                                                  |
| El formato de los 401 y 403                         | `App\Support\ErroresDeLaApiDeIntegracion`                                                                    |
| La idempotencia                                     | La migración `add_referencia_externa_to_pedidos` y el índice `pedidos_referencia_externa_por_cuenta`         |
| La lista de IP: guardar y comparar                  | `App\Support\IpsPermitidas`, `App\Http\Middleware\VerificarIpDeLaApi`, y el campo en la pantalla de Usuarios |
| **De dónde se lee la IP**                           | `App\Support\IpDeQuienLlama` y `config/api.php`                                                              |

⚠️ **Antes de cargarle una lista de IP a alguien, leer `config/api.php`.** Detrás de
Cloudflare `$request->ip()` devuelve la IP que el que llama se pone a sí mismo —medido—, así
que el control no lo usa; usa la cadena contada desde la derecha, y cuántas entradas sobran a
la derecha es un dato de la infraestructura que hay que medir una vez en producción. Mientras
esté mal, el control no deja pasar a nadie: la receta de cómo se mide está en ese archivo.

⚠️ **Lo que este documento NO dice, y es a propósito:** cuántos pedidos tiene la cadetería, qué
estados internos existen más allá de los que puede ver un consumidor, ni nada de la app de
clientes o del cadete más allá de la consecuencia de §11.

⚠️ **El sistema anterior sigue sirviendo `/api/usersapi/`.** Mientras los dos convivan, §1
explica cuál es cuál; el día que el viejo se apague, esa aclaración se puede sacar.
