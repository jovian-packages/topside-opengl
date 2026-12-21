<?php

namespace Jovian\Graphics\OpenGL\Painting;

use Surface\Painting\PaintingAPI;

/**
 * OpenGL through ext-opengl. A context belongs to the painter that made it, so the library holds
 * nothing of its own.
 */
class OpenGLPaintingAPI extends PaintingAPI
{
    public function available(): bool
    {
        return extension_loaded('opengl');
    }
}
