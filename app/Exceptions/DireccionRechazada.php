<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * La dirección que el cliente quiso guardar no entra, y el motivo se le puede decir.
 *
 * Son cuatro: está fuera del área de cobertura, ya llegó al tope, ya la tiene guardada, o
 * Google no reconoce el lugar. Las cuatro son 422 y las cuatro traen un texto para mostrar
 * tal cual, porque lo que importa es que la persona entienda qué pasó. El antecedente está en
 * la tarjeta: «con un mensaje que diga qué pasó y no un 500».
 *
 * ⚠️ Es una excepción y no un `false` porque varias de estas comprobaciones pasan DENTRO de
 * la transacción que bloquea al cliente, y desde ahí hay que salir sin escribir nada: lanzar
 * revierte, y un valor de retorno obligaría a propagarlo a mano por cada paso.
 *
 * Distinta de `MapaNoDisponible`, que no es culpa de lo que se pidió y contesta 503.
 */
class DireccionRechazada extends RuntimeException {}
