<?php

declare(strict_types=1);

use App\Support\ContentTooLong;
use App\Support\HtmlSanitizer;

/**
 * El contenido de los artículos se guarda ya limpio: nunca se confía en el HTML
 * que llega del navegador, aunque lo haya generado nuestro propio editor.
 */
beforeEach(function (): void {
    HtmlSanitizer::flush();
    $this->sanitizer = new HtmlSanitizer;
});

it('conserva las etiquetas habituales de un artículo', function (): void {
    $html = '<h2>Título</h2><p>Un <strong>párrafo</strong> con <em>énfasis</em>.</p>'
        .'<ul><li>Uno</li><li>Dos</li></ul><blockquote>Una cita</blockquote>';

    $clean = $this->sanitizer->sanitize($html);

    expect($clean)->toContain('<h2>Título</h2>')
        ->and($clean)->toContain('<strong>párrafo</strong>')
        ->and($clean)->toContain('<li>Uno</li>')
        ->and($clean)->toContain('<blockquote>');
});

it('elimina las etiquetas script', function (): void {
    $clean = $this->sanitizer->sanitize('<p>Hola</p><script>alert("xss")</script>');

    expect($clean)->toContain('Hola')
        ->and($clean)->not->toContain('<script')
        ->and($clean)->not->toContain('alert');
});

it('elimina los manejadores de eventos en línea', function (): void {
    $clean = $this->sanitizer->sanitize('<p onclick="robar()">Texto</p><img src="https://x.test/a.png" onerror="robar()">');

    expect($clean)->not->toContain('onclick')
        ->and($clean)->not->toContain('onerror')
        ->and($clean)->not->toContain('robar');
});

it('descarta los enlaces con javascript: y conserva su texto', function (): void {
    $clean = $this->sanitizer->sanitize('<p><a href="javascript:alert(1)">Pulsa aquí</a></p>');

    expect($clean)->not->toContain('javascript:')
        ->and($clean)->toContain('Pulsa aquí')
        // El envoltorio sobrante también desaparece: un enlace sin destino no
        // debe quedar en el contenido.
        ->and($clean)->not->toContain('<a');
});

it('no deja iframes vacíos cuando el origen no está permitido', function (): void {
    $clean = $this->sanitizer->sanitize(
        '<p>Texto</p><iframe src="https://sitio-malicioso.test/panel"></iframe>',
    );

    expect($clean)->toContain('Texto')
        ->and($clean)->not->toContain('<iframe');
});

it('no deja imágenes vacías cuando el origen no está permitido', function (): void {
    $clean = $this->sanitizer->sanitize('<p>Texto</p><img src="data:text/html;base64,AAAA">');

    expect($clean)->toContain('Texto')
        ->and($clean)->not->toContain('<img');
});

it('descarta las imágenes con data: incrustado', function (): void {
    $clean = $this->sanitizer->sanitize('<img src="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">');

    expect($clean)->not->toContain('data:');
});

it('elimina las etiquetas no permitidas conservando su texto', function (): void {
    $clean = $this->sanitizer->sanitize('<p>Antes</p><form><input name="x"></form><style>body{display:none}</style>');

    expect($clean)->toContain('Antes')
        ->and($clean)->not->toContain('<form')
        ->and($clean)->not->toContain('<input')
        ->and($clean)->not->toContain('<style');
});

it('admite iframes de los dominios de vídeo permitidos', function (): void {
    $clean = $this->sanitizer->sanitize(
        '<iframe src="https://www.youtube-nocookie.com/embed/abc123" width="640" height="360"></iframe>',
    );

    expect($clean)->toContain('<iframe')
        ->and($clean)->toContain('youtube-nocookie.com');
});

it('rechaza los iframes de dominios no permitidos', function (): void {
    $clean = $this->sanitizer->sanitize('<iframe src="https://sitio-malicioso.test/panel"></iframe>');

    expect($clean)->not->toContain('sitio-malicioso.test')
        ->and($clean)->not->toContain('<iframe');
});

