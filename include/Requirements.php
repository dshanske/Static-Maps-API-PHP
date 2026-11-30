<?php

/**
 * Check of the PHP extensions the service needs.
 */

namespace StaticMaps;

/**
 * Lists the required PHP extensions (and the image functions the renderer
 * calls) that this PHP doesn't have, so a broken install answers every
 * request with a clear 500 and a log line instead of a fatal error halfway
 * through drawing a map.
 */
final class Requirements
{
    /**
     * @var array<string, list<string>> For each required extension, the
     *                                  functions it must provide here (a GD
     *                                  built without PNG or JPEG support
     *                                  lacks some of them). Imagick is a
     *                                  class, so it is checked by name.
     */
    private const EXTENSIONS = [
        'curl'    => ['curl_init', 'curl_multi_init'],
        'gd'      => ['imagecreatetruecolor', 'imagecreatefrompng', 'imagecreatefromstring', 'imagepng', 'imagejpeg'],
        'imagick' => [],
    ];

    /**
     * What is missing.
     *
     * @return list<string> One entry per problem, e.g. `extension gd` or
     *                      `function imagecreatefrompng (gd)`; empty when
     *                      everything is there.
     */
    public static function missing(): array
    {
        $missing = [];
        foreach (self::EXTENSIONS as $extension => $functions) {
            if (!extension_loaded($extension)) {
                $missing[] = 'extension ' . $extension;
                continue;
            }
            foreach ($functions as $function) {
                if (!function_exists($function)) {
                    $missing[] = 'function ' . $function . ' (' . $extension . ')';
                }
            }
        }
        if (extension_loaded('imagick') && !class_exists('Imagick')) {
            $missing[] = 'class Imagick (imagick)';
        }
        return $missing;
    }
}
