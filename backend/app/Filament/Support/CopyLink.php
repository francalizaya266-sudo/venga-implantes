<?php

namespace App\Filament\Support;

use Illuminate\Support\Js;
use Illuminate\Support\Str;

/**
 * El botón "Copiar enlace": copia el enlace y avisa junto al botón. Si el navegador no deja copiar (pasa cuando el
 * panel no se abre con una dirección segura), lo muestra en una ventanita para copiarlo a mano.
 */
final class CopyLink
{
    /** Lo que hace el botón al tocarlo, para el alpineClickHandler() de la acción. */
    public static function js(string $url): string
    {
        $text = Js::from($url);
        $copied = Js::from('Enlace copiado');
        $manual = Js::from('Copia el enlace');

        return "(window.navigator.clipboard ? window.navigator.clipboard.writeText({$text}) : Promise.reject())"
            ."  .then(() => \$tooltip({$copied}, { theme: \$store.theme, timeout: 2000 }), () => window.prompt({$manual}, {$text}))";
    }

    /**
     * Un enlace que solo abre en esta computadora (el panel se abrió como localhost o con una dirección .test): no
     * sirve para el celular ni para Google. Se avisa que lo copie abriendo el panel con su dirección de internet.
     */
    public static function isOnlyOnThisComputer(string $url): bool
    {
        $host = Str::lower((string) parse_url($url, PHP_URL_HOST));

        return in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true) || Str::endsWith($host, ['.localhost', '.test']);
    }
}
