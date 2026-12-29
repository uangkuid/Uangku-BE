<?php

namespace App\Helpers;

/**
 * Images of the e-mail layout, embedded so they show without a public URL.
 */
class EmailImages
{
    /**
     * @return array<string, string> file path keyed by the content id used in the `emails` views
     */
    public static function inline(): array
    {
        $images = [];
        foreach (['logo', 'hero-left', 'hero-right', 'hero-left-mobile', 'hero-right-mobile'] as $name) {
            $images["orata-{$name}"] = resource_path("images/email/{$name}.png");
        }

        return $images;
    }
}