it('añade rel de seguridad a los enlaces', function (): void {
    $clean = $this->sanitizer->sanitize('<a href="https://www.ejemplo.es">Ejemplo</a>');

    expect($clean)->toContain('noopener')
        ->and($clean)->toContain('noreferrer');
});

it('extrae el texto plano separando los bloques', function (): void {
    $text = $this->sanitizer->toPlainText('<p>Primero</p><p>Segundo</p><ul><li>Tercero</li></ul>');

    expect($text)->toBe('Primero Segundo Tercero');
});

it('calcula el tiempo de lectura a partir del texto', function (): void {
    $words = implode(' ', array_fill(0, 400, 'palabra'));

    expect($this->sanitizer->readingMinutes("<p>{$words}</p>"))->toBe(2)
        ->and($this->sanitizer->readingMinutes('<p>Muy corto</p>'))->toBe(1)
        ->and($this->sanitizer->readingMinutes(''))->toBe(0);
});

it('devuelve cadena vacía si no hay contenido', function (): void {
    expect($this->sanitizer->sanitize(null))->toBe('')
        ->and($this->sanitizer->sanitize('   '))->toBe('');
});

/*
|--------------------------------------------------------------------------
| Contenido largo
|--------------------------------------------------------------------------
|
| Symfony recorta la entrada a 20.000 bytes por defecto y no avisa. Durante un
| tiempo eso dejó artículos a medias, o vacíos si el corte partía una letra con
| tilde: estas pruebas están para que no vuelva.
|
*/

it('conserva entero un texto largo', function (string $sentence): void {
    $paragraphs = array_map(
        fn (int $number): string => "{$sentence} (párrafo {$number})",
        range(1, 1500),
    );
    $html = '<p>'.implode('</p><p>', $paragraphs).'</p>';

    expect(strlen($html))->toBeGreaterThan(60_000);

    $clean = $this->sanitizer->sanitize($html);

    expect($clean)->toBe($html)
        ->and($this->sanitizer->toPlainText($clean))->toBe(implode(' ', $paragraphs));
})->with([
    'texto sencillo' => ['Una frase normal y corriente para rellenar'],
    'tildes y eñes' => ['El pingüino añoró aquella canción: ¿cuándo volverá?'],
    'emojis compuestos' => ['Familia 👨‍👩‍👧‍👦, bandera 🇪🇸 y pulgar 👍🏽'],
    'otros alfabetos' => ['日本語のテキスト и русский текст'],
]);

it('no parte un carácter multibyte, caiga donde caiga', function (int $offset): void {
    // El corte antiguo caía en el byte 20.000: se desplaza el texto para que
    // coincida con cada uno de los cuatro bytes de un emoji.
    $text = str_repeat('a', $offset).str_repeat('😀', 10_000);

    expect($this->sanitizer->sanitize("<p>{$text}</p>"))->toBe("<p>{$text}</p>");
})->with([0, 1, 2, 3]);

it('conserva la estructura de un documento largo y complejo', function (): void {
    $block = '<h2>Sección ñ</h2><p>Texto con <strong>negrita <em>y cursiva</em></strong> y 5 &lt; 7 &amp; más.</p>'
        .'<ul><li>Uno<ul><li>Dentro</li></ul></li><li>Dos</li></ul>'
        .'<table><thead><tr><th colspan="2">Cabecera</th></tr></thead><tbody><tr><td>A</td><td>B</td></tr></tbody></table>'
        .'<blockquote><p>Una cita 🎉</p></blockquote>'
        .'<p><a href="https://www.ejemplo.es/?a=1&amp;b=2">Enlace</a></p>'
        .'<img src="/storage/biblioteca/foto.jpg" alt="Una foto">'
        .'<iframe src="https://www.youtube-nocookie.com/embed/abc"></iframe>'
        .'<pre><code>if (a &lt; b) { }</code></pre>';

    $clean = $this->sanitizer->sanitize(str_repeat($block, 200).'<p>FIN DEL ARTÍCULO</p>');

    foreach (['<h2>', '<strong>', '<em>', '<table>', '<blockquote>', '<a ', '<img ', '<iframe ', '<pre>'] as $tag) {
        expect(substr_count($clean, $tag))->toBe(200, $tag);
    }

    expect(substr_count($clean, '<li>'))->toBe(600)
        ->and(substr_count($clean, '5 &lt; 7 &amp; más'))->toBe(200)
        ->and($clean)->toEndWith('<p>FIN DEL ARTÍCULO</p>');
});

