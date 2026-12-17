<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Elementos permitidos en el contenido de los artículos
    |--------------------------------------------------------------------------
    |
    | Lista blanca: todo lo que no aparezca aquí se elimina. Nunca se confía en
    | el HTML que llega del navegador, aunque lo haya generado nuestro propio
    | editor: cualquiera puede enviar otra cosa.
    |
    | El formato es `elemento => [atributos permitidos]`.
    |
    */

    'allowed_elements' => [
        'p' => [],
        'br' => [],
        'strong' => [],
        'em' => [],
        'u' => [],
        's' => [],
        'code' => [],
        'pre' => [],
        'blockquote' => ['cite'],
        'h2' => [],
        'h3' => [],
        'h4' => [],
        'ul' => [],
        'ol' => ['start'],
        'li' => [],
        'hr' => [],
        'a' => ['href', 'title', 'target', 'rel'],
        'img' => ['src', 'alt', 'title', 'width', 'height', 'loading'],
        'figure' => [],
        'figcaption' => [],
        'table' => [],
        'thead' => [],
        'tbody' => [],
        'tr' => [],
        'th' => ['colspan', 'rowspan'],
        'td' => ['colspan', 'rowspan'],
        'iframe' => ['src', 'width', 'height', 'title', 'allow', 'allowfullscreen', 'frameborder'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Etiquetas que se quitan conservando su texto
    |--------------------------------------------------------------------------
    |
    | No se admiten, pero tampoco hacen daño, y suelen envolver texto de verdad:
    | aparecen al pegar desde otra web o al escribir por la API. De cualquier
    | otra —`script`, `style`, `object`, `svg`…— se descarta también lo de dentro.
    |
    */

    'unwrapped_elements' => [
        'abbr', 'address', 'article', 'aside', 'b', 'bdi', 'bdo', 'big', 'caption', 'center',
        'cite', 'dd', 'del', 'details', 'dfn', 'div', 'dl', 'dt', 'font', 'footer', 'h1', 'h5',
        'h6', 'header', 'hgroup', 'i', 'ins', 'kbd', 'main', 'mark', 'nav', 'q', 'samp', 'section',
        'small', 'span', 'strike', 'sub', 'summary', 'sup', 'tfoot', 'time', 'tt', 'var', 'wbr',
    ],

    /*
    |--------------------------------------------------------------------------
    | Dominios permitidos en enlaces e incrustaciones
    |--------------------------------------------------------------------------
    |
    | `media_hosts` limita de dónde pueden venir imágenes e iframes. Dejarlo
    | abierto permitiría incrustar un iframe de cualquier sitio dentro de
    | nuestras páginas.
    |
    | `link_hosts` a null significa que se admite cualquier destino en los
    | enlaces de texto, que no ejecutan nada.
    |
    */

    'link_hosts' => null,

    'media_hosts' => [
        'www.youtube.com',
        'youtube.com',
        'www.youtube-nocookie.com',
        'youtu.be',
        'player.vimeo.com',
        'vimeo.com',
    ],

    /*
    |--------------------------------------------------------------------------
    | Límites del contenido
    |--------------------------------------------------------------------------
    |
    | Ninguno recorta nada: al pasarse, quien escribe ve el aviso y conserva el
    | texto en pantalla. Son un único juego de números para todo: de aquí salen
    | el contador del editor, la validación de los formularios y la limpieza.
    |
    | `max_bytes`  Peso del HTML. 500.000 bytes son unas 80.000 palabras, lo que
    |              ocupa una novela. Se mide en bytes porque así lo hacen PHP y
    |              la base de datos: con tildes y emojis cabe algo menos.
    |
    | `max_tags`   Número de etiquetas. Es lo que de verdad gasta memoria: más de
    |              1 KB por etiqueta. 50.000 caben en un `memory_limit` de 128 MB,
    |              el mínimo que se pide al alojamiento.
    |
    | `max_depth`  Etiquetas unas dentro de otras. libxml deja de leer a los 256
    |              niveles y descarta el resto del texto.
    |
    | Antes de subir los dos primeros hay que subir también el `memory_limit`. Si
    | no, se rechazará igualmente por falta de memoria.
    |
    | Las descripciones de los productos tienen su propio tope, más bajo, porque
    | su columna admite 65.535 bytes: lo aplica App\Rules\SanitizedHtmlFits.
    |
    */

    'max_bytes' => 500_000,

    'max_tags' => 50_000,

    'max_depth' => 100,

    /*
    |--------------------------------------------------------------------------
    | Palabras por minuto
    |--------------------------------------------------------------------------
    |
    | Base para calcular el tiempo estimado de lectura.
    |
    */

    'words_per_minute' => 200,

];