it('sigue quitando lo peligroso más allá de los 20.000 bytes', function (string $attack, array $forbidden): void {
    $padding = str_repeat('<p>Relleno con eñes.</p>', 2000);

    $clean = $this->sanitizer->sanitize($padding.$attack.'<p>Después</p>');

    expect(strlen($padding))->toBeGreaterThan(20_000)
        ->and($clean)->toContain('Después');

    foreach ($forbidden as $text) {
        expect(stripos($clean, $text))->toBeFalse("Se ha colado «{$text}»");
    }
})->with([
    'script' => ['<script>robar()</script>', ['<script', 'robar']],
    'evento en línea' => ['<img src="/storage/a.jpg" onerror="robar()">', ['onerror', 'robar']],
    'javascript:' => ['<a href="javascript:robar()">x</a>', ['javascript:', 'robar']],
    'javascript: con entidades' => ['<a href="java&#115;cript:robar()">x</a>', ['script:', 'robar']],
    'javascript: con tabulador' => ["<a href=\"java\tscript:robar()\">x</a>", ['robar']],
    'svg' => ['<svg onload="robar()"><animate attributeName="href" values="javascript:robar()"/></svg>', ['<svg', 'robar']],
    'iframe ajeno' => ['<iframe src="https://malo.test/"></iframe>', ['<iframe', 'malo.test']],
    'iframe con srcdoc' => ['<iframe srcdoc="<script>robar()</script>"></iframe>', ['<iframe', 'robar']],
    'estilos' => ['<p style="background:url(javascript:robar())">x</p>', ['style', 'robar']],
    'math' => ['<math><mtext><img src=x onerror=robar()></mtext></math>', ['<math', 'onerror', 'robar']],
]);

it('no vacía el texto por un byte mal codificado', function (): void {
    $clean = $this->sanitizer->sanitize("<p>Antes \xC3 después</p>");

    expect($clean)->toContain('Antes')
        ->and($clean)->toContain('después')
        ->and(mb_check_encoding($clean, 'UTF-8'))->toBeTrue();
});

it('avisa con un error, y no recorta, al pasar del tope de seguridad', function (): void {
    config()->set('sanitizer.max_bytes', 100);

    expect(fn (): string => $this->sanitizer->sanitize('<p>'.str_repeat('a', 94).'</p>'))
        ->toThrow(ContentTooLong::class)
        ->and($this->sanitizer->sanitize('<p>'.str_repeat('a', 93).'</p>'))->toHaveLength(100);
});

/*
|--------------------------------------------------------------------------
| Memoria y tiempo
|--------------------------------------------------------------------------
|
| Lo que gasta memoria no es el peso sino el número de etiquetas: 500 KB de
| párrafos de una letra agotaban los 128 MB que se piden al alojamiento, y
| quedarse sin memoria es un error fatal del que no se puede avisar.
|
*/

it('limpia lo más grande que admite sin pasar de 128 MB', function (string $unit): void {
    $tags = (int) config('sanitizer.max_tags');
    $html = str_repeat($unit, min(
        intdiv((int) config('sanitizer.max_bytes'), strlen($unit)),
        intdiv($tags, substr_count($unit, '<')),
    ));

    $before = memory_get_usage();
    memory_reset_peak_usage();

    $this->sanitizer->sanitize($html);

    // El resto, hasta 128 MB, es lo que ocupa la aplicación y terminar de guardar.
    expect(memory_get_peak_usage() - $before)->toBeLessThan(80 * 1024 * 1024);
})->with([
    'párrafos mínimos' => ['<p>a</p>'],
    'saltos de línea' => ['<br>'],
    'enlaces' => ['<a href="/a">b</a>'],
    'imágenes' => ['<img src="/a">'],
    'emojis' => ['<p>👩‍🚒</p>'],
    'atributos que se quitan' => ['<b onclick=x style=y>a</b>'],
]);

it('rechaza, antes de empezar, lo que tiene demasiadas etiquetas', function (): void {
    config()->set('sanitizer.max_tags', 10);

    expect($this->sanitizer->sanitize(str_repeat('<p>a</p>', 5)))->toBe(str_repeat('<p>a</p>', 5))
        ->and(fn (): string => $this->sanitizer->sanitize(str_repeat('<p>a</p>', 6)))
        ->toThrow(ContentTooLong::class, 'demasiado formato');
});

it('lo rechaza también si no cabe en la memoria de este servidor', function (): void {
    // Lo que dejaron reservado las pruebas anteriores no cuenta como libre.
    gc_collect_cycles();
    gc_mem_caches();

    $limit = ini_get('memory_limit');
    ini_set('memory_limit', (string) (memory_get_usage(true) + 24 * 1024 * 1024));

    try {
        expect($this->sanitizer->sanitize('<p>Un texto normal sí cabe.</p>'))->toBe('<p>Un texto normal sí cabe.</p>')
            ->and(fn (): string => $this->sanitizer->sanitize(str_repeat('<p>a</p>', 24_000)))
            ->toThrow(ContentTooLong::class, 'memoria de este servidor');
    } finally {
        ini_set('memory_limit', (string) $limit);
    }
});

it('rechaza lo anidado sin fin en lugar de perder lo que viene detrás', function (string $html): void {
    $start = hrtime(true);

    expect(fn (): string => $this->sanitizer->sanitize($html.'<p>Esto se perdía</p>'))
        ->toThrow(ContentTooLong::class, 'unas dentro de otras')
        // Analizarlo entero llevaba veinte segundos.
        ->and((hrtime(true) - $start) / 1e9)->toBeLessThan(5);
})->with([
    'citas cerradas' => [str_repeat('<blockquote>', 300).'x'.str_repeat('</blockquote>', 300)],
    'sin cerrar' => [str_repeat('<div>', 40_000)],
    'listas' => [str_repeat('<ul><li>', 300).'x'.str_repeat('</li></ul>', 300)],
]);

it('admite el anidamiento de un documento de verdad', function (): void {
    $html = str_repeat('<ul><li>', 20).'fondo'.str_repeat('</li></ul>', 20).'<p>final</p>';

    expect($this->sanitizer->sanitize($html))->toBe($html);
});

/*
|--------------------------------------------------------------------------
| Nada de texto perdido
|--------------------------------------------------------------------------
*/

it('conserva el texto de las etiquetas inofensivas que no admite', function (): void {
    expect($this->sanitizer->sanitize('<div>uno</div><p>dos <span style="color:red" onclick="x()">tres</span> <b>cuatro</b></p><h1>cinco</h1>'))
        ->toBe('uno<p>dos tres cuatro</p>cinco');
});

it('sigue limpiando lo que hay dentro de las etiquetas que quita', function (): void {
    $clean = $this->sanitizer->sanitize('<div><script>robar()</script><span><img src=x onerror=robar()></span><svg/onload=robar()>ok</div>');

    expect($clean)->not->toContain('robar')->not->toContain('script')->not->toContain('onerror');
});

it('conserva un «menor que» suelto', function (): void {
    expect($this->sanitizer->sanitize('<p>Si 3 < 5 y a <3, entonces 7 > 2</p>'))
        ->toBe('<p>Si 3 &lt; 5 y a &lt;3, entonces 7 &gt; 2</p>');
});

it('limpiar dos veces deja lo mismo que limpiar una', function (): void {
    $once = $this->sanitizer->sanitize(str_repeat('<p>Texto «largo» &amp; con <a href="https://a.es">enlace</a> 🎉</p>', 1000));

    expect($this->sanitizer->sanitize($once))->toBe($once);
});
